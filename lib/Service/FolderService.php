<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Exception\LibresignException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use OCP\Security\ICrypto;

class FolderService {
	private const PREPARED_SIGNATURE_FOLDER = 'prepared-signatures';
	protected IAppData $appData;
	public function __construct(
		private IRootFolder $root,
		protected IAppDataFactory $appDataFactory,
		protected IGroupManager $groupManager,
		private IAppConfig $appConfig,
		private IL10N $l10n,
		private ISetupManager $setupManager,
		private IUserManager $userManager,
		private ?string $userId,
		private ICrypto $crypto,
	) {
		$this->userId = $userId;
		$this->appData = $appDataFactory->get('libresign');
	}

	/**
	 * Store one recoverable output per signing request in private app data.
	 * The caller holds the document signing lock and registers the verified hash
	 * before touching the published node.
	 */
	public function stagePreparedSignature(int $requestId, string $content): void {
		try {
			$folder = $this->appData->getFolder(self::PREPARED_SIGNATURE_FOLDER);
		} catch (NotFoundException) {
			$folder = $this->appData->newFolder(self::PREPARED_SIGNATURE_FOLDER);
		}
		$name = $this->preparedSignatureName($requestId);
		$file = $folder->fileExists($name) ? $folder->getFile($name) : $folder->newFile($name);
		// App data is outside the Nextcloud server-side encryption boundary.
		// Use the same authenticated encryption service as notification storage.
		$file->putContent($this->crypto->encrypt($content));
		if (hash('sha256', $this->crypto->decrypt($file->getContent())) !== hash('sha256', $content)) {
			throw new \RuntimeException('Prepared PDF staging write did not preserve its hash');
		}
	}

	/**
	 * Read and write the same revision through one Nextcloud stream. The
	 * writable stream owns the storage lock until close; a separate lock
	 * plus putContent() would deadlock against Nextcloud's mandatory locks.
	 */
	public function replacePreparedSignature(File $file, string $content, string $inputHash): void {
		// Keep the conservative full-content quota check of putContent().
		// A writable quota stream may otherwise accept only part of the PDF.
		$free = $file->getStorage()->free_space($file->getInternalPath());
		if ($free === false || ($free >= 0 && strlen($content) >= $free)) {
			throw new \RuntimeException('Insufficient storage space for prepared PDF revision');
		}
		$stream = $file->fopen('r+');
		if (!is_resource($stream)) {
			throw new \RuntimeException('Unable to open PDF for conditional writing');
		}
		$changed = false;
		try {
			$input = stream_get_contents($stream);
			if ($input === false || hash('sha256', $input) !== $inputHash) {
				throw new \RuntimeException('PDF changed during an interrupted signature; manual recovery is required');
			}
			$length = strlen($content);
			$inputLength = strlen($input);
			// Encryption streams do not support truncating plaintext safely.
			// Never ask a wrapper to truncate the underlying encrypted bytes.
			if ($length < $inputLength && $file->isEncrypted()) {
				throw new \RuntimeException('Cannot safely shorten an encrypted PDF revision');
			}
			$offset = str_starts_with($content, $input) ? $inputLength : 0;
			if (fseek($stream, $offset) !== 0) {
				throw new \RuntimeException('Unable to seek in PDF revision');
			}
			$changed = true;
			$output = substr($content, $offset);
			if (fwrite($stream, $output) !== strlen($output)
				|| ($length < $inputLength && !ftruncate($stream, $length))
				|| !fflush($stream)) {
				if ($offset === $inputLength && !$file->isEncrypted()) {
					ftruncate($stream, $inputLength);
					fflush($stream);
				}
				throw new \RuntimeException('Unable to write prepared PDF revision');
			}
		} finally {
			fclose($stream);
			if ($changed) {
				// Unlike putContent(), writable streams do not update the
				// file cache themselves. Refresh size and etag on close.
				$file->getStorage()->getUpdater()->update($file->getInternalPath());
			}
		}
	}

	public function readPreparedSignature(int $requestId): string {
		return $this->crypto->decrypt($this->appData->getFolder(self::PREPARED_SIGNATURE_FOLDER)
			->getFile($this->preparedSignatureName($requestId))->getContent());
	}

	public function deletePreparedSignature(int $requestId): void {
		try {
			$this->appData->getFolder(self::PREPARED_SIGNATURE_FOLDER)
				->getFile($this->preparedSignatureName($requestId))->delete();
		} catch (NotFoundException) {
			// Cleanup can be repeated after recovery.
		}
	}

	private function preparedSignatureName(int $requestId): string {
		if ($requestId <= 0) {
			throw new \InvalidArgumentException('Invalid signing request ID');
		}
		return $requestId . '.pdf';
	}

	public function setUserId(?string $userId): void {
		$this->userId = $userId;
	}

	public function getUserId(): ?string {
		return $this->userId;
	}

