<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningHoldException;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCA\Libresign\Service\Signing\External\NativeSigningHold;
use OCA\Libresign\Service\SignRequest\Error\SignRequestErrorReporter;
use OCA\Libresign\Service\SignRequest\ProgressService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICredentialsManager;
use Psr\Log\LoggerInterface;

class SignJobCoordinator {
	use TTransactional;

	public function __construct(
		private FileMapper $fileMapper,
		private SignRequestMapper $signRequestMapper,
		private SignFileService $signFileService,
		private FolderService $folderService,
		private IUserManager $userManager,
		private ICredentialsManager $credentialsManager,
		private ProgressService $progressService,
		private SignRequestErrorReporter $signRequestErrorReporter,
		private LoggerInterface $logger,
		private FileStatusService $statuses,
		private IDBConnection $db,
		private IdDocApprovalGuard $idDocApprovalGuard,
		private NativeSigningHold $nativeSigningHold,
		private SigningWorkflowStatusResolver $statusResolver,
		private SigningAttemptGuard $attemptGuard,
		private QueuedSigningJobs $queuedJobs,
	) {
	}

	/**
	 * @param array<string, mixed> $argument
	 */
	public function runSignFile(array $argument): bool {
		$file = null;
		$signRequest = null;
		$signingStarted = false;
		try {
			if ($argument === []) {
				throw new \InvalidArgumentException('SignFileJob: Cannot proceed with empty arguments');
			}

			[$fileId, $signRequestId] = $this->requireIds($argument, 'SignFileJob');
			[$file, $signRequest] = $this->loadEntities($fileId, $signRequestId);
			$this->progressService->clearSignRequestError($signRequest->getUuid());
			$this->hydrateSignService($argument, $file, $signRequest);
			$this->nativeSigningHold->assertNativeSigningAllowed($signRequest);
			if ($file->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value) {
				$this->markInProgress($file);
			}

			$signingStarted = true;
			$this->signFileService->sign(true);
			return true;
		} catch (\Exception $e) {
			$refusedForExternalSigning = $e instanceof ExternalSigningHoldException;
			// The hold is checked before anything is signed, so a refusal raised inside
			// the service has nothing to undo either. Give the identification document
			// its reservation back while its attempt is still running, before the
			// refusal marks the attempt as failed.
			if (($refusedForExternalSigning || !$signingStarted) && $file !== null && $signRequest !== null) {
				$this->releaseBeforeSigning($file, $signRequest);
			}
			if ($refusedForExternalSigning && $file !== null && $signRequest !== null) {
				$this->releaseRefusedSigning($file, $signRequest);
			}
			$this->signRequestErrorReporter->error('SignFileJob failed', [
				'exception' => $e,
				'fileId' => $file?->getId() ?? ($argument['fileId'] ?? null),
				'signRequestId' => $signRequest?->getId() ?? ($argument['signRequestId'] ?? null),
				'signRequestUuid' => $signRequest?->getUuid() ?? ($argument['signRequestUuid'] ?? null),
			]);
			return false;
		} finally {
			$this->deleteCredentials($argument);
		}
	}

	/**
	 * @param array<string, mixed> $argument
	 */
	public function runSignSingleFile(array $argument): bool {
		$fileId = $argument['fileId'] ?? null;
		$signRequestId = $argument['signRequestId'] ?? null;
		$file = null;
		$signRequest = null;
		$signingStarted = false;

		try {
			if ($argument === []) {
				throw new \InvalidArgumentException('SignSingleFileJob: Cannot proceed with empty arguments');
			}

			[$fileId, $signRequestId] = $this->requireIds($argument, 'SignSingleFileJob');
			[$file, $signRequest] = $this->loadEntities($fileId, $signRequestId);
			$this->progressService->clearSignRequestError($signRequest->getUuid());
			$this->hydrateSignService($argument, $file, $signRequest);
			$this->nativeSigningHold->assertNativeSigningAllowed($signRequest);

			if (!$this->idDocApprovalGuard->isIdentificationDocument($file)) {
				$this->markInProgress($file);
			}

			$signingStarted = true;
			$this->signFileService->signSingleFile($file, $signRequest);
			return true;
		} catch (\Exception $e) {
			$refusedForExternalSigning = $e instanceof ExternalSigningHoldException;
			// The hold is checked before anything is signed, so a refusal raised inside
			// the service has nothing to undo either. Give the identification document
			// its reservation back while its attempt is still running, before the
			// refusal marks the attempt as failed.
			if (($refusedForExternalSigning || !$signingStarted) && $file !== null && $signRequest !== null) {
				$this->releaseBeforeSigning($file, $signRequest);
			}
			if ($refusedForExternalSigning && $file !== null && $signRequest !== null) {
				$this->releaseRefusedSigning($file, $signRequest);
			}
			$this->signRequestErrorReporter->error('SignSingleFileJob failed for file {fileId}', [
				'exception' => $e,
				'fileId' => $file?->getId() ?? ($argument['fileId'] ?? null),
				'signRequestId' => $signRequest?->getId() ?? ($argument['signRequestId'] ?? null),
				'signRequestUuid' => $signRequest?->getUuid() ?? ($argument['signRequestUuid'] ?? null),
			]);
			return false;
		} finally {
			$this->deleteCredentials($argument);
		}
	}

