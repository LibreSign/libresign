<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use DateTime;
use DateTimeZone;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\ExternalSigningPublicationRolledBackException;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCA\Libresign\Service\SequentialSigningService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File as NextcloudFile;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

final class PublicationCommitter implements PublicationTransaction {
	public function __construct(
		private IDBConnection $db,
		private SessionStore $sessions,
		private FileMapper $files,
		private SignRequestMapper $signRequests,
		private FileStatusService $fileStatuses,
		private SigningWorkflowStatusResolver $statusResolver,
		private SequentialSigningService $sequential,
		private NotificationDeliveryMapper $notificationDeliveries,
		private PublicationEligibility $eligibility,
		private IdDocApprovalGuard $identificationDocuments,
		private LoggerInterface $logger,
		private SignedFileWriter $writer,
	) {
	}

	/** @return array{file:FileEntity,activated:list<SignRequest>,previousStatus:int,session:array<string,int|string>} */
	#[\Override]
	public function commit(PublicationContext $context): array {
		$this->writeSignedFileUpdate($context);
		$committed = $this->commitWhileFilesAreLocked($context);

		$request = $context->signRequest;
		$request->setSigned($committed['signedAt']);
		$request->setSignedHash($context->signedHash);
		$request->setStatusEnum(SignRequestStatus::SIGNED);
		unset($committed['signedAt']);
		return $committed;
	}

	/** @return array{file:FileEntity,activated:list<SignRequest>,previousStatus:int,signedAt:DateTime,session:array<string,int|string>} */
	private function commitWhileFilesAreLocked(PublicationContext $context): array {
		$context->document->node->lock(ILockingProvider::LOCK_SHARED);
		try {
			$context->output->lock(ILockingProvider::LOCK_SHARED);
			try {
				return $this->commitInTransaction($context);
			} finally {
				$this->releaseSharedLock($context->output, 'output');
			}
		} finally {
			$this->releaseSharedLock($context->document->node, 'source');
		}
	}