	public function getUserFolder(string $userId): IUserFolder {
		return $this->root->getUserFolder($userId);
	}

	public function getReadableNodeById(string $userId, int $nodeId): ?Node {
		foreach ($this->getUserFolder($userId)->getById($nodeId) as $node) {
			if ($node->isReadable()) {
				return $node;
			}
		}
		return null;
	}

	public function getCreatableFolderById(string $userId, int $nodeId): ?Folder {
		foreach ($this->getUserFolder($userId)->getById($nodeId) as $node) {
			if ($node instanceof Folder && $node->isCreatable()) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * Get the root of the user's visible files, not the LibreSign container.
	 *
	 * @throws LibresignException
	 */
	public function getUserRootFolder(): IUserFolder {
		if (!$this->userId) {
			throw new LibresignException('Invalid user to resolve folder');
		}

		return $this->getUserFolder($this->userId);
	}

	/**
	 * Get folder for user and creates it if non-existent
	 *
	 * @psalm-suppress MixedReturnStatement
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws LockedException
	 */
	public function getFolder(): Folder {
		$path = $this->getLibreSignDefaultPath();
		$containerFolder = $this->getContainerFolder();

		try {
			return $this->ensureFolderPathExists($containerFolder, $path);
		} catch (NotFoundException) {
			return $this->ensureFolderPathExists($this->getAppDataContainerFolder(), $path);
		}
	}

	/**
	 * Resolve guest signature storage independently of a document owner's context.
	 */
	public function getUnauthenticatedFolder(): Folder {
		$service = clone $this;
		$service->setUserId(null);
		return $service->getFolder();
	}

	/**
	 * Look up a node in the unauthenticated container without creating it.
	 *
	 * @throws NotFoundException
	 */
	public function getUnauthenticatedFileByNodeId(int $nodeId): File {
		$service = clone $this;
		$service->setUserId(null);
		return $service->getFileByNodeId($nodeId);
	}

	/**
	 * @throws NotFoundException
	 */
	public function getFileByNodeId(int $nodeId): File {
		// For guests, files are stored in appdata, not in user folder
		// Skip getUserFolder search for guests to avoid false positives
		if ($this->getUserId() && !$this->groupManager->isInGroup($this->getUserId(), 'guest_app')) {
			$file = $this->getReadableNodeById($this->getUserId(), $nodeId);
			if ($file instanceof File) {
				return $file;
			}
		}
		$path = $this->getLibreSignDefaultPath();
		$containerFolder = $this->getContainerFolder();
		try {
			/** @var Folder $folder */
			$folder = $containerFolder->get($path);
		} catch (NotFoundException) {
			throw new NotFoundException('Invalid node');
		}
		$file = $folder->getFirstNodeById($nodeId);
		if (!$file instanceof File) {
			throw new NotFoundException('Invalid node');
		}
		return $file;
	}

	protected function getContainerFolder(): Folder {
		if ($this->getUserId() && !$this->groupManager->isInGroup($this->getUserId(), 'guest_app')) {
			$this->prepareUserFilesystemForWrite($this->getUserId());
			try {
				$containerFolder = $this->getUserFolder($this->getUserId());
				if ($containerFolder->isUpdateable()) {
					return $containerFolder;
				}
			} catch (NotFoundException) {
				// Users provisioned in tests may not have a home folder yet.
			}
		}
		return $this->getAppDataContainerFolder();
	}

	private function getAppDataContainerFolder(): Folder {
		$containerFolder = $this->appData->getFolder('/');
		$reflection = new \ReflectionClass($containerFolder);
		$reflectionProperty = $reflection->getProperty('folder');
		return $reflectionProperty->getValue($containerFolder);
	}

	private function ensureFolderPathExists(Folder $folder, string $path): Folder {
		$cleanPath = trim($path, '/');

		if ($cleanPath === '') {
			return $folder;
		}

		$segments = array_filter(explode('/', $cleanPath), static fn (string $segment): bool => $segment !== '');
		$currentFolder = $folder;

		foreach ($segments as $segment) {
			$currentFolder = $currentFolder->getOrCreateFolder($segment);
		}

		return $currentFolder;
	}

	private function getLibreSignDefaultPath(): string {
		if (!$this->userId) {
			return 'unauthenticated';
		}
		// TODO: retrieve guest group name from app once exposed
		if ($this->groupManager->isInGroup($this->getUserId(), 'guest_app')) {
			return 'guest_app/' . $this->getUserId();
		}
		$path = $this->appConfig->getUserValue($this->userId, 'folder');

		if (empty($path)) {
			$defaultFolder = $this->appConfig->getAppValueString('default_user_folder', 'LibreSign');
			$path = '/' . $defaultFolder;
			$this->appConfig->setUserValue($this->userId, 'folder', $path);
		}

		return $path;
	}

	/**
	 * Get or create the folder where a file should be stored
	 *
	 * @param array $data Must contain 'settings' and optionally 'name', 'userManager'
	 * @param mixed $identifier User or string identifier
	 * @return Folder The folder where files should be created
	 * @throws LibresignException
	 */
	public function getFolderForFile(array $data, $identifier): Folder {
		$userFolder = $this->getFolder();

		if (isset($data['settings']['envelopeFolderId'])) {
			foreach ($userFolder->getById($data['settings']['envelopeFolderId']) as $node) {
				if ($node instanceof Folder && $node->isCreatable()) {
					return $node;
				}
			}

			// TRANSLATORS Error shown when the Nextcloud folder that stores envelope documents cannot be found or is not writable.
			throw new LibresignException($this->l10n->t('Envelope folder not found'));
		}

		$folderName = $this->getFolderName($data, $identifier);
		return $userFolder->newFolder($folderName);
	}

	/**
	 * Resolve the folder for a new file of the given user, independently of
	 * the user currently bound to this service.
	 *
	 * @throws LibresignException
	 */
	public function getFolderForUserFile(IUser $user, array $data): Folder {
		$service = clone $this;
		$service->setUserId($user->getUID());
		return $service->getFolderForFile($data, $user);
	}

	/**
	 * @param array{settings: array, name: string} $data
	 * @param IUser $owner
	 */
	public function getFolderName(array $data, $identifier): string {
		if (isset($data['settings']['folderName'])) {
			return $data['settings']['folderName'];
		}

		if (!isset($data['settings']['folderPatterns'])) {
			$data['settings']['separator'] = '_';
			$data['settings']['folderPatterns'][] = [
				'name' => 'date',
				'setting' => 'Y-m-d\TH-i-s-u'
			];
			$data['settings']['folderPatterns'][] = [
				'name' => 'name'
			];
			$data['settings']['folderPatterns'][] = [
				'name' => 'userId'
			];
		}
		$folderName = [];
		foreach ($data['settings']['folderPatterns'] as $pattern) {
			switch ($pattern['name']) {
				case 'date':
					$folderName[] = (new \DateTime('now', new \DateTimeZone('UTC')))->format($pattern['setting']);
					break;
				case 'name':
					if (!empty($data['name'])) {
						$folderName[] = $data['name'];
					}
					break;
				case 'userId':
					if ($identifier instanceof \OCP\IUser) {
						$folderName[] = $identifier->getUID();
					} elseif (!empty($identifier) && is_string($identifier)) {
						$folderName[] = $identifier;
					}
					break;
			}
		}
		return implode($data['settings']['separator'], $folderName);
	}

	public function getFileByPath(string $path, ?string $userId = null): Node {
		$userFolder = $userId !== null ? $this->getUserFolder($userId) : $this->getUserRootFolder();
		try {
			return $userFolder->get($path);
		} catch (NotFoundException) {
			// TRANSLATORS Error shown when LibreSign cannot validate the uploaded or referenced document for signing.
			throw new LibresignException($this->l10n->t('Invalid data to validate file'), 404);
		}
	}

	/**
	 * Ensure a folder exists at a given absolute user path, creating missing segments.
	 * If the final folder already exists, it must be empty.
	 *
	 * @throws LibresignException
	 */
	public function getOrCreateFolderByAbsolutePath(string $path): Folder {
		if (!$this->userId) {
			throw new LibresignException('Invalid user to create envelope folder');
		}

		$cleanPath = ltrim($path, '/');
		$this->prepareUserFilesystemForWrite($this->userId);
		$userFolder = $this->getUserFolder($this->userId);

		if ($cleanPath === '') {
			return $userFolder;
		}

		$segments = array_filter(explode('/', $cleanPath), static fn (string $segment) => $segment !== '');
		$folder = $userFolder;
		$isLastSegment = false;

		foreach ($segments as $index => $segment) {
			$isLastSegment = ($index === count($segments) - 1);

			try {
				$node = $folder->get($segment);
				if (!$node instanceof Folder) {
					throw new LibresignException('Invalid folder path');
				}
				$folder = $node;

				if ($isLastSegment) {
					$contents = $folder->getDirectoryListing();
					if (count($contents) > 0) {
						// TRANSLATORS Error shown when creating a folder for LibreSign documents and the path already exists with content. %s is the folder path.
						throw new LibresignException($this->l10n->t('Folder already exists and is not empty: %s', [$path]));
					}
				}
			} catch (NotFoundException) {
				$folder = $folder->newFolder($segment);
			}
		}

		return $folder;
	}

	private function prepareUserFilesystemForWrite(string $userId): void {
		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser || $this->setupManager->isSetupComplete($user)) {
			return;
		}

		$this->setupManager->tearDown();
		$this->setupManager->setupForUser($user);
	}

}
