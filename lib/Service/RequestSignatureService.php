<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\FileProcessingValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Helper\FileUploadHelper;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\Envelope\EnvelopeFileRelocator;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Service\File\Pdf\PdfMetadataExtractor;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Service\Signing\RequestedSigningMethodValidator;
use OCA\Libresign\Service\SignRequest\SignRequestService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Webhook\NativeWebhookEventPublisher;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\Node;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\DAV\UUIDUtil;

class RequestSignatureService {
	use TTransactional;

	/**
	 * Sign requests whose eligibility the current write may change. The mapper caches
	 * them as they are updated, so they are evicted if the write rolls back.
	 *
	 * @var list<SignRequestEntity>
	 */
	private array $activatedSignRequests = [];

	public function __construct(
		protected FileService $fileService,
		protected IL10N $l10n,
		protected IdentifyMethodService $identifyMethod,
		protected SignRequestMapper $signRequestMapper,
		protected IUserManager $userManager,
		protected FileMapper $fileMapper,
		protected IdentifyMethodMapper $identifyMethodMapper,
		protected PdfMetadataExtractor $pdfMetadataExtractor,
		protected FileElementService $fileElementService,
		protected FileElementMapper $fileElementMapper,
		protected FolderService $folderService,
		protected IMimeTypeDetector $mimeTypeDetector,
		protected FileInputValidator $fileInputValidator,
		protected SigningRequestValidator $signingRequestValidator,
		protected SignerValidator $signerValidator,
		protected IClientService $client,
		protected DocMdpHandler $docMdpHandler,
		protected LoggerInterface $logger,
		protected SequentialSigningService $sequentialSigningService,
		protected IAppConfig $appConfig,
		protected FileStatusService $fileStatusService,
		protected DocMdpConfigService $docMdpConfigService,
		protected EnvelopeService $envelopeService,
		protected EnvelopeFileRelocator $envelopeFileRelocator,
		protected FileUploadHelper $uploadHelper,
		protected SignRequestService $signRequestService,
		protected FilePolicyApplier $filePolicyApplier,
		protected SignerGeolocationPolicyService $signerGeolocationPolicyService,
		protected SignerRemovalService $signerRemovalService,
		protected IDBConnection $db,
		protected NotificationDeliveryService $notifications,
		protected NativeWebhookEventPublisher $webhooks,
		protected RequestedSigningMethodValidator $requestedSigningMethodValidator,
	) {
	}

