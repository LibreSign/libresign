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

class FolderService {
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
	) {
		$this->userId = $userId;
		$this->appData = $appDataFactory->get('libresign');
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
		} catch (NotFoundException $e) {
			throw new NotFoundException('Invalid node', previous: $e);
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
	 * @param array<string, mixed> $data Must contain 'settings' and optionally 'name', 'userManager'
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
	 * @param IUser|string|null $identifier
	 */
	public function getFolderName(array $data, $identifier): string {
		if (isset($data['settings']['folderName'])) {
			return $data['settings']['folderName'];
		}

		$defaultDateFormat = 'Y-m-d\TH-i-s-u';
		if (!isset($data['settings']['folderPatterns'])) {
			$data['settings']['separator'] = '_';
			$data['settings']['folderPatterns'][] = [
				'name' => 'date',
				'setting' => $defaultDateFormat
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
					$folderName[] = (new \DateTime('now', new \DateTimeZone('UTC')))->format($pattern['setting'] ?? $defaultDateFormat);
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
		return implode($data['settings']['separator'] ?? '_', $folderName);
	}

	public function getFileByPath(string $path, ?string $userId = null): File {
		$userFolder = $userId !== null ? $this->getUserFolder($userId) : $this->getUserRootFolder();
		try {
			$node = $userFolder->get($path);
			if (!$node instanceof File) {
				throw new NotFoundException('The path is not a file');
			}
			return $node;
		} catch (NotFoundException $e) {
			// TRANSLATORS Error shown when LibreSign cannot validate the uploaded or referenced document for signing.
			throw new LibresignException($this->l10n->t('Invalid data to validate file'), 404, $e);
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

		$segments = array_filter(explode('/', $cleanPath), static fn (string $segment): bool => $segment !== '');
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
