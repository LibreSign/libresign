<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use DateTime;
use DateTimeInterface;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCA\Libresign\Service\SignRequest\StatusCacheService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

class FileStatusService {
	use TTransactional;

	public const POLICY_SNAPSHOT_FROZEN_AT = 'policy_snapshot_frozen_at';
	public const READY_EVENT_ID_METADATA_KEY = 'ready_event_id';

	public function __construct(
		private FileMapper $fileMapper,
		private StatusCacheService $statusCacheService,
		private SignRequestMapper $signRequestMapper,
		private IDBConnection $db,
	) {
	}

	public function updateFileStatusIfUpgrade(FileEntity $file, int $newStatus): FileEntity {
		if ($newStatus > $file->getStatus()) {
			$this->markPolicySnapshotFrozen($file, $newStatus);
			if (!$file->hasParent() && $file->getStatus() === FileStatus::DRAFT->value && $newStatus === FileStatus::ABLE_TO_SIGN->value) {
				$this->markReadyTransition($file);
			}
			$file->setStatus($newStatus);
			$this->touchStatusChangedAt($file);
			$this->fileMapper->update($file);
			$this->statusCacheService->setStatus($file->getUuid(), $newStatus);
			if ($file->hasParent()) {
				$this->propagateStatusToParent($file->getParentFileId());
			}
		}

		return $file;
	}

	public function invalidateCachedStatus(FileEntity $file): void {
		$this->statusCacheService->invalidateStatus($file->getUuid());
	}

	public function canNotifySigners(?int $fileStatus): bool {
		return $fileStatus === FileStatus::ABLE_TO_SIGN->value;
	}

	public function propagateStatusToParent(int $parentId): void {
		// Use the same lock order as signing finalization. The aggregate is
		// read only after both locks, so a stale calculation cannot win.
		$parent = $this->atomic(fn (): ?FileEntity => $this->propagateStatusToLockedParent($parentId), $this->db);
		if ($parent !== null) {
			$this->fileMapper->invalidateCachedEntity($parent);
			$this->statusCacheService->invalidateStatus($parent->getUuid());
		}
	}

	private function propagateStatusToLockedParent(int $parentId): ?FileEntity {
		$this->signRequestMapper->getByFileIdForUpdate($parentId);
		try {
			$parent = $this->fileMapper->getByIdForUpdate($parentId);
		} catch (DoesNotExistException) {
			return null;
		}

		if (!$parent->isEnvelope() || in_array($parent->getStatusEnum(), [FileStatus::CANCELED, FileStatus::DELETED], true)) {
			return null;
		}

		$children = $this->fileMapper->getChildrenFiles($parentId);

		if (empty($children)) {
			return null;
		}

		// A canceled document is over without a signature: the envelope follows the
		// documents that are left, and is canceled only when none is left.
		$children = array_filter(
			$children,
			static fn (FileEntity $child): bool => $child->getStatus() !== FileStatus::CANCELED->value,
		);

		$minStatus = FileStatus::SIGNED->value;
		$maxStatus = FileStatus::DRAFT->value;

		foreach ($children as $child) {
			$status = $child->getStatus();
			if ($status < $minStatus) {
				$minStatus = $status;
			}
			if ($status > $maxStatus) {
				$maxStatus = $status;
			}
		}

		$newStatus = FileStatus::DRAFT->value;

		if ($children === []) {
			$newStatus = FileStatus::CANCELED->value;
		} elseif ($minStatus === FileStatus::SIGNED->value && $maxStatus === FileStatus::SIGNED->value) {
			$newStatus = $this->canCompleteEnvelope($parentId, $children)
				? FileStatus::SIGNED->value
				: FileStatus::PARTIAL_SIGNED->value;
		} elseif ($maxStatus >= FileStatus::PARTIAL_SIGNED->value) {
			$newStatus = FileStatus::PARTIAL_SIGNED->value;
		} elseif ($maxStatus >= FileStatus::ABLE_TO_SIGN->value) {
			$newStatus = FileStatus::ABLE_TO_SIGN->value;
		}

		if ($parent->getStatus() !== $newStatus) {
			$this->markPolicySnapshotFrozen($parent, $newStatus);
			if ($parent->getStatus() === FileStatus::DRAFT->value && $newStatus === FileStatus::ABLE_TO_SIGN->value) {
				$this->markReadyTransition($parent);
			}
			$parent->setStatus($newStatus);
			$this->touchStatusChangedAt($parent);
			$this->fileMapper->updateWithoutCache($parent);
			return $parent;
		}
		return null;
	}

