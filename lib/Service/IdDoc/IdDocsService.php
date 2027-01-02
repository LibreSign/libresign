<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\FileTypeMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Exception\FileProcessingValidationException;
use OCA\Libresign\Exception\IdDocsUploadValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\DAV\UUIDUtil;

class IdDocsService {
	use TTransactional;

	public function __construct(
		private IL10N $l10n,
		private FileTypeMapper $fileTypeMapper,
		private FileInputValidator $fileInputValidator,
		private IdentityDocumentValidator $identityDocumentValidator,
		private RequestSignatureService $requestSignatureService,
		private IdDocsMapper $idDocsMapper,
		private FileMapper $fileMapper,
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodMapper $identifyMethodMapper,
		private ITimeFactory $timeFactory,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private IdDocSubmissionNotifier $submissionNotifier,
	) {
	}

	/**
	 * @param array<string, mixed> $file
	 */
	private function validateTypeOfFile(int $fileIndex, array $file): void {
		$profileFileTypes = $this->fileTypeMapper->getTypes();
		if (!array_key_exists($file['type'], $profileFileTypes)) {
			throw new IdDocsUploadValidationException(json_encode([
				'type' => 'danger',
				'file' => $fileIndex,
				// TRANSLATORS Error shown when an uploaded identity document has an unsupported file type.
				'message' => $this->l10n->t('Invalid file type.')
			]));
		}
	}

	/**
	 * Validate every declared type and reject duplicates within the submitted
	 * batch before any file is persisted. Database checks alone cannot detect
	 * another document of the same type in this still-uncommitted batch.
	 */
	private function validateDocumentTypesInBatch(array $files): void {
		$seen = [];
		foreach ($files as $fileIndex => $file) {
			$this->validateTypeOfFile($fileIndex, $file);
			if (isset($seen[$file['type']])) {
				throw new IdDocsUploadValidationException(json_encode([
					'type' => 'danger',
					'file' => $fileIndex,
					// TRANSLATORS Validation error when an identity document of the same type is already included in this upload.
					'message' => $this->l10n->t('A file of this type has been associated.'),
				]));
			}
			$seen[$file['type']] = true;
		}
	}

	/**
	 * @param array<string, mixed> $file
	 */
	private function validateIdDoc(int $fileIndex, array $file, IUser $user): void {
		try {
			$this->identityDocumentValidator->validateFileTypeExists($file['type']);
			$this->fileInputValidator->validateNewFile($file, FileInputValidator::TYPE_ACCOUNT_DOCUMENT, $user);
			$this->identityDocumentValidator->validateUserHasNoFileWithThisType($user->getUID(), $file['type']);
		} catch (LibresignException $e) {
			throw new IdDocsUploadValidationException(json_encode([
				'type' => 'danger',
				'file' => $fileIndex,
				'message' => $e->getMessage()
			]), previous: $e);
		}
	}

	/**
	 * `file` of each entry is the HTTP `LibresignNewFile` payload; its node
	 * id is normalized once here, the same boundary the signature request has.
	 */
	private function normalizeNodeIds(array $files): array {
		foreach ($files as $fileIndex => $fileData) {
			if (!is_array($fileData) || !is_array($fileData['file'] ?? null)) {
				continue;
			}
			try {
				$files[$fileIndex]['file'] = $this->fileInputValidator->normalizeNodeId($fileData['file'], FileInputValidator::TYPE_ACCOUNT_DOCUMENT);
			} catch (LibresignException $e) {
				throw new IdDocsUploadValidationException(json_encode([
					'type' => 'danger',
					'file' => $fileIndex,
					'message' => $e->getMessage(),
				]), previous: $e);
			}
		}
		return $files;
	}

	public function validateIdDocs(array $files, IUser $user): void {
		$this->validateDocumentTypesInBatch($files);
		foreach ($files as $fileIndex => $file) {
			$this->validateIdDoc($fileIndex, $file, $user);
		}
	}