	/**
	 * Save files - creates single file or envelope based on files count
	 *
	 * @param array<string, mixed> $data
	 * @return array{file: FileEntity, children: list<FileEntity>}
	 */
	public function saveFiles(array $data): array {
		if (empty($data['files'])) {
			throw new LibresignException('Files parameter is required');
		}

		if (count($data['files']) === 1) {
			$fileData = $data['files'][0];

			// A blank name, which is what the upload endpoint passes when the client
			// sends none, must fall back to the name of the file, not stay empty.
			$requestedName = $data['name'] ?? '';
			$saveData = [
				'name' => trim((string)$requestedName) !== '' ? $requestedName : ($fileData['name'] ?? ''),
				'userManager' => $data['userManager'],
				'status' => FileStatus::DRAFT->value,
				'settings' => $data['settings'],
				'policyOverrides' => $data['policyOverrides'] ?? [],
				'policyActiveContext' => $data['policyActiveContext'] ?? null,
			];

			if (isset($fileData['uploadedFile'])) {
				$saveData['uploadedFile'] = $fileData['uploadedFile'];
			} elseif (isset($fileData['fileNode'])) {
				$saveData['file'] = ['fileNode' => $fileData['fileNode']];
			} else {
				$saveData['file'] = $fileData;
			}

			$savedFile = $this->save($saveData);

			return [
				'file' => $savedFile,
				'children' => [$savedFile],
			];
		}

		$result = $this->saveEnvelope([
			'files' => $data['files'],
			'name' => $data['name'],
			'userManager' => $data['userManager'],
			'settings' => $data['settings'],
			'signers' => $data['signers'] ?? [],
			'status' => $data['status'] ?? FileStatus::DRAFT->value,
			'visibleElements' => $data['visibleElements'] ?? [],
			'policyOverrides' => $data['policyOverrides'] ?? [],
			'policyActiveContext' => $data['policyActiveContext'] ?? null,
		]);

		return [
			'file' => $result['envelope'],
			'children' => $result['files'],
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function save(array $data): FileEntity {
		$written = [];
		$createdNode = null;

		// Creating a storage node cannot be rolled back by the database transaction.
		// Resolve new content first, but leave already supplied node references alone.
		if ($this->hasNewStorageInput($data)) {
			$createdNode = $this->fileService->getNodeFromData($data);
			$data['file'] = ['fileNode' => $createdNode];
			unset($data['uploadedFile']);
		}

		$this->activatedSignRequests = [];
		try {
			$result = $this->atomic(function () use ($data, &$written, $createdNode): array {
				$result = $this->persistFile($data, $written, $createdNode);
				$file = $result['file'];
				$data['status'] ??= $file->getStatus();
				$this->sequentialSigningService->setFile($file);
				$this->associateToSigners($data, $file);
				$this->propagateSignersToChildren($file, $data);
				$this->saveVisibleElements($data, $file);
				return $result;
			}, $this->db);
		} catch (\Throwable $e) {
			$this->forgetActivatedSignRequests();
			if ($createdNode instanceof Node) {
				try {
					$createdNode->delete();
				} catch (\Throwable $deleteError) {
					$this->logger->error('Unable to remove newly created request node after rollback', [
						'nodeId' => $createdNode->getId(),
						'errorType' => get_debug_type($deleteError),
						'errorFile' => $deleteError->getFile(),
						'errorLine' => $deleteError->getLine(),
					]);
				}
			}
			$this->forgetCachedFiles($written);
			throw $e;
		}

		$this->notifications->flushCommitted();
		if ($result['becameReady']) {
			$this->webhooks->requestReady($result['file']);
		}

		return $result['file'];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function propagateSignersToChildren(FileEntity $envelope, array $data): void {
		if ($envelope->getNodeType() !== 'envelope' || empty($data['signers'])) {
			return;
		}

		$children = $this->fileMapper->getChildrenFiles($envelope->getId());

		$dataWithoutNotification = $data;
		foreach ($dataWithoutNotification['signers'] as &$signer) {
			$signer['notify'] = 0;
		}

		foreach ($children as $child) {
			$this->identifyMethod->clearCache();
			$this->sequentialSigningService->setFile($child);
			$this->associateToSigners($dataWithoutNotification, $child);
		}

		if ($envelope->getStatus() > FileStatus::DRAFT->value) {
			$this->fileStatusService->propagateStatusToChildren($envelope->getId(), $envelope->getStatus());
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function saveEnvelope(array $data): array {
		$this->envelopeService->validateEnvelopeConstraints(count($data['files']));

		// TRANSLATORS Default name for a new multi-document envelope when the requester did not provide one. %s is the creation date and time.
		$envelopeName = $data['name'] ?: $this->l10n->t('Envelope %s', [date('Y-m-d H:i:s')]);
		$userManager = $data['userManager'] ?? null;
		$userId = $userManager instanceof IUser ? $userManager->getUID() : null;
		$filesCount = count($data['files']);

		$envelope = null;
		$files = [];
		$createdNodes = [];

		try {
			$envelopePath = $data['settings']['path'] ?? null;
			$envelope = $this->envelopeService->createEnvelope($envelopeName, $userId, $filesCount, $envelopePath, $data);
			// The envelope carries the signing order of its signers, so it needs
			// the requester's flow before they are added, like its documents.
			$this->filePolicyApplier->syncSignatureFlow($envelope, $data);

			$envelopeFolder = $this->envelopeService->getEnvelopeFolder($envelope);
			$envelopeSettings = array_merge($data['settings'] ?? [], [
				'envelopeFolderId' => $envelopeFolder->getId(),
			]);

			foreach ($data['files'] as $fileData) {
				$node = $this->processFileData($fileData, $userManager, $envelopeSettings);
				$createdNodes[] = $node;

				$fileEntity = $this->createFileForEnvelope(
					$node,
					(string)($fileData['name'] ?? $node->getName()),
					$userManager,
					$envelopeSettings,
					$data['policyOverrides'] ?? [],
					$data['policyActiveContext'] ?? null,
				);
				$this->envelopeService->addFileToEnvelope($envelope->getId(), $fileEntity);
				$files[] = $fileEntity;
			}

			$makeReady = ($data['status'] ?? FileStatus::DRAFT->value) === FileStatus::ABLE_TO_SIGN->value;
			if (!empty($data['signers']) || $makeReady) {
				$this->activatedSignRequests = [];
				$this->atomic(function () use ($envelope, $data, $makeReady): void {
					if (!empty($data['signers'])) {
						$this->sequentialSigningService->setFile($envelope);
						$this->associateToSigners($data, $envelope);
					}
					if ($makeReady) {
						$this->fileStatusService->updateFileStatusIfUpgrade($envelope, FileStatus::ABLE_TO_SIGN->value);
					}
					if (!empty($data['signers'])) {
						$this->propagateSignersToChildren($envelope, $data);
					} elseif ($makeReady) {
						$this->fileStatusService->propagateStatusToChildren($envelope->getId(), $envelope->getStatus());
					}
				}, $this->db);
				$this->notifications->flushCommitted();
			}
		} catch (\Throwable $e) {
			$this->forgetActivatedSignRequests();
			$this->rollbackEnvelopeCreation($envelope, $files, $createdNodes);
			throw $e;
		}

		if ($makeReady && $envelope->getStatus() === FileStatus::ABLE_TO_SIGN->value) {
			$this->webhooks->requestReady($envelope);
		}
		return [
			'envelope' => $envelope,
			'files' => $files,
		];
	}

	/**
	 * @param array<string, mixed> $fileData
	 * @param array<string, mixed> $settings
	 */
	private function processFileData(array $fileData, ?IUser $userManager, array $settings): Node {
		$name = $this->requireFileName($fileData);

		if (isset($fileData['uploadedFile'])) {
			$sourceNode = $this->fileService->getNodeFromData([
				'userManager' => $userManager,
				'name' => $name,
				'uploadedFile' => $fileData['uploadedFile'],
				'settings' => $settings,
			]);
		} else {
			$sourceNode = $this->fileService->getNodeFromData([
				'userManager' => $userManager,
				'name' => $name,
				'file' => $fileData['file'] ?? $fileData,
				'settings' => $settings,
			]);
		}

		if (isset($settings['envelopeFolderId'])) {
			return $this->envelopeFileRelocator->ensureFileInEnvelopeFolder(
				$sourceNode,
				$settings['envelopeFolderId'],
				$userManager,
			);
		}

		return $sourceNode;
	}

	/**
	 * @param array<string, mixed> $fileData
	 */
	private function requireFileName(array $fileData): string {
		$name = trim((string)($fileData['name'] ?? ''));
		if ($name === '') {
			// TRANSLATORS Error shown when creating a signature request without a document file name.
			throw new LibresignException($this->l10n->t('File name is required'));
		}
		return $name;
	}

	private function rollbackEnvelopeCreation(?FileEntity $envelope, array $files, array $createdNodes): void {
		$this->rollbackCreatedNodes($createdNodes);
		$this->rollbackCreatedFiles($files);
		$this->rollbackEnvelope($envelope);
	}

	private function rollbackCreatedNodes(array $nodes): void {
		foreach ($nodes as $node) {
			try {
				$node->delete();
			} catch (\Throwable $deleteError) {
				$this->logger->error('Failed to rollback created node in envelope', [
					'nodeId' => $node->getId(),
					'error' => $deleteError->getMessage(),
				]);
			}
		}
	}

	private function rollbackCreatedFiles(array $files): void {
		foreach ($files as $file) {
			try {
				$this->fileMapper->delete($file);
			} catch (\Throwable $deleteError) {
				$this->logger->error('Failed to rollback created file entity in envelope', [
					'fileId' => $file->getId(),
					'error' => $deleteError->getMessage(),
				]);
			}
		}
	}

	private function rollbackEnvelope(?FileEntity $envelope): void {
		if (!$envelope instanceof FileEntity) {
			return;
		}

		try {
			$this->fileMapper->delete($envelope);
		} catch (\Throwable $deleteError) {
			$this->logger->error('Failed to rollback created envelope', [
				'envelopeId' => $envelope->getId(),
				'error' => $deleteError->getMessage(),
			]);
		}
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $policyOverrides
	 * @param array<string, mixed>|null $policyActiveContext
	 */
	private function createFileForEnvelope(
		Node $node,
		string $fileName,
		?IUser $userManager,
		array $settings,
		array $policyOverrides = [],
		?array $policyActiveContext = null,
	): FileEntity {
		return $this->saveFile([
			'file' => ['fileNode' => $node],
			'name' => $fileName,
			'userManager' => $userManager,
			'status' => FileStatus::DRAFT->value,
			'settings' => $settings,
			'policyOverrides' => $policyOverrides,
			'policyActiveContext' => $policyActiveContext,
		]);
	}

	/**
	 * Save file data
	 *
	 * @param array{
	 *     userManager?: IUser|null,
	 *     signRequest?: SignRequestEntity,
	 *     name?: string,
	 *     uuid?: ?string,
	 *     status?: int,
	 *     parentFileId?: int,
	 *     file?: array{fileId?: int, nodeId?: int, fileNode?: Node},
	 *     settings?: array<string, mixed>,
	 *     policyOverrides?: array<string, mixed>,
	 *     policyActiveContext?: ?array<string, mixed>,
	 *     uploadedFile?: array<string, mixed>
	 * } $data
	 */
	public function saveFile(array $data): FileEntity {
		$written = [];
		try {
			// The lock of an already registered file only lasts until its transaction ends.
			return $this->atomic(function () use ($data, &$written): array {
				return $this->persistFile($data, $written);
			}, $this->db)['file'];
		} catch (\Throwable $e) {
			$this->forgetCachedFiles($written);
			throw $e;
		}
	}

	/**
	 * A rollback does not reach the caches, which would keep answering with
	 * values that were never committed.
	 *
	 * @param list<FileEntity> $files
	 */
	private function forgetCachedFiles(array $files): void {
		foreach ($files as $file) {
			try {
				$this->fileMapper->invalidateCachedEntity($file);
				$this->fileStatusService->invalidateCachedStatus($file);
				foreach ($this->signRequestMapper->getByFileId($file->getId()) as $signRequest) {
					$this->signRequestMapper->invalidateCachedEntity($signRequest);
				}
			} catch (\Throwable $cacheError) {
				$this->logger->warning('Unable to invalidate request caches after rollback', [
					'errorType' => get_debug_type($cacheError),
				]);
			}
		}
	}

	/**
	 * Resolve newly supplied content before a caller's record transaction.
	 * Existing file references are never registered as owned storage nodes.
	 *
	 * @param callable(Node):void $trackNode
	 * @param array<string, mixed> $data
	 */
	public function prepareStorageForSave(array $data, callable $trackNode): array {
		if ($this->hasNewStorageInput($data)) {
			$node = $this->fileService->getNodeFromData($data);
			$trackNode($node);
			$data['file'] = ['fileNode' => $node];
			unset($data['uploadedFile']);
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function hasNewStorageInput(array $data): bool {
		return empty($data['uuid'])
			&& !isset($data['file']['fileNode'])
			&& empty($data['file']['nodeId'])
			&& !isset($data['file']['path'])
			&& !isset($data['file']['fileId']);
	}

	/**
	 * The status of one document moves the whole envelope out of draft, while its
	 * other documents stay drafts, frozen with the settings they were added with.
	 *
	 * @param array<string, mixed> $data
	 */
	private function assertKeepsDraftEnvelopeWhole(FileEntity $file, array $data): void {
		$status = $data['status'] ?? FileStatus::DRAFT->value;
		if ($status <= FileStatus::DRAFT->value) {
			return;
		}
		if ($this->fileMapper->findEnvelope($file)?->getStatus() !== FileStatus::DRAFT->value) {
			return;
		}
		if ($status === FileStatus::DELETED->value) {
			// TRANSLATORS Error when an API request marks a document of an unsent envelope as deleted by changing its status, instead of deleting the document.
			throw new LibresignException($this->l10n->t('The status of a document in a draft envelope cannot be changed to deleted. Delete the document instead.'));
		}
		// TRANSLATORS Error when someone tries to send a single document that belongs to an envelope which has not been sent yet.
		throw new LibresignException($this->l10n->t('Send the envelope to request signatures on its documents.'));
	}

	/**
	 * @param array<string, mixed> $data
	 * @param list<FileEntity> $written receives the files this may have written, also when it fails
	 * @return array{file: FileEntity, becameReady: bool}
	 */
	private function persistFile(array $data, array &$written, ?Node $createdNode = null): array {
		if (!empty($data['uuid'])) {
			$file = $this->lockForSave($this->fileMapper->getByUuid($data['uuid']), $written);
			$this->assertKeepsDraftEnvelopeWhole($file, $data);
			$this->filePolicyApplier->syncCoreFlowPolicies($file, $data);
			if ($file->isEnvelope()
				&& $file->getStatus() === FileStatus::DRAFT->value
				&& ($data['status'] ?? null) === FileStatus::ABLE_TO_SIGN->value
			) {
				// Resolve each draft document before freezing the envelope:
				// its frozen state also applies to children that have not transitioned yet.
				foreach ($this->fileMapper->getChildrenFiles($file->getId()) as $child) {
					$this->filePolicyApplier->syncCoreFlowPolicies($this->lockForSave($child, $written), $data);
				}
			}
			if (!empty($data['name'])) {
				$file->setName($data['name']);
				$this->fileService->update($file);
			}
			return $this->upgradeExistingFileStatus($file, $data['status'] ?? 0);
		}
		$file = $this->getFileOfNode($data);
		if ($file instanceof FileEntity) {
			$file = $this->lockForSave($file, $written);
			$this->assertKeepsDraftEnvelopeWhole($file, $data);
			$this->filePolicyApplier->syncAllPolicies($file, $data);
			return $this->upgradeExistingFileStatus($file, $data['status'] ?? 0);
		}

		$node = $createdNode ?? $this->fileService->getNodeFromData($data);

		$file = new FileEntity();
		$file->setNodeId($node->getId());
		if (isset($data['userManager']) && $data['userManager'] instanceof IUser) {
			$file->setUserId($data['userManager']->getUID());
		} elseif (isset($data['signRequest']) && $data['signRequest'] instanceof SignRequestEntity) {
			$signRequestFileId = $data['signRequest']->getFileId();
			if ($signRequestFileId) {
				$signRequestFile = $this->fileMapper->getById($signRequestFileId);
				$file->setUserId($signRequestFile->getUserId());
			}
		}
		$file->setUuid(UUIDUtil::getUUID());
		$file->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$metadata = $this->getFileMetadata($node);
		$name = trim((string)($data['name'] ?? ''));
		if ($name === '') {
			$name = $node->getName();
		}
		$name = $this->removeExtensionFromName($name, $metadata);
		if ($name === '') {
			// TRANSLATORS Error shown when creating a signature request without a document file name.
			throw new LibresignException($this->l10n->t('File name is required'));
		}
		$file->setName($name);
		$file->setMetadata($metadata);
		if (isset($data['status'])) {
			$file->setStatus($data['status']);
		} else {
			$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		}
		$this->fileStatusService->markPolicySnapshotFrozen($file, $file->getStatus());
		if ($file->getStatus() === FileStatus::ABLE_TO_SIGN->value && empty($data['parentFileId'])) {
			$this->fileStatusService->markReadyTransition($file);
		}

		if (isset($data['parentFileId'])) {
			$file->setParentFileId($data['parentFileId']);
		}

		$this->filePolicyApplier->applyAll($file, $data);

		$written[] = $file;
		$this->fileMapper->insert($file);
		return [
			'file' => $file,
			'becameReady' => !$file->hasParent() && $file->getStatus() === FileStatus::ABLE_TO_SIGN->value,
		];
	}

	/** @return array{file: FileEntity, becameReady: bool} */
	private function upgradeExistingFileStatus(FileEntity $file, int $newStatus): array {
		$wasDraft = $file->getStatus() === FileStatus::DRAFT->value;
		$file = $this->fileStatusService->updateFileStatusIfUpgrade($file, $newStatus);
		return [
			'file' => $file,
			'becameReady' => $wasDraft && !$file->hasParent()
				&& $file->getStatus() === FileStatus::ABLE_TO_SIGN->value,
		];
	}

	/**
	 * Saving decides from what the request already stores and writes all of its
	 * metadata back. Another save waits until this one ends, and then decides from
	 * the committed values instead of a copy, cached or read before the lock.
	 *
	 * Lock the file before its signers, the order used when a signer is removed.
	 *
	 * @param list<FileEntity> $written
	 */
	private function lockForSave(FileEntity $file, array &$written): FileEntity {
		$locked = $this->fileMapper->getByIdForUpdate($file->getId());
		$written[] = $locked;
		return $locked;
	}

	/**
	 * The file LibreSign already registered for the node a request points at,
	 * which the request then updates instead of creating another one.
	 *
	 * @param array<string, mixed> $data
	 */
	private function getFileOfNode(array $data): ?FileEntity {
		$nodeId = null;
		if (isset($data['file']['fileNode']) && $data['file']['fileNode'] instanceof Node) {
			$nodeId = $data['file']['fileNode']->getId();
		} elseif (!empty($data['file']['nodeId'])) {
			$nodeId = $data['file']['nodeId'];
		}
		if (is_null($nodeId)) {
			return null;
		}
		try {
			return $this->fileMapper->getByNodeId($nodeId);
		} catch (DoesNotExistException) {
			return null;
		} catch (MultipleObjectsReturnedException $e) {
			// TRANSLATORS Error shown when a document cannot be updated because LibreSign has more than one record for it.
			throw new FileProcessingValidationException($this->l10n->t('This document is registered more than once, so it cannot be updated. Please contact your administrator.'), 422, $e);
		}
	}

	private function getFileMetadata(\OCP\Files\Node $node): array {
		$metadata = [];
		if ($extension = strtolower($node->getExtension())) {
			$metadata = [
				'extension' => $extension,
			];
			if ($metadata['extension'] === 'pdf') {
				$this->pdfMetadataExtractor->setFile($node);
				$metadata = array_merge(
					$metadata,
					$this->pdfMetadataExtractor->getPageDimensions()
				);
				$metadata['pdfVersion'] = $this->pdfMetadataExtractor->getPdfVersion();
			}
		}
		return $metadata;
	}

	/**
	 * @param array<string, mixed> $metadata
	 */
	private function removeExtensionFromName(string $name, array $metadata): string {
		if (!isset($metadata['extension'])) {
			return $name;
		}
		$extensionPattern = '/\.' . preg_quote($metadata['extension'], '/') . '$/i';
		$result = preg_replace($extensionPattern, '', $name);
		return $result ?? $name;
	}

	private function deleteIdentifyMethodIfNotExits(array $signers, FileEntity $file): void {
		$normalizedSigners = $this->signerValidator->normalizeRequestSigners($signers);
		$signRequests = $this->signRequestMapper->getByFileId($file->getId());
		foreach ($signRequests as $signRequest) {
			$identifyMethods = $this->identifyMethod->getIdentifyMethodsFromSignRequestId($signRequest->getId());
			if ($identifyMethods === []) {
				$this->unassociateToUser($file->getId(), $signRequest->getId());
				continue;
			}
			foreach ($identifyMethods as $list) {
				foreach ($list as $method) {
					if (!$this->identifyMethodExists($normalizedSigners, $method)) {
						$this->unassociateToUser($file->getId(), $signRequest->getId());
						continue 3;
					}
				}
			}
		}
	}

	private function identifyMethodExists(array $signers, IIdentifyMethod $identifyMethod): bool {
		foreach ($signers as $signer) {
			foreach (($signer['identifyMethods'] ?? []) as $data) {
				if ($identifyMethod->getEntity()->getIdentifierKey() !== $data['method']) {
					continue;
				}
				if ($identifyMethod->getEntity()->getIdentifierValue() === $data['value']) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return SignRequestEntity[]
	 *
	 * @psalm-return list<SignRequestEntity>
	 */
	private function associateToSigners(array $data, FileEntity $file): array {
		$return = [];
		if (!empty($data['signers'])) {
			$normalizedSigners = $this->signerValidator->normalizeRequestSigners($data['signers']);
			foreach ($normalizedSigners as $signer) {
				if (array_key_exists(RequestedSigningMethod::METADATA_KEY, $signer)) {
					RequestedSigningMethod::fromInput($signer[RequestedSigningMethod::METADATA_KEY]);
				}
			}
			// Whoever signs meanwhile waits for this write, or is already read as
			// signed: a status decided here never overwrites a new signature.
			$this->signRequestMapper->getByFileIdForUpdate($file->getId());
			$this->deleteIdentifyMethodIfNotExits($normalizedSigners, $file);
			$this->identifyMethod->clearCache();

			$this->sequentialSigningService->resetOrderCounter();
			$fileStatus = $data['status'] ?? null;
			// A send payload cannot reopen a finished file for signing. Observers do
			// not sign, so they can still be added to it.
			$isFinished = in_array($file->getStatusEnum(), [FileStatus::SIGNED, FileStatus::DELETED, FileStatus::CANCELED], true);
			$signerFileStatus = $isFinished ? FileStatus::DRAFT->value : $fileStatus;
			$notifyBySignRequestId = [];
			$deferNotifications = $signerFileStatus === FileStatus::ABLE_TO_SIGN->value
				&& $this->sequentialSigningService->isOrderedNumericFlow();

			foreach ($normalizedSigners as $signer) {
				$participantRole = ParticipantRole::fromNullable($signer['participantRole'] ?? null);
				$userProvidedOrder = isset($signer['signingOrder']) ? (int)$signer['signingOrder'] : null;
				$signingOrder = $participantRole->canSign()
					? $this->sequentialSigningService->determineSigningOrder($userProvidedOrder)
					: 0;
				$signerStatus = $signer['status'] ?? null;
				$shouldNotify = !isset($signer['notify']) || $signer['notify'] !== 0;
				// One logical signer write can contain multiple identify methods.
				// Each explicit write gets a distinct event, shared by its methods.
				$deliveryEventId = $shouldNotify ? 'sign-request-write:' . bin2hex(random_bytes(16)) : null;
				$lastSignRequest = null;

				$requesterSigningMethod = array_key_exists(RequestedSigningMethod::METADATA_KEY, $signer)
					? RequestedSigningMethod::fromInput($signer[RequestedSigningMethod::METADATA_KEY])
					: null;
				// Absent key means "leave frozen requirement unchanged" on updates.
				// Only default to false when creating a sign request that has no freeze yet.
				$requesterRequiresGeolocation = null;
				if (array_key_exists('deviceGeolocationRequired', $signer)) {
					$requesterRequiresGeolocation = filter_var(
						$signer['deviceGeolocationRequired'],
						FILTER_VALIDATE_BOOLEAN,
						FILTER_NULL_ON_FAILURE,
					) ?? false;
				}

				foreach ($signer['identifyMethods'] as $identifyMethod) {
					$lastSignRequest = $this->signRequestService->createOrUpdateSignRequest(
						identifyMethods: [
							$identifyMethod['method'] => $identifyMethod['value'],
						],
						displayName: $signer['displayName'] ?? '',
						description: $signer['description'] ?? null,
						notify: $shouldNotify && !($deferNotifications && $participantRole->canSign()),
						fileId: $file->getId(),
						signingOrder: $signingOrder,
						fileStatus: $participantRole->canSign() ? $signerFileStatus : $fileStatus,
						signerStatus: $signerStatus,
						participantRole: $participantRole,
						afterPersist: function (SignRequestEntity $signRequest) use ($file, $requesterRequiresGeolocation, $requesterSigningMethod): void {
							$requiresGeolocation = $requesterRequiresGeolocation;
							if ($requiresGeolocation === null && !$this->signerGeolocationPolicyService->getFrozenRequirement($signRequest) instanceof \OCA\Libresign\Enum\SignerGeolocationMode) {
								$requiresGeolocation = false;
							}
							if ($requiresGeolocation !== null) {
								$this->signerGeolocationPolicyService->persistEffectiveRequirement(
									$signRequest,
									$file,
									$requiresGeolocation,
								);
							}

							$this->requestedSigningMethodValidator->assertCanRequire(
								$file,
								$signRequest,
								$requesterSigningMethod ?? RequestedSigningMethod::forRequest($signRequest),
							);
							if ($requesterSigningMethod instanceof \OCA\Libresign\Service\Signing\RequestedSigningMethod) {
								$metadata = $signRequest->getMetadata() ?? [];
								$metadata[RequestedSigningMethod::METADATA_KEY] = $requesterSigningMethod->value;
								$signRequest->setMetadata($metadata);
								$this->signRequestMapper->update($signRequest);
							}
						},
						deliveryEventId: $deliveryEventId,
					);
					$return[] = $lastSignRequest;
					$notifyBySignRequestId[$lastSignRequest->getId()] = $shouldNotify;
				}
			}
			$this->activateCurrentOrder($file, $signerFileStatus, $notifyBySignRequestId, $deferNotifications);
			$this->cancelInvitationsOfWaitingSigners($file);
		}
		return $return;
	}

	/**
	 * Saving signers one at a time can leave the order the workflow has reached
	 * with nobody able to sign: when it does not start at 1, or when a signer
	 * joins an order whose earlier orders are already signed.
	 *
	 * @param array<int, bool> $notifyBySignRequestId
	 */
	private function activateCurrentOrder(FileEntity $file, ?int $fileStatus, array $notifyBySignRequestId, bool $deferNotifications): void {
		// The sidebar saves a reordered list as a draft before the requester sends it.
		if ($fileStatus === FileStatus::DRAFT->value) {
			return;
		}
		$sent = [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value];
		if (!in_array($file->getStatus(), $sent, true) && !in_array($fileStatus, $sent, true)) {
			return;
		}
		// Registered before activating: an update can fail after others were
		// already cached.
		foreach ($this->signRequestMapper->getByFileId($file->getId()) as $signRequest) {
			if (in_array($signRequest->getStatusEnum(), [SignRequestStatus::DRAFT, SignRequestStatus::ABLE_TO_SIGN], true)) {
				$this->activatedSignRequests[] = $signRequest;
			}
		}
		$recipients = $this->sequentialSigningService->activateCurrentOrder($file->getId());
		if ($deferNotifications) {
			// A later entry may introduce a lower order. Notify only the final ready set.
			$recipients = array_filter(
				$this->signRequestMapper->getByFileId($file->getId()),
				static fn (SignRequestEntity $request): bool => $request->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN,
			);
		}
		foreach ($recipients as $activated) {
			if (!($notifyBySignRequestId[$activated->getId()] ?? false)) {
				continue;
			}
			// As when the request is saved, the delivery is queued with the
			// transaction and sent once it commits.
			$deliveryEventId = 'sign-request-write:' . bin2hex(random_bytes(16));
			// It replaces an invitation not sent yet, such as the one queued when
			// this same write removed the signer who came before.
			$this->notifications->cancelPendingInvitations($activated->getId());
			foreach ($this->identifyMethod->getIdentifyMethodsFromSignRequestId($activated->getId()) as $methods) {
				foreach ($methods as $identifyMethod) {
					$identifyMethod->willNotifyUser(true);
					$identifyMethod->notify($deliveryEventId);
				}
			}
		}
	}

	/**
	 * A signer sent back to wait may still have an invitation not sent yet, from
	 * an earlier write or from this one. The signer is invited when the turn comes.
	 */
	private function cancelInvitationsOfWaitingSigners(FileEntity $file): void {
		foreach ($this->signRequestMapper->getByFileId($file->getId()) as $signRequest) {
			if ($signRequest->getStatusEnum() === SignRequestStatus::DRAFT) {
				$this->notifications->cancelPendingInvitations($signRequest->getId());
			}
		}
	}

	private function forgetActivatedSignRequests(): void {
		$activated = $this->activatedSignRequests;
		$this->activatedSignRequests = [];
		foreach ($activated as $signRequest) {
			try {
				$this->signRequestMapper->invalidateEntityCache($signRequest);
			} catch (\Exception $cacheError) {
				// The cache backend decides what it throws. It must not hide the
				// error that rolled the write back.
				$this->logger->warning('Unable to invalidate an activated sign request after rollback', [
					'signRequestId' => $signRequest->getId(),
					'exception' => $cacheError,
				]);
			}
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function saveVisibleElements(array $data, FileEntity $file): array {
		if (empty($data['visibleElements'])) {
			return [];
		}
		$this->throwIfVisibleElementsBelongToAnotherRequest($data['visibleElements'], $file);
		$elements = [];
		foreach ($data['visibleElements'] as $element) {
			if ($file->isEnvelope() && !empty($element['signRequestId'])) {
				$envelopeSignRequest = $this->signRequestMapper->getById((int)$element['signRequestId']);
				// Only translate if the provided SR belongs to the envelope itself
				if ($envelopeSignRequest->getFileId() === $file->getId()) {
					$childrenSrs = $this->signRequestMapper->getByEnvelopeChildrenAndIdentifyMethod($file->getId(), (int)$element['signRequestId']);
					foreach ($childrenSrs as $childSr) {
						if ($childSr->getFileId() === (int)$element['fileId']) {
							$element['signRequestId'] = $childSr->getId();
							break;
						}
					}
				}
			}

			$elements[] = $element;
		}
		return $this->fileElementService->saveVisibleElements($elements);
	}

	/**
	 * The person may only be allowed to change this request, so everything that
	 * an element refers to has to be part of it.
	 */
	private function throwIfVisibleElementsBelongToAnotherRequest(array $elements, FileEntity $file): void {
		$fileIdsOfRequest = [$file->getId()];
		if ($file->isEnvelope()) {
			foreach ($this->fileMapper->getChildrenFiles($file->getId()) as $childFile) {
				$fileIdsOfRequest[] = $childFile->getId();
			}
		}
		foreach ($elements as $element) {
			try {
				$fileIds = [
					empty($element['uuid'])
						? (int)($element['fileId'] ?? 0)
						: $this->fileMapper->getByUuid($element['uuid'])->getId(),
					$this->signRequestMapper->getById((int)($element['signRequestId'] ?? 0))->getFileId(),
				];
				if (!empty($element['elementId'])) {
					$fileIds[] = $this->fileElementMapper->getById((int)$element['elementId'])->getFileId();
				}
			} catch (DoesNotExistException) {
				$fileIds = [0];
			}
			if (array_diff($fileIds, $fileIdsOfRequest) !== []) {
				// TRANSLATORS Error shown when the position of a signature refers to a document or to a signer of another signature request.
				throw new LibresignException($this->l10n->t('The visible element does not belong to this signature request'));
			}
		}
	}

	public function validateNewRequestToFile(array $data): void {
		$this->validateNewFile($data);
		$this->validateSigners($data);
		$this->signingRequestValidator->validateFileStatus($data);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function validateNewFile(array $data): void {
		if (empty($data['name'])) {
			// TRANSLATORS Error shown when creating a signature request without a document file name.
			throw new \Exception($this->l10n->t('File name is required'));
		}
		$this->fileInputValidator->validateNewFile($data);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function validateSigners(array $data): void {
		if (empty($data['signers'])) {
			if (($data['status'] ?? FileStatus::ABLE_TO_SIGN->value) === FileStatus::DRAFT->value) {
				return;
			}
			// TRANSLATORS Error shown when creating a signature request without any signers.
			throw new \Exception($this->l10n->t('Empty signers list'));
		}
		if (!is_array($data['signers'])) {
			// TRANSLATION This message will be displayed when the request to API with the key signers has a value that is not an array
			// TRANSLATORS Error shown when the signers list in a signature request is not provided as a list.
			throw new \Exception($this->l10n->t('Signers list needs to be an array'));
		}

		// persistFile() reuses the file already registered for the node, so the
		// signers are checked against that request, as on an update by uuid.
		if (empty($data['uuid'])) {
			$data['uuid'] = $this->getFileOfNode($data)?->getUuid();
		}
		$this->signerValidator->validateIdentifySigners($data);
		$normalizedSigners = $this->signerValidator->normalizeRequestSigners($data['signers']);

		foreach ($normalizedSigners as $signer) {
			$this->identifyMethod->setAllEntityData($signer);
		}
	}

	public function unassociateToUser(int $fileId, int $signRequestId, bool $notify = true): void {
		$this->signerRemovalService->remove($fileId, $signRequestId, $notify);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function deleteRequestSignature(array $data): void {
		if (!empty($data['uuid'])) {
			$fileData = $this->fileMapper->getByUuid($data['uuid']);
		} elseif (!empty($data['file']['fileId'])) {
			$fileData = $this->fileMapper->getById($data['file']['fileId']);
		} else {
			// TRANSLATORS Error shown when a signature-request action is missing both the document identifier and the file object.
			throw new \Exception($this->l10n->t('Please provide either UUID or File object'));
		}
		// Same records as deleting the file, so an envelope takes its documents
		// with it, but the files themselves are kept.
		$this->fileService->delete($fileData->getId(), deleteFile: false);
	}
}
