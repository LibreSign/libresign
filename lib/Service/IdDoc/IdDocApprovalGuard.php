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
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileStatusService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/** Serialize the approval reservation with rejection, not the expensive signing engine. */
class IdDocApprovalGuard {
	use TTransactional;

	public function __construct(
		private IdDocsMapper $documents,
		private FileMapper $files,
		private FileStatusService $statuses,
		private IDBConnection $db,
		private IL10N $l10n,
		private LoggerInterface $logger,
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

	/** Called inside the queue transaction before persisting its job and status. */
	public function assertCanQueue(File $file): void {
		$current = $this->lockAndValidate($file, false);
		$file->setMetadata($current->getMetadata() ?? []);
	}

	/** Return the previous status for identity documents, or null for ordinary files. */
	public function beginSigning(File $file, bool $queued): ?int {
		if (!$this->isIdentificationDocument($file)) {
			return null;
		}
		$previous = $this->atomic(function () use ($file, $queued): int {
			$current = $this->lockAndValidate($file, $queued);
			$previous = $current->getStatus();
			if ($previous !== FileStatus::SIGNING_IN_PROGRESS->value) {
				$current->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
				$this->statuses->updateForQueuedJob($current);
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
		$document = $this->documents->getByFileId($file->getId());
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

	/** Release a synchronous reservation only on a known pre-completion failure. */
	public function releaseFailedSigning(File $file, ?int $previous): void {
		if ($previous === null || $previous === FileStatus::SIGNING_IN_PROGRESS->value) {
			return;
		}
		$this->atomic(function () use ($file, $previous): void {
			$current = $this->files->lockForIdDocDecision($file->getId());
			if ($current->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value) {
				$current->setStatus($previous);
				$this->statuses->updateForQueuedJob($current);
				$file->setStatus($previous);
			}
		}, $this->db);
		$this->invalidateStatus($file);
	}
}