	public function addIdDocs(array $files, IUser $user): void {
		$files = $this->normalizeNodeIds($files);
		$this->validateIdDocs($files, $user);
		$bucket = $this->idDocsMapper->prepareAccountUploadLock($user->getUID());

		foreach ($files as &$file) {
			$file['userManager'] = $user;
			$file['name'] ??= $file['type'];
		}
		unset($file);

		$this->withUploadBatch($files, function (array $prepared, IdDocUploadBatch $batch) use ($user, $bucket): void {
			$this->idDocsMapper->lockForAccountUpload($bucket);
			foreach ($prepared as $index => $file) {
				try {
					$this->identityDocumentValidator->validateUserHasNoFileWithThisType($user->getUID(), $file['type']);
				} catch (LibresignException $e) {
					throw $this->uploadValidationError($index, $e);
				}
			}
			$this->persistAccountDocuments($prepared, $user, $batch);
		});
		$this->submissionNotifier->flushCommitted();
	}

	private function persistAccountDocuments(array $files, IUser $user, IdDocUploadBatch $batch): void {
		foreach ($files as $fileIndex => $fileData) {
			$file = $this->saveIdDocFile($fileIndex, $fileData, $batch);

			$signRequest = new SignRequestEntity();
			$signRequest->setFileId($file->getId());
			$signRequest->setDisplayName($user->getDisplayName());
			$signRequest->setUuid(UUIDUtil::getUUID());
			$signRequest->setCreatedAt($this->timeFactory->getDateTime());
			$this->signRequestMapper->insert($signRequest);
			$batch->trackRequest($signRequest);

			$identifyMethod = new IdentifyMethod();
			$identifyMethod->setSignRequestId($signRequest->getId());
			$identifyMethod->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
			$identifyMethod->setIdentifierValue($user->getUID());
			$identifyMethod->setRequirement(IdentifyMethodRequirement::REQUIRED->value);
			$this->identifyMethodMapper->insert($identifyMethod);

			$document = $this->idDocsMapper->save($file->getId(), $signRequest->getId(), $user->getUID(), $fileData['type']);
			$this->submissionNotifier->queue($document, $file, $signRequest, $user->getUID());
		}
	}

	public function addFilesToDocumentFolder(array $files, SignRequest $signRequest): void {
		$files = $this->normalizeNodeIds($files);
		$this->validateDocumentTypesInBatch($files);
		// Store documents under the owner of the file being signed, where later
		// lookups expect them; without an owner use the unauthenticated appdata folder.
		$owner = $this->getOwnerOfSignedFile($signRequest);
		foreach ($files as &$file) {
			$file['signRequest'] = $signRequest;
			$file['name'] ??= $file['type'];
			if ($owner instanceof IUser) {
				$file['userManager'] = $owner;
			}
		}
		unset($file);

		$this->withUploadBatch($files, function (array $prepared, IdDocUploadBatch $batch) use ($signRequest): void {
			$this->signRequestMapper->lockForIdDocUpload($signRequest->getId());
			foreach ($prepared as $index => $file) {
				try {
					$this->identityDocumentValidator->validateSignRequestHasNoActiveFileWithType($signRequest->getId(), $file['type']);
				} catch (LibresignException $e) {
					throw $this->uploadValidationError($index, $e);
				}
			}
			foreach ($prepared as $index => $fileData) {
				$file = $this->saveIdDocFile($index, $fileData, $batch);
				$document = $this->idDocsMapper->save($file->getId(), $signRequest->getId(), null, $fileData['type']);
				$this->submissionNotifier->queue($document, $file, $signRequest, null);
			}
		});
		$this->submissionNotifier->flushCommitted();
	}

	private function withUploadBatch(array $files, callable $persist): void {
		$batch = new IdDocUploadBatch();
		$committing = false;
		try {
			foreach ($files as $index => &$data) {
				try {
					$data = $this->requestSignatureService->prepareStorageForSave($data, $batch->trackNode(...));
				} catch (FileProcessingValidationException $e) {
					throw $this->uploadValidationError($index, $e);
				}
			}
			unset($data);

			$this->atomic(function () use ($persist, $files, $batch, &$committing): void {
				$persist($files, $batch);
				$committing = true;
			}, $this->db);
		} catch (\Throwable $e) {
			// Storage is created before the transaction, so it remains resolvable
			// after rollback. A failed commit can be ambiguous; never delete
			// storage that might already have committed LibreSign records.
			if (!$committing) {
				$batch->rollbackStorage($this->logger);
			}
			$batch->invalidateCaches($this->fileMapper, $this->signRequestMapper, $this->logger);
			throw $e;
		}
	}

