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
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use Psr\Log\LoggerInterface;

class SequentialSigningService {
	private int $currentOrder = 1;
	private ?FileEntity $file = null;

	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodService $identifyMethodService,
		private LoggerInterface $logger,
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
	 * @param int $completedOrder The order that was just completed
	 */
	public function releaseNextOrder(int $fileId, int $completedOrder): void {
		$this->notifyActivatedSigners($this->activateNextOrder($fileId, $completedOrder));
	}

	/**
	 * Same as releaseNextOrder(), but it only persists the activation and returns
	 * the signers it activated instead of notifying them.
	 *
	 * A caller running inside a transaction must collect the returned signers and
	 * call notifyActivatedSigners() only after the commit: a notification sent
	 * before the commit is already delivered when a rollback reverts the
	 * activation it announced.
	 *
	 * @return list<SignRequestEntity> The signers moved to ABLE_TO_SIGN.
	 */
	public function activateNextOrder(int $fileId, int $completedOrder): array {
		if (!$this->isOrderedNumericFlow()) {
			return [];
		}

		$allSignRequests = $this->signRequestMapper->getByFileId($fileId);

		if (!$this->isOrderFullyCompleted($allSignRequests, $completedOrder)) {
			return [];
		}

		// Somebody may have finished signing after an earlier order was added. That
		// order goes first, so the search does not start at the completed one.
		$nextOrder = $this->findLowestPendingOrder($allSignRequests);
		if ($nextOrder === null) {
			return [];
		}

		return $this->activateSignersForOrder($allSignRequests, $nextOrder);
	}

	/**
	 * Make the signers of the lowest order that still has someone to sign able
	 * to sign, once every lower order is complete.
	 *
	 * Statuses are decided one signer at a time while they are saved, and an
	 * order is otherwise only released when the order before it is completed.
	 * A request whose orders do not start at 1, or a signer added to an order
	 * the workflow has already reached, would then wait for a signature that
	 * never comes. Call this after the signers of a request are saved.
	 *
	 * Like activateNextOrder(), it only persists the activation.
	 *
	 * @return list<SignRequestEntity> The signers moved to ABLE_TO_SIGN.
	 */
	public function activateCurrentOrder(int $fileId): array {
		if (!$this->isOrderedNumericFlow()) {
			return [];
		}

		$allSignRequests = $this->signRequestMapper->getByFileId($fileId);
		$currentOrder = $this->findLowestPendingOrder($allSignRequests);
		if ($currentOrder === null) {
			return [];
		}

		// An earlier order may have been added after a later signer was released.
		foreach ($allSignRequests as $request) {
			if ($this->isSigningParticipant($request)
				&& $request->getSigningOrder() > $currentOrder
				&& $request->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN
				&& $request->getSigned() === null) {
				$request->setStatusEnum(SignRequestStatus::DRAFT);
				$this->signRequestMapper->update($request);
			}
		}
		return $this->activateSignersForOrder($allSignRequests, $currentOrder);
	}

	/**
	 * @param list<SignRequestEntity> $signers
	 */
	public function notifyActivatedSigners(array $signers): void {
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

		// A signer sent back to wait can be activated again in the same state.
		// Each activation is a new event, or the second notification would be
		// discarded as a repetition of the first.
		$deliveryEventId = 'signer-activated:' . bin2hex(random_bytes(16));
		foreach ($identifyMethods as $methodGroup) {
			foreach ($methodGroup as $identifyMethod) {
				try {
					$identifyMethod->willNotifyUser(true);
					$identifyMethod->notify($deliveryEventId);
				} catch (\Exception $e) {
					$this->logger->error('Error notifying an activated signer: ' . $e->getMessage(), [
						'exception' => $e,
						'signRequestId' => $signer->getId(),
						'identifyMethod' => $identifyMethod->getName(),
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
		if (!$this->file instanceof FileEntity || $this->file->getId() !== $fileId) {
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
		if ($file->getStatusEnum() === FileStatus::DRAFT || $file->getSignatureFlowEnum() !== SignatureFlow::ORDERED_NUMERIC) {
			return [];
		}

		$allSignRequests = $this->signRequestMapper->getByFileId($file->getId());
		$currentOrder = $this->findLowestPendingOrder($allSignRequests);
		// Somebody still has to sign at the removed order or before it, so the
		// removal does not change whose turn it is.
		if ($currentOrder === null || $currentOrder <= $deletedOrder) {
			return [];
		}

		return $this->activateSignersForOrder($allSignRequests, $currentOrder);
	}

	/**
	 * A rejected signer will never sign, so like in hasPendingLowerOrderSigners()
	 * it must not hold the next order back when the workflow continues after a
	 * rejection.
	 */
	private function isPending(SignRequestEntity $signRequest): bool {
		return $this->isSigningParticipant($signRequest)
			&& $signRequest->getStatusEnum() !== SignRequestStatus::SIGNED
			&& $signRequest->getStatusEnum() !== SignRequestStatus::REJECTED;
	}

	private function isOrderFullyCompleted(array $signRequests, int $order): bool {
		foreach ($signRequests as $signRequest) {
			if ($signRequest->getSigningOrder() === $order && $this->isPending($signRequest)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An order whose signers are all done is skipped: a signer added to an
	 * earlier order can complete it after the orders that follow.
	 *
	 * @param list<SignRequestEntity> $signRequests
	 */
	private function findLowestPendingOrder(array $signRequests): ?int {
		$orders = [];
		foreach ($signRequests as $signRequest) {
			if ($this->isPending($signRequest)) {
				$orders[] = $signRequest->getSigningOrder();
			}
		}

		return $orders === [] ? null : min($orders);
	}

	/**
	 * @param list<SignRequestEntity> $signRequests
	 * @return list<SignRequestEntity> The signers moved to ABLE_TO_SIGN.
	 */
	private function activateSignersForOrder(array $signRequests, int $order): array {
		$activated = [];
		$signersToActivate = array_filter(
			$signRequests,
			fn (SignRequestEntity $sr): bool => $this->isSigningParticipant($sr)
				&& $sr->getSigningOrder() === $order
		);

		foreach ($signersToActivate as $signer) {
			if ($signer->getStatusEnum() === SignRequestStatus::DRAFT) {
				$signer->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
				$this->signRequestMapper->update($signer);
				$activated[] = $signer;
			}
		}

		return $activated;
	}

	private function getSignatureFlow(): SignatureFlow {
		if (!$this->file instanceof FileEntity) {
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
