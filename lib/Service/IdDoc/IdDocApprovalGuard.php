<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\SigningAttemptGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/** Serialize the approval reservation with rejection, not the expensive signing engine. */
class IdDocApprovalGuard {
	use TTransactional;

	private const string PREVIOUS_STATUS = 'id_doc_approval_previous_status';

	public function __construct(
		private IdDocsMapper $documents,
		private FileMapper $files,
		private FileStatusService $statuses,
		private IDBConnection $db,
		private IL10N $l10n,
		private LoggerInterface $logger,
		private SignRequestMapper $requests,
	) {
	}

	public function isIdentificationDocument(File $file): bool {
		try {
			$this->documents->getByFileId($file->getId());
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}

	public function assertSignable(File $file): File {
		if ($this->isIdentificationDocument($file)) {
			return $this->lockAndValidate($file, true);
		}
		return $file;
	}

	/** Called inside the queue transaction before persisting its job and status. */
	public function assertCanQueue(File $file): void {
		$current = $this->lockAndValidate($file, false);
		$metadata = $current->getMetadata() ?? [];
		$metadata[self::PREVIOUS_STATUS] = $current->getStatus();
		$file->setMetadata($metadata);
	}

	/** Return the previous status for identity documents, or null for ordinary files. */
	public function beginSigning(File $file, bool $queued): ?int {
		if (!$this->isIdentificationDocument($file)) {
			return null;
		}
		$previous = $this->atomic(function () use ($file, $queued): ?int {
			$current = $this->lockAndValidate($file, $queued);
			$previous = $current->getStatus();
			if ($previous !== FileStatus::SIGNING_IN_PROGRESS->value) {
				$metadata = $current->getMetadata() ?? [];
				$metadata[self::PREVIOUS_STATUS] = $previous;
				$current->setMetadata($metadata);
				$current->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
				$this->statuses->updateForQueuedJob($current);
			} else {
				$previous = $this->reservedPreviousStatus($current);
			}
			$file->setStatus($current->getStatus());
			$file->setMetadata($current->getMetadata() ?? []);
			return $previous;
		}, $this->db);
		$this->invalidateStatus($file);
		return $previous;
	}

	private function invalidateStatus(File $file): void {
		try {
			$this->statuses->onQueuedJobCommitted($file);
		} catch (\Exception $e) {
			$this->logger->warning('Unable to invalidate identification document approval status', ['exception' => $e]);
		}
	}

	private function lockAndValidate(File $file, bool $queued): File {
		$current = $this->files->lockForIdDocDecision($file->getId());
		$document = $this->documents->getByFileId($file->getId(), true);
		if ($document->getRejectedAt() !== null) {
			// TRANSLATORS Error when a rejected identification document is submitted for signing by any route.
			throw new LibresignException($this->l10n->t('Rejected identification documents cannot be signed.'));
		}
		$allowed = [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value];
		if ($queued) {
			$allowed[] = FileStatus::SIGNING_IN_PROGRESS->value;
		}
		if (!in_array($current->getStatus(), $allowed, true)) {
			// TRANSLATORS Rejection is only allowed before an identification document is fully approved.
			throw new LibresignException($this->l10n->t('This document is no longer awaiting approval.'));
		}
		return $current;
	}

	/** Release only a known failure, never a possibly completed signature. */
	public function releaseFailedSigning(File $file, ?int $previous, ?SignRequest $queuedRequest = null): void {
		if ($previous === null || $previous === FileStatus::SIGNING_IN_PROGRESS->value) {
			return;
		}
		$this->restoreReservation($file, $previous, $queuedRequest);
	}

	/** The worker failed before invoking signing; no engine side effect is possible. */
	public function releaseQueuedBeforeSigning(File $file, SignRequest $request): void {
		if (!$this->isIdentificationDocument($file)) {
			return;
		}
		$this->restoreReservation($file, null, $request);
	}

	public function clearCompletedReservation(File $file): void {
		$metadata = $file->getMetadata() ?? [];
		if ($file->getStatus() !== FileStatus::SIGNING_IN_PROGRESS->value && isset($metadata[self::PREVIOUS_STATUS])) {
			unset($metadata[self::PREVIOUS_STATUS]);
			$file->setMetadata($metadata);
		}
	}

	private function reservedPreviousStatus(File $file): ?int {
		$previous = $file->getMetadata()[self::PREVIOUS_STATUS] ?? null;
		return in_array($previous, [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value], true) ? $previous : null;
	}

	private function restoreReservation(File $file, ?int $expectedPrevious, ?SignRequest $queuedRequest): void {
		$updatedRequest = null;
		$restored = $this->atomic(function () use ($file, $expectedPrevious, $queuedRequest, &$updatedRequest): bool {
			$current = $this->files->lockForIdDocDecision($file->getId());
			$previous = $this->reservedPreviousStatus($current);
			if ($current->getStatus() !== FileStatus::SIGNING_IN_PROGRESS->value
				|| $previous === null
				|| ($expectedPrevious !== null && $previous !== $expectedPrevious)) {
				return false;
			}
			if ($queuedRequest instanceof SignRequest) {
				$updatedRequest = $this->markQueuedAttemptFailed($queuedRequest, $file->getId());
				if (!$updatedRequest instanceof SignRequest) {
					// A changed or completed receipt means this worker no longer owns the attempt.
					return false;
				}
			}
			$metadata = $current->getMetadata() ?? [];
			unset($metadata[self::PREVIOUS_STATUS]);
			$current->setMetadata($metadata);
			$current->setStatus($previous);
			$this->statuses->updateForQueuedJob($current);
			$file->setStatus($previous);
			$file->setMetadata($current->getMetadata() ?? []);
			return true;
		}, $this->db);
		if ($restored) {
			if ($updatedRequest instanceof SignRequest) {
				try {
					$this->requests->invalidateCachedEntity($updatedRequest);
				} catch (\Exception $e) {
					$this->logger->warning('Unable to invalidate failed signing receipt cache', ['exception' => $e]);
				}
			}
			$this->invalidateStatus($file);
		}
	}

	/** Persist the retry-safe receipt before releasing the file, in the same transaction. */
	private function markQueuedAttemptFailed(SignRequest $request, int $fileId): ?SignRequest {
		$key = SigningAttemptGuard::METADATA_KEY;
		$jobId = $request->getMetadata()[$key]['jobId'] ?? null;
		if (!is_string($jobId) || $jobId === '') {
			return null;
		}
		$current = $this->requests->getByIdUncached($request->getId());
		$metadata = $current->getMetadata() ?? [];
		if ($current->getFileId() !== $fileId
			|| $current->hasCompletedSigning()
			|| ($metadata[$key]['jobId'] ?? null) !== $jobId
			|| ($metadata[$key]['phase'] ?? null) !== 'running') {
			return null;
		}
		$metadata[$key]['phase'] = 'failed';
		$metadata[$key]['finishedAt'] = time();
		$current->setMetadata($metadata);
		$this->requests->updateWithoutCache($current);
		return $current;
	}
}
