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
use OCA\Libresign\Enum\SignerGeolocationMode;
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

			$saveData = [
				'name' => $data['name'] ?? $fileData['name'] ?? '',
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

	/** @return list<string> */
	public function getParticipantEmails(int $fileId): array {
		$emails = [];
		foreach ($this->signRequestMapper->getByFileId($fileId) as $request) {
			foreach ($this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($request->getId(), true) as $method) {
				if ($method->getIdentifierKey() === 'email') {
					$emails[] = strtolower($method->getIdentifierValue());
				}
			}
		}
		return $emails;
	}

	/**
	 * Append only new participants; existing records and their settings are not rewritten.
	 * @param list<array<string, mixed>> $signers
	 */
	public function appendDraftParticipants(IUser $user, string $uuid, array $signers): FileEntity {
		try {
			return $this->atomic(function () use ($user, $uuid, $signers): FileEntity {
				$this->signingRequestValidator->canRequestSign($user);
				$this->signingRequestValidator->validateExistingFile(['uuid' => $uuid, 'userManager' => $user]);
				$file = $this->fileMapper->lockForUpdate($this->fileMapper->getByUuid($uuid)->getId());
				$this->identifyMethod->clearCache();
				if ($file->getUserId() !== $user->getUID() || $file->getStatus() !== FileStatus::DRAFT->value
					|| $file->isEnvelope() || $file->getParentFileId() !== null) {
					throw new LibresignException('CSV import requires an owned single draft document');
				}
				$current = [];
				$emails = [];
				$order = 0;
				foreach ($this->signRequestMapper->getByFileIdForUpdate($file->getId()) as $request) {
					$methods = [];
					foreach ($this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($request->getId(), true) as $method) {
						$methods[] = ['method' => $method->getIdentifierKey(), 'value' => $method->getIdentifierValue()];
						if ($method->getIdentifierKey() === 'email') {
							$emails[strtolower($method->getIdentifierValue())] = true;
						}
					}
					$current[] = ['identifyMethods' => $methods, 'displayName' => $request->getDisplayName(),
						'participantRole' => $request->getParticipantRole(), 'signingOrder' => $request->getSigningOrder()];
					$order = max($order, $request->getSigningOrder());
				}
				foreach ($signers as &$signer) {
					$email = strtolower($signer['identifyMethods'][0]['value']);
					if (isset($emails[$email])) {
						throw new LibresignException('Duplicate participant email');
					}
					$emails[$email] = true;
					$signer['notify'] = 0;
					$signer['signingOrder'] = ++$order;
				}
				unset($signer);
				$this->signerValidator->validateIdentifySigners(['uuid' => $uuid, 'status' => 0, 'signers' => [...$current, ...$signers]]);
				$this->sequentialSigningService->setFile($file);
				$this->associateToSigners(['status' => 0, 'signers' => $signers], $file, true);
				return $file;
			}, $this->db);
		} catch (\OCP\DB\Exception $e) {
			if (in_array($e->getReason(), [\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT], true)) {
				throw new LibresignException('CSV import conflicted with another update. Refresh the draft and try again.', 0, $e);
			}
			throw $e;
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function save(array $data): FileEntity {
		$file = null;
		$createdNode = null;

		// Creating a storage node cannot be rolled back by the database transaction.
		// Resolve new content first, but leave already supplied node references alone.
		if ($this->hasNewStorageInput($data)) {
			$createdNode = $this->fileService->getNodeFromData($data);
			$data['file'] = ['fileNode' => $createdNode];
			unset($data['uploadedFile']);
		}

		try {
			$result = $this->atomic(function () use ($data, &$file, $createdNode): array {
				if (!empty($data['uuid'])) {
					$file = $this->fileMapper->lockForUpdate($this->fileMapper->getByUuid($data['uuid'])->getId());
					$this->identifyMethod->clearCache();
					$this->validateLockedExistingRequest($file, $data);
				}
				$result = $this->persistFile($data, $createdNode);
				$file = $result['file'];
				$data['status'] ??= $file->getStatus();
				$this->sequentialSigningService->setFile($file);
				$this->associateToSigners($data, $file);
				$this->propagateSignersToChildren($file, $data);
				$this->saveVisibleElements($data, $file);
				return $result;
			}, $this->db);
		} catch (\Throwable $e) {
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
			if ($file instanceof FileEntity) {
				try {
					$this->fileMapper->invalidateCachedEntity($file);
					$this->fileStatusService->invalidateCachedStatus($file);
				} catch (\Throwable $cacheError) {
					$this->logger->warning('Unable to invalidate request caches after rollback', [
						'errorType' => get_debug_type($cacheError),
					]);
				}
			}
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
		return $this->persistFile($data)['file'];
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

	/** Repeat existing file-sensitive guards after the coordinated writer lock. */
	private function validateLockedExistingRequest(FileEntity $file, array $data): void {
		$data['uuid'] = $file->getUuid();
		if (($data['userManager'] ?? null) instanceof IUser) {
			$this->signingRequestValidator->canRequestSign($data['userManager']);
			$this->signingRequestValidator->validateExistingFile($data);
		}
		$this->signingRequestValidator->validateWorkflowIsNotClosed($file);
		$this->signingRequestValidator->validateFileStatus($data);
		$this->signerValidator->validateIdentifySigners($data);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{file: FileEntity, becameReady: bool}
	 */
	private function persistFile(array $data, ?Node $createdNode = null): array {
		if (!empty($data['uuid'])) {
			$file = $this->fileMapper->getByUuid($data['uuid']);
			$this->filePolicyApplier->syncCoreFlowPolicies($file, $data);
			if ($file->isEnvelope()
				&& $file->getStatus() === FileStatus::DRAFT->value
				&& ($data['status'] ?? null) === FileStatus::ABLE_TO_SIGN->value
			) {
				// Resolve each draft document before freezing the envelope:
				// its frozen state also applies to children that have not transitioned yet.
				foreach ($this->fileMapper->getChildrenFiles($file->getId()) as $child) {
					$this->filePolicyApplier->syncCoreFlowPolicies($child, $data);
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
			if ($this->db->inTransaction()) {
				$file = $this->fileMapper->lockForUpdate($file->getId());
				$this->identifyMethod->clearCache();
				$this->validateLockedExistingRequest($file, $data);
			}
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
		$file->setName($this->removeExtensionFromName($name, $metadata));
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
	private function associateToSigners(array $data, FileEntity $file, bool $appendOnly = false): array {
		$return = [];
		if (!empty($data['signers'])) {
			$normalizedSigners = $this->signerValidator->normalizeRequestSigners($data['signers']);
			if (!$appendOnly) {
				$this->deleteIdentifyMethodIfNotExits($normalizedSigners, $file);
			}
			$this->identifyMethod->clearCache();

			$this->sequentialSigningService->resetOrderCounter();
			$fileStatus = $data['status'] ?? null;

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
						notify: $shouldNotify,
						fileId: $file->getId(),
						signingOrder: $signingOrder,
						fileStatus: $fileStatus,
						signerStatus: $signerStatus,
						participantRole: $participantRole,
						afterPersist: function (SignRequestEntity $signRequest) use ($file, $requesterRequiresGeolocation): void {
							$requiresGeolocation = $requesterRequiresGeolocation;
							if ($requiresGeolocation === null) {
								if ($this->signerGeolocationPolicyService->getFrozenRequirement($signRequest) instanceof SignerGeolocationMode) {
									return;
								}
								$requiresGeolocation = false;
							}
							$this->signerGeolocationPolicyService->persistEffectiveRequirement(
								$signRequest,
								$file,
								$requiresGeolocation,
							);
						},
						deliveryEventId: $deliveryEventId,
					);
					$return[] = $lastSignRequest;
				}
			}
		}
		return $return;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function saveVisibleElements(array $data, FileEntity $file): array {
		if (empty($data['visibleElements'])) {
			return [];
		}
		$persisted = [];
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

			$persisted[] = $this->fileElementService->saveVisibleElement($element);
		}
		return $persisted;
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