	/** @return array{file:FileEntity,activated:list<SignRequest>,previousStatus:int,signedAt:DateTime,session:array<string,int|string>} */
	private function commitInTransaction(PublicationContext $context): array {
		$signers = [];
		try {
			return $this->transaction(function () use ($context, &$signers): array {
				return $this->publish($context, $signers);
			});
		} catch (\Throwable $exception) {
			$this->forgetUncommittedSigners($signers);
			throw $exception;
		}
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function transaction(callable $operation): mixed {
		$this->db->beginTransaction();
		try {
			$result = $operation();
		} catch (\Throwable $exception) {
			$this->db->rollBack();
			if ($exception instanceof ExternalSigningPublicationClosedException) {
				throw $exception;
			}
			throw new ExternalSigningPublicationRolledBackException($exception);
		}
		$this->db->commit();
		return $result;
	}

	/**
	 * @param list<SignRequest> $signers
	 * @return array{file:FileEntity,activated:list<SignRequest>,previousStatus:int,signedAt:DateTime,session:array<string,int|string>}
	 */
	private function publish(PublicationContext $context, array &$signers): array {
		$requestId = (int)$context->signRequest->getId();
		$fileId = (int)$context->file->getId();
		$locked = $this->files->getByIdForUpdate($fileId);
		$previousStatus = $locked->getStatus();
		$this->eligibility->assertOpen($locked);
		$this->assertCurrentSource($locked, $context);
		$signers = $this->signRequests->getByFileIdForUpdate($fileId);
		$now = new DateTime('now', new DateTimeZone('UTC'));
		$this->claimSignRequest($requestId, $fileId, $context->signedHash, $now);
		$this->storeSignerCertificate($requestId, $context);
		$request = $this->lockedRequest($signers, $requestId);
		$request->setSigned($now);
		$request->setSignedHash($context->signedHash);
		$request->setStatusEnum(SignRequestStatus::SIGNED);
		$activated = $this->advanceSigners($locked, $request, $context, $signers);
		$session = $this->sessions->markCompleted(
			$context->sessionId, $context->actorId, $context->sessionRevision,
			$context->document->revision, $context->document->pdf, $context->certificatePem,
		);
		return [
			'file' => $locked,
			'activated' => $activated,
			'previousStatus' => $previousStatus,
			'signedAt' => $now,
			'session' => $session,
		];
	}

	/** @param list<SignRequest> $signers */
	private function lockedRequest(array $signers, int $requestId): SignRequest {
		foreach ($signers as $signer) {
			if ($signer->getId() === $requestId) {
				return $signer;
			}
		}
		throw new ExternalSigningPublicationClosedException('Signing request no longer exists');
	}

	/** @param list<SignRequest> $signers */
	private function forgetUncommittedSigners(array $signers): void {
		try {
			foreach ($signers as $signer) {
				$this->signRequests->invalidateEntityCache($signer);
			}
		} catch (\Throwable $exception) {
			try {
				$this->logger->error('Publication cache cleanup failed', ['exceptionClass' => $exception::class]);
			} catch (\Throwable) {
			}
		}
	}

	private function releaseSharedLock(NextcloudFile $node, string $role): void {
		try {
			$node->unlock(ILockingProvider::LOCK_SHARED);
		} catch (\Throwable $exception) {
			try {
				$this->logger->error('Publication lock release failed', [
					'role' => $role, 'exceptionClass' => $exception::class,
				]);
			} catch (\Throwable) {
			}
		}
	}

	private function assertCurrentSource(FileEntity $locked, PublicationContext $context): void {
		if ($locked->getSignedNodeId() !== $context->file->getSignedNodeId()
			|| $locked->getNodeId() !== $context->file->getNodeId()) {
			throw new ExternalSigningPublicationClosedException('Document revision changed during publication');
		}
		if (!$context->update instanceof \OCA\Libresign\Service\Signing\External\SignedFileUpdate) {
			$this->assertSourceUnchanged($context);
		}
		DocumentRevision::freshEntry($context->output);
		if (!hash_equals($context->signedHash, hash('sha256', $context->output->getContent()))) {
			throw new ExternalSigningPublicationClosedException('Signed PDF changed during publication');
		}
	}

	private function assertSourceUnchanged(PublicationContext $context): void {
		try {
			$context->document->assertUnchanged();
		} catch (\DomainException $exception) {
			throw new ExternalSigningPublicationClosedException($exception->getMessage(), 0, $exception);
		}
	}

	/** Outside the transaction, because a rollback would undo the file cache but not the written bytes. */
	private function writeSignedFileUpdate(PublicationContext $context): void {
		if (!$context->update instanceof \OCA\Libresign\Service\Signing\External\SignedFileUpdate || $context->pendingContent === null) {
			return;
		}
		try {
			$written = $this->writer->replace($context->output, $context->update->previousSha256, $context->pendingContent);
		} catch (\Throwable $exception) {
			throw new ExternalSigningPublicationRolledBackException($exception);
		}
		if (!$written) {
			throw new ExternalSigningPublicationClosedException('Signed PDF changed during publication');
		}
	}

	private function claimSignRequest(int $requestId, int $fileId, string $hash, DateTime $now): void {
		$qb = $this->db->getQueryBuilder();
		$claimed = $qb->update('libresign_sign_request')
			->set('signed', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->set('signed_hash', $qb->createNamedParameter($hash))
			->set('status', $qb->createNamedParameter(SignRequestStatus::SIGNED->value, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(SignRequestStatus::ABLE_TO_SIGN->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('signed'))
			->andWhere($qb->expr()->isNull('signed_hash'))
			->executeStatement();
		if ($claimed !== 1) {
			throw new ExternalSigningPublicationClosedException('Signing request already completed or changed concurrently');
		}
	}

	/**
	 * @param list<SignRequest> $signers
	 * @return list<SignRequest>
	 */
	private function advanceSigners(FileEntity $locked, SignRequest $request, PublicationContext $context, array $signers): array {
		$locked->setSignedNodeId($context->output->getId());
		$locked->setSignedHash($context->signedHash);
		$fileId = (int)$locked->getId();
		$newStatus = $this->statusResolver->resolve($locked, $signers);
		if ($newStatus instanceof \OCA\Libresign\Enum\FileStatus) {
			$locked->setStatus($newStatus->value);
		}
		$this->identificationDocuments->clearCompletedReservation($locked);
		$this->fileStatuses->updateForQueuedJob($locked);
		$this->notificationDeliveries->cancelPendingInvitations((int)$request->getId());
		$this->sequential->setFile($locked);
		return $this->sequential->activateNextOrder($fileId, $request->getSigningOrder());
	}

	private function storeSignerCertificate(int $requestId, PublicationContext $context): void {
		$certificate = openssl_x509_parse($context->certificatePem);
		if (!is_array($certificate)) {
			throw new \DomainException('Invalid external signing certificate');
		}
		$qb = $this->db->getQueryBuilder();
		$raw = $qb->select('metadata')->from('libresign_sign_request')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->executeQuery()->fetchOne();
		$metadata = $raw === null || $raw === false || $raw === '' ? [] : json_decode((string)$raw, true, 64, JSON_THROW_ON_ERROR);
		if (!is_array($metadata) || (array_is_list($metadata) && $metadata !== [])) {
			throw new \DomainException('Malformed signer metadata');
		}
		$connection = $this->sessions->connectionForPublication($context->sessionId, $requestId, $context->actorId);
		$metadata = SignerConnection::apply($metadata, $connection);
		$metadata['certificate_info'] = [];
		foreach (['serialNumber', 'serialNumberHex', 'hash', 'subject'] as $field) {
			if (isset($certificate[$field])) {
				$metadata['certificate_info'][$field] = $certificate[$field];
			}
		}
		$metadata['external_signing'] = ['sessionId' => $context->sessionId, 'driver' => $context->driverId];
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_sign_request')
			->set('metadata', $qb->createNamedParameter(json_encode($metadata, JSON_THROW_ON_ERROR)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
