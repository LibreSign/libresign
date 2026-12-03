<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Events\SendSignNotificationEvent;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class SequentialSigningService {
	use TTransactional;

	private int $currentOrder = 1;
	private ?FileEntity $file = null;

	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodService $identifyMethodService,
		private LoggerInterface $logger,
		private IDBConnection $db,
		private IEventDispatcher $eventDispatcher,
		private NotificationDeliveryService $notifications,
	) {
	}

	public function setFile(FileEntity $file): self {
		$this->file = $file;
		return $this;
	}

	public function isOrderedNumericFlow(): bool {
		return $this->getSignatureFlow() === SignatureFlow::ORDERED_NUMERIC;
	}

	/**
	 * Reset the internal order counter
	 */
	public function resetOrderCounter(): void {
		$this->currentOrder = 1;
	}

	/**
	 * Determine signing order based on flow configuration
	 * Manages internal counter automatically
	 *
	 * @param int|null $userProvidedOrder Order explicitly set by user
	 * @return int The order to use
	 */
	public function determineSigningOrder(?int $userProvidedOrder): int {
		if (!$this->isOrderedNumericFlow()) {
			return 1;
		}

		if ($userProvidedOrder !== null) {
			if ($userProvidedOrder >= $this->currentOrder) {
				$this->currentOrder = $userProvidedOrder + 1;
			}
			return $userProvidedOrder;
		}

		return $this->currentOrder++;
	}

	/**
	 * Release next order of signers after current order is completed
	 * Called when a signature is saved
	 *
	 * @param int $fileId
	 * @param int $completedOrder The order that was just completed
	 */
	public function releaseNextOrder(int $fileId, int $completedOrder): void {
		if (!$this->isOrderedNumericFlow()) {
			return;
		}
		$activated = [];
		$recoverableHandoff = $this->file->hasParent();
		try {
			$this->atomic(function () use ($fileId, $completedOrder, &$activated, $recoverableHandoff): void {
				$activated = $this->activateNextOrder($fileId, $completedOrder);
				if ($recoverableHandoff) {
					$this->registerActivatedSignerNotifications($this->file, $activated);
				}
			}, $this->db);
		} finally {
			$this->invalidateActivatedSigners($activated);
		}
		if ($recoverableHandoff) {
			$this->flushActivatedSignerNotifications();
		} else {
			// Standalone signatures already committed their signed timestamp.
			// Preserve their best-effort invitations after activation commits.
			foreach ($activated as $signer) {
				$this->notifySigner($signer);
			}
		}
	}

	/**
	 * Same as releaseNextOrder(), but it only persists the activation and returns
	 * the signers it activated instead of notifying them.
	 *
	 * A caller running inside a transaction may register notification intents
	 * before commit and flush them afterward, or notify signers after commit.
	 * Never submit a notification before activation is committed.
	 *
	 * @return list<SignRequestEntity> The signers moved to ABLE_TO_SIGN.
	 */
	public function activateNextOrder(int $fileId, int $completedOrder): array {
		if (!$this->isOrderedNumericFlow()) {
			return [];
		}

		$allSignRequests = $this->signRequestMapper->getByFileIdForUpdate($fileId);

		if (!$this->isOrderFullyCompleted($allSignRequests, $completedOrder)) {
			return [];
		}

		$nextOrder = $this->findNextOrder($allSignRequests, $completedOrder);
		if ($nextOrder === null) {
			return [];
		}

		return $this->activateSignersForOrder($allSignRequests, $nextOrder, transactional: true);
	}

	/**
	 * Register delivery intents in the same transaction as activation, using
	 * the updated request and file snapshots rather than cached DRAFT rows.
	 * NotificationDeliveryService submits or wakes workers only after commit.
	 *
	 * @param list<SignRequestEntity> $signers
	 */
	public function registerActivatedSignerNotifications(FileEntity $file, array $signers): void {
		foreach ($signers as $signer) {
			foreach ($this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signer->getId()) as $methodGroup) {
				foreach ($methodGroup as $identifyMethod) {
					$this->eventDispatcher->dispatchTyped(new SendSignNotificationEvent($signer, $file, $identifyMethod));
				}
			}
		}
	}

	/** @param list<SignRequestEntity> $signers */
	public function invalidateActivatedSigners(array $signers): void {
		foreach ($signers as $signer) {
			$this->signRequestMapper->invalidateCachedEntity($signer);
		}
	}

	public function flushActivatedSignerNotifications(): void {
		$this->notifications->flushCommitted();
	}

	/**
	 * @param list<SignRequestEntity> $signers
	 */
	public function notifyActivatedSigners(array $signers): void {
		$this->invalidateActivatedSigners($signers);
		foreach ($signers as $signer) {
			$this->notifySigner($signer);
		}
	}

	/**
	 * Isolate recoverable lookup and delivery failures so other signers can proceed.
	 * Channel exceptions vary; programming errors must still propagate.
	 */
	private function notifySigner(SignRequestEntity $signer): void {
		try {
			$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signer->getId());
		} catch (\Exception $e) {
			$this->logger->error('Error loading identification methods for an activated signer: ' . $e->getMessage(), [
				'exception' => $e,
				'signRequestId' => $signer->getId(),
			]);
			return;
		}

		foreach ($identifyMethods as $methodKey => $methodGroup) {
			foreach ($methodGroup as $identifyMethod) {
				try {
					$identifyMethod->willNotifyUser(true);
					$identifyMethod->notify();
				} catch (\Exception $e) {
					$this->logger->error('Error notifying an activated signer: ' . $e->getMessage(), [
						'exception' => $e,
						'signRequestId' => $signer->getId(),
						'identifyMethod' => $methodKey,
					]);
				}
			}
		}
	}

	/**
	 * Reorder and activate signers after a SignRequest deletion
	 * This ensures no gaps in the signing sequence
	 *
	 * @param int $fileId The file ID
	 * @param int $deletedOrder The order that was deleted
	 */
	public function reorderAfterDeletion(int $fileId, int $deletedOrder): void {
		if ($this->file === null || $this->file->getId() !== $fileId) {
			throw new \LogicException('File must be set before reordering signers');
		}
		$this->notifyActivatedSigners($this->activateAfterDeletion($this->file, $deletedOrder));
	}

	/**
	 * Persist the next activation without external notifications while a
	 * transaction is open. The caller sends notifications after commit.
	 *
	 * @return list<SignRequestEntity>
	 */
	public function activateAfterDeletion(FileEntity $file, int $deletedOrder): array {
		if ($deletedOrder < 1 || $file->getSignatureFlowEnum() !== SignatureFlow::ORDERED_NUMERIC) {
			return [];
		}

		$allSignRequests = $this->signRequestMapper->getByFileId($file->getId());
		$hasSignersAtDeletedOrder = array_filter(
			$allSignRequests,
			static fn (SignRequestEntity $sr): bool => $sr->getSigningOrder() === $deletedOrder,
		);
		if ($hasSignersAtDeletedOrder !== []) {
			return [];
		}

		$previousOrder = $deletedOrder - 1;
		if ($previousOrder > 0 && !$this->isOrderFullyCompleted($allSignRequests, $previousOrder)) {
			return [];
		}

		$nextOrder = $this->findNextOrder($allSignRequests, $deletedOrder);
		return $nextOrder !== null ? $this->activateSignersForOrder($allSignRequests, $nextOrder) : [];
	}

	/**
	 * A rejected signer will never sign, so like in hasPendingLowerOrderSigners()
	 * it must not hold the next order back when the workflow continues after a
	 * rejection.
	 */
	private function isOrderFullyCompleted(array $signRequests, int $order): bool {
		$pendingSigners = array_filter(
			$signRequests,
			fn ($sr) => $this->isSigningParticipant($sr)
				&& $sr->getSigningOrder() === $order
				&& $sr->getStatusEnum() !== SignRequestStatus::SIGNED
				&& $sr->getStatusEnum() !== SignRequestStatus::REJECTED
		);

		return empty($pendingSigners);
	}

	private function findNextOrder(array $signRequests, int $completedOrder): ?int {
		$allOrders = array_unique(array_map(
			fn ($sr) => $this->isSigningParticipant($sr) ? $sr->getSigningOrder() : null,
			$signRequests,
		));
		$allOrders = array_values(array_filter($allOrders, static fn (?int $order) => $order !== null && $order > 0));
		sort($allOrders);

		foreach ($allOrders as $order) {
			if ($order > $completedOrder) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * @param list<SignRequestEntity> $signRequests
	 * @return list<SignRequestEntity> The signers moved to ABLE_TO_SIGN.
	 */
	private function activateSignersForOrder(array $signRequests, int $order, bool $transactional = false): array {
		$activated = [];
		$signersToActivate = array_filter(
			$signRequests,
			fn ($sr) => $this->isSigningParticipant($sr)
				&& $sr->getSigningOrder() === $order
		);

		foreach ($signersToActivate as $signer) {
			if ($signer->getStatusEnum() === SignRequestStatus::DRAFT) {
				$signer->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
				if ($transactional) {
					$this->signRequestMapper->updateWithoutCache($signer);
				} else {
					$this->signRequestMapper->update($signer);
				}
				$activated[] = $signer;
			}
		}

		return $activated;
	}

	private function getSignatureFlow(): SignatureFlow {
		if ($this->file === null) {
			throw new \LogicException('File must be set before calling getSignatureFlow(). Call setFile() first.');
		}
		return $this->file->getSignatureFlowEnum();
	}

	/**
	 * Check if there are signers with lower signing order that haven't signed yet
	 */
	public function hasPendingLowerOrderSigners(int $fileId, int $currentOrder): bool {
		$signRequests = $this->signRequestMapper->getByFileId($fileId);

		foreach ($signRequests as $signRequest) {
			if (!$this->isSigningParticipant($signRequest)) {
				continue;
			}

			$order = $signRequest->getSigningOrder();
			$status = $signRequest->getStatusEnum();

			// If a signer with lower order hasn't signed yet, return true.
			// A rejected signer will never sign, so it must not block the remaining
			// signers when the workflow is configured to continue after a rejection.
			if ($order < $currentOrder
				&& $status !== SignRequestStatus::SIGNED
				&& $status !== SignRequestStatus::REJECTED
			) {
				return true;
			}
		}

		return false;
	}

	private function isSigningParticipant(\OCA\Libresign\Db\SignRequest $signRequest): bool {
		return $signRequest->getParticipantRoleEnum()->canSign();
	}

	/**
	 * Check if changing from currentStatus to desiredStatus is an upgrade (or same level)
	 * Status hierarchy: DRAFT (0) < ABLE_TO_SIGN (1) < SIGNED (2)
	 */
	public function isStatusUpgrade(
		SignRequestStatus $currentStatus,
		SignRequestStatus $desiredStatus,
	): bool {
		return $desiredStatus->value >= $currentStatus->value;
	}

	/**
	 * Validate if a signer can transition to ABLE_TO_SIGN status based on signing order
	 * In ordered numeric flow, prevents skipping ahead if lower-order signers haven't signed
	 *
	 * @param SignRequestStatus $desiredStatus The status being requested
	 * @param int $signingOrder The signer's order
	 * @param int $fileId The file ID
	 * @return SignRequestStatus The validated status (may return DRAFT if validation fails)
	 */
	public function validateStatusByOrder(
		SignRequestStatus $desiredStatus,
		int $signingOrder,
		int $fileId,
	): SignRequestStatus {
		// Only validate for ordered numeric flow
		if (!$this->isOrderedNumericFlow()) {
			return $desiredStatus;
		}

		// Only validate when trying to set ABLE_TO_SIGN and not the first signer
		if ($desiredStatus !== SignRequestStatus::ABLE_TO_SIGN || $signingOrder <= 1) {
			return $desiredStatus;
		}

		// Check if any lower order signers haven't signed yet
		if ($this->hasPendingLowerOrderSigners($fileId, $signingOrder)) {
			return SignRequestStatus::DRAFT;
		}

		return $desiredStatus;
	}
}