	/**
	 * @param array<string, mixed> $argument
	 * @return array{0:int,1:int}
	 */
	private function requireIds(array $argument, string $jobName): array {
		$fileId = $argument['fileId'] ?? null;
		$signRequestId = $argument['signRequestId'] ?? null;
		if ($fileId === null || $signRequestId === null) {
			$this->logger->error($jobName . ': Background job missing required arguments', [
				'jobName' => $jobName,
				'hasFileId' => $fileId !== null,
				'hasSignRequestId' => $signRequestId !== null,
				'argumentKeys' => array_keys($argument),
				'argumentCount' => count($argument),
			]);
			throw new \InvalidArgumentException($jobName . ': Missing fileId or signRequestId');
		}
		return [$fileId, $signRequestId];
	}

	/**
	 * @return array{0:FileEntity,1:SignRequestEntity}
	 */
	private function loadEntities(int $fileId, int $signRequestId): array {
		$file = $this->fileMapper->getById($fileId);
		$signRequest = $this->signRequestMapper->getById($signRequestId);
		return [$file, $signRequest];
	}

	private function resolveUser(?string $userId): ?IUser {
		if (empty($userId)) {
			return null;
		}
		return $this->userManager->get($userId);
	}

	private function retrieveCredentials(IUser $user, ?string $credentialsId): ?array {
		if (empty($credentialsId)) {
			return null;
		}
		return $this->credentialsManager->retrieve($user->getUID(), $credentialsId);
	}

	/**
	 * @param array<string, mixed> $argument
	 */
	private function hydrateSignService(array $argument, FileEntity $file, SignRequestEntity $signRequest): void {
		$user = $this->resolveUser($argument['userId']);
		// Always reset the context: one worker can process several signers.
		$this->signFileService->setSignatureSessionId(
			$argument['isExternalSigner'] ? ($argument['signatureSessionId'] ?? null) : null,
		);

		$credentials = null;
		if ($user instanceof IUser && !$argument['isExternalSigner']) {
			$this->folderService->setUserId($user->getUID());
			$credentials = $this->retrieveCredentials($user, $argument['credentialsId'] ?? null);
		}

		if ($argument['isExternalSigner']) {
			$this->signFileService->setSignWithoutPassword(true);
		} elseif ($credentials === null || ($credentials['signWithoutPassword'] ?? false)) {
			$this->signFileService->setSignWithoutPassword(true);
		} elseif ($credentials && !empty($credentials['password'])) {
			$this->signFileService->setPassword($credentials['password']);
		}

		if (!empty($argument['userUniqueIdentifier'])) {
			$this->signFileService->setUserUniqueIdentifier($argument['userUniqueIdentifier']);
		}

		if (!empty($argument['friendlyName'])) {
			$this->signFileService->setFriendlyName($argument['friendlyName']);
		}

		if (!empty($argument['signatureMethod'])) {
			$this->signFileService->setSignatureMethod($argument['signatureMethod']);
		}

		$this->signFileService
			->setLibreSignFile($file)
			->setSignRequest($signRequest)
			->setCurrentUser($user)
			->storeUserMetadata($argument['metadata'] ?? [])
			->setVisibleElements($argument['visibleElements'] ?? []);
	}

	private function releaseRefusedSigning(FileEntity $file, SignRequestEntity $refusedSignRequest): void {
		try {
			$jobId = $refusedSignRequest->getMetadata()[SigningAttemptGuard::METADATA_KEY]['jobId'] ?? null;
			$this->attemptGuard->releaseRefusedAttempt($refusedSignRequest->getId(), is_string($jobId) ? $jobId : null);
			$this->restoreQueuedStatus($file, $refusedSignRequest);
		} catch (\Exception $e) {
			$this->logger->warning('Unable to release a signing refused for an external signature', ['exception' => $e]);
		}
	}