	/** Only explicitly classified file-input errors may reach the upload response. */
	private function saveIdDocFile(int $fileIndex, array $dataToSave, IdDocUploadBatch $batch): FileEntity {
		try {
			$file = $this->requestSignatureService->saveFile($dataToSave);
			$batch->trackFile($file);
			return $file;
		} catch (FileProcessingValidationException $e) {
			throw $this->uploadValidationError($fileIndex, $e);
		}
	}

	private function uploadValidationError(int $index, LibresignException $exception): IdDocsUploadValidationException {
		return new IdDocsUploadValidationException(json_encode([
			'type' => 'danger',
			'file' => $index,
			'message' => $exception->getMessage(),
		]), previous: $exception);
	}

	private function getOwnerOfSignedFile(SignRequest $signRequest): ?IUser {
		$signedFileId = $signRequest->getFileId();
		if (!$signedFileId) {
			return null;
		}
		try {
			$signedFile = $this->fileMapper->getById($signedFileId);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return null;
		}
		return $this->userManager->get($signedFile->getUserId());
	}

	public function list(array $filter, ?int $page = null, ?int $length = null, array $sort = [], bool $includeReviewer = false): array {
		$page ??= 1;
		$length ??= $this->appConfig->getValueInt(Application::APP_ID, 'length_of_page', 100);
		$data = $this->idDocsMapper->list($filter, $page, $length, $sort);
		if (!$includeReviewer) {
			foreach ($data['data'] as &$entry) {
				if (isset($entry['rejection'])) {
					unset($entry['rejection']['by']);
				}
			}
			unset($entry);
		}
		$data['pagination']->setRouteName('ocs.libresign.File.list');
		$pagination = $data['pagination']->getPagination($page, $length, $filter);
		return [
			'data' => $data['data'],
			'pagination' => $pagination,
		];
	}

	public function deleteIdDoc(int $nodeId, IUser $user): void {
		if ($this->identityDocumentValidator->userCanApproveValidationDocuments($user, false)) {
			$idDocs = $this->idDocsMapper->getByNodeId($nodeId);
		} else {
			$this->identityDocumentValidator->validateIdDocIsOwnedByUser($nodeId, $user->getUID());
			$idDocs = $this->idDocsMapper->getByUserIdAndNodeId($user->getUID(), $nodeId);
		}
		$this->deleteDocumentRecord($idDocs);
	}

	public function deleteIdDocBySignRequest(int $nodeId, SignRequest $signRequest): void {
		$this->identityDocumentValidator->validateIdDocBelongsToSignRequest($nodeId, $signRequest->getId());
		$idDocs = $this->idDocsMapper->getBySignRequestIdAndNodeId($signRequest->getId(), $nodeId);
		$this->deleteDocumentRecord($idDocs);
	}

	private function deleteDocumentRecord(IdDocs $document): void {
		if ($document->getRejectedAt() !== null) {
			// TRANSLATORS Error shown when trying to delete a rejected identification document that must remain in the audit history.
			throw new LibresignException($this->l10n->t('Rejected documents are retained for audit purposes.'));
		}
		$this->atomic(function () use ($document): void {
			$file = $this->fileMapper->lockForIdDocDecision($document->getFileId());
			if ($file->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value) {
				// TRANSLATORS Error when a document cannot be deleted while an approval is being signed.
				throw new LibresignException($this->l10n->t('This document is being signed.'));
			}
			if (!$this->idDocsMapper->deleteIfUnrejected($document)) {
				// TRANSLATORS Error shown when trying to delete a rejected identification document that must remain in the audit history.
				throw new LibresignException($this->l10n->t('Rejected documents are retained for audit purposes.'));
			}
			$this->fileMapper->delete($file);
		}, $this->db);
	}

	public function getIdDocsByUser(IUser $user): array {
		$idDocs = $this->idDocsMapper->getByUserId($user->getUID());
		$files = [];
		foreach ($idDocs as $idDoc) {
			$file = $this->fileMapper->getById($idDoc->getFileId());
			$files[] = [
				'nodeId' => $file->getNodeId(),
				'fileId' => $idDoc->getFileId(),
				'type' => $idDoc->getFileType(),
				'name' => $file->getName(),
			];
		}
		return $files;
	}
}