	/** @param FileEntity[] $children */
	private function canCompleteEnvelope(int $parentId, array $children): bool {
		$childrenById = [];
		foreach ($children as $child) {
			$childrenById[$child->getId()] = $child;
		}
		$requests = $this->signRequestMapper->getByMultipleFileId([$parentId]);
		foreach ($requests as $request) {
			if (!$request->isObserver() && $request->hasPendingSignaturePublication($childrenById[$request->getFileId()] ?? null)) {
				return false;
			}
		}
		return !EnvelopeStatusDeterminer::hasUnfinishedRootRequests(array_values(array_filter(
			$requests,
			static fn (SignRequest $request): bool => $request->getFileId() === $parentId,
		)));
	}

	/** Persist enqueue status inside the caller's database transaction. */
	public function updateForQueuedJob(FileEntity $file): FileEntity {
		$this->touchStatusChangedAt($file);
		$this->fileMapper->updateWithoutCache($file);
		return $file;
	}

	/** Restore the local entity after rollback; do not write to the database again. */
	public function discardQueuedJobStatus(FileEntity $file, int $previousStatus, ?array $previousMetadata): void {
		$file->setStatus($previousStatus);
		$file->setMetadata($previousMetadata ?? []);
		$this->fileMapper->invalidateEntityCache($file);
	}

	/**
	 * Invalidate enqueue-era hints after commit, rather than publishing an
	 * in-progress snapshot that might already have been superseded by a worker.
	 */
	public function onQueuedJobCommitted(FileEntity $file): void {
		$this->fileMapper->invalidateEntityCache($file);
		$this->statusCacheService->invalidateStatus($file->getUuid());
		if ($file->hasParent()) {
			$this->propagateStatusToParent($file->getParentFileId());
		}
	}

	public function update(FileEntity $file, bool $propagateToParent = true): FileEntity {
		$this->touchStatusChangedAt($file);
		$this->fileMapper->update($file);
		$this->statusCacheService->setStatus($file->getUuid(), $file->getStatus());

		if ($propagateToParent && $file->hasParent()) {
			$this->propagateStatusToParent($file->getParentFileId());
		}

		return $file;
	}

	public function propagateStatusToChildren(int $envelopeId, int $newStatus): void {
		try {
			$envelope = $this->fileMapper->getById($envelopeId);
		} catch (DoesNotExistException) {
			return;
		}

		if (!$envelope->isEnvelope()) {
			return;
		}

		$children = $this->fileMapper->getChildrenFiles($envelopeId);

		foreach ($children as $child) {
			if ($child->getStatus() !== $newStatus) {
				$this->markPolicySnapshotFrozen($child, $newStatus);
				$child->setStatus($newStatus);
				$this->touchStatusChangedAt($child);
				$this->fileMapper->update($child);
				$this->statusCacheService->setStatus($child->getUuid(), $newStatus);
			}
		}
	}

	/**
	 * The policy snapshot of a request freezes the first time it enters the
	 * signing flow and stays frozen if it returns to DRAFT. Call it before the
	 * status changes, so a request sent before the freeze was recorded keeps it
	 * when it goes back to DRAFT.
	 */
	public function markPolicySnapshotFrozen(FileEntity $file, int $newStatus): void {
		if (max($file->getStatus(), $newStatus) < FileStatus::ABLE_TO_SIGN->value) {
			return;
		}

		$metadata = $file->getMetadata() ?? [];
		if (isset($metadata[self::POLICY_SNAPSHOT_FROZEN_AT])) {
			return;
		}

		$metadata[self::POLICY_SNAPSHOT_FROZEN_AT] = (new DateTime())->format(DateTimeInterface::ATOM);
		$file->setMetadata($metadata);
	}

	/**
	 * A document freezes with its envelope, so pass the envelope of a document
	 * that has one.
	 */
	public static function isPolicySnapshotFrozen(FileEntity $file, ?FileEntity $envelope = null): bool {
		return self::hasFrozenPolicySnapshot($file)
			|| ($envelope !== null && self::hasFrozenPolicySnapshot($envelope));
	}

	/**
	 * A request sent before the freeze was recorded has no marker, so it is
	 * frozen while its status says it was sent.
	 */
	private static function hasFrozenPolicySnapshot(FileEntity $file): bool {
		return isset(($file->getMetadata() ?? [])[self::POLICY_SNAPSHOT_FROZEN_AT])
			|| $file->getStatus() >= FileStatus::ABLE_TO_SIGN->value;
	}

	public function markReadyTransition(FileEntity $file): void {
		$metadata = $file->getMetadata() ?? [];
		$metadata[self::READY_EVENT_ID_METADATA_KEY] = bin2hex(random_bytes(16));
		$file->setMetadata($metadata);
	}

	private function touchStatusChangedAt(FileEntity $file): void {
		$metadata = $file->getMetadata() ?? [];
		$metadata['status_changed_at'] = (new DateTime())->format(DateTimeInterface::ATOM);
		$file->setMetadata($metadata);
	}
}