	private function restoreQueuedStatus(FileEntity $file, SignRequestEntity $refusedSignRequest): void {
		if ($file->getStatus() !== FileStatus::SIGNING_IN_PROGRESS->value
			|| $this->idDocApprovalGuard->isIdentificationDocument($file)) {
			return;
		}
		$signers = $this->signRequestMapper->getByFileId($file->getId());
		foreach ($signers as $signer) {
			if ($signer->getId() !== $refusedSignRequest->getId()
				&& ($signer->getMetadata()[SigningAttemptGuard::METADATA_KEY]['phase'] ?? null) === 'running') {
				return;
			}
		}
		if ($this->anotherSignerIsQueued($file, $refusedSignRequest, $signers)) {
			return;
		}
		$file->setStatusEnum($this->statusResolver->resolve($file, $signers) ?? FileStatus::ABLE_TO_SIGN);
		$this->statuses->update($file);
	}

	/** @param list<SignRequestEntity> $signers */
	private function anotherSignerIsQueued(FileEntity $file, SignRequestEntity $refusedSignRequest, array $signers): bool {
		foreach ($this->queuedJobs->forFile($file->getId()) as $job) {
			if ($job['signRequestId'] !== $refusedSignRequest->getId()
				&& !$this->jobAlreadyRefused($job, $signers)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A job leaves the queue only after its handler returns, so a worker refused at
	 * the same moment is still listed. Its failed attempt tells it will not sign.
	 *
	 * @param array{id: int, signRequestId: int} $job
	 * @param list<SignRequestEntity> $signers
	 */
	private function jobAlreadyRefused(array $job, array $signers): bool {
		foreach ($signers as $signer) {
			if ($signer->getId() !== $job['signRequestId']) {
				continue;
			}
			$attempt = $signer->getMetadata()[SigningAttemptGuard::METADATA_KEY] ?? [];
			return ($attempt['phase'] ?? null) === 'failed'
				&& ($attempt['jobId'] ?? null) === (string)$job['id'];
		}
		return false;
	}

	/**
	 * The status time tells a running job from an interrupted one, so it is
	 * set when the worker starts: a job can wait in the queue for longer than
	 * the stale timeout.
	 */
	private function markInProgress(FileEntity $file): void {
		try {
			$current = $this->atomic(function () use ($file): FileEntity {
				$locked = $this->fileMapper->getByIdForUpdate($file->getId());
				$locked->setStatusEnum(FileStatus::SIGNING_IN_PROGRESS);
				return $this->statuses->updateForQueuedJob($locked);
			}, $this->db);
		} catch (DoesNotExistException $e) {
			$this->fileMapper->invalidateCachedEntity($file);
			throw new \RuntimeException('The file was deleted before signing started', 0, $e);
		}
		$file->setStatus($current->getStatus());
		$file->setMetadata($current->getMetadata() ?? []);
		$this->statuses->onQueuedJobCommitted($current);
	}

	private function releaseBeforeSigning(FileEntity $file, SignRequestEntity $request): void {
		try {
			$this->idDocApprovalGuard->releaseQueuedBeforeSigning($file, $request);
		} catch (\Exception $e) {
			$this->logger->warning('Unable to release identification document approval after worker preparation failed', ['exception' => $e]);
		}
	}

	/** Also clean credentials for jobs safely skipped by the recovery guard. */
	public function discardJobCredentials(array $argument): void {
		$this->deleteCredentials($argument);
	}

	/**
	 * @param array<string, mixed> $argument
	 */
	private function deleteCredentials(array $argument): void {
		$credentialsId = $argument['credentialsId'] ?? null;
		// External signers store their credentials in the anonymous vault, not
		// under the file owner's user ID used for file resolution in the job.
		$userId = ($argument['isExternalSigner'] ?? false) ? '' : ($argument['userId'] ?? null);
		if (empty($credentialsId) || $userId === null) {
			return;
		}
		try {
			// Anonymous signers store their temporary credentials under userId ''.
			$this->credentialsManager->delete($userId, $credentialsId);
		} catch (\Exception $e) {
			// Cleanup must not turn a completed signature into an uncertain attempt.
			$this->logger->warning('Unable to delete temporary signing credentials', ['exception' => $e]);
		}
	}
}
