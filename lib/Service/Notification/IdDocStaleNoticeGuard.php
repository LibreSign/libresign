<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Notification;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\SignRequestStatus;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Single rule for queued identification document notices, shared by the
 * background and synchronous paths. A notice names the document and may link to
 * the request, so it is dropped once either was removed or rejected. A submission
 * notice also expires when the document is approved, and an approval notice
 * expires when the target signing workflow is canceled. A signed request alone
 * does not make a notice stale: approval precedes the signer's turn.
 */
class IdDocStaleNoticeGuard {
	public function __construct(
		private SignRequestMapper $signRequests,
		private IdDocsMapper $documents,
		private FileMapper $files,
		private NotificationDeliveryMapper $deliveries,
	) {
	}

	/** @return bool Whether the delivery was stale and must not be submitted. */
	public function cancelIfStale(NotificationDelivery $delivery): bool {
		$events = [IdDocEvent::Submitted->value, IdDocEvent::Approved->value];
		if (!in_array($delivery->getEventType(), $events, true) || $this->isLive($delivery)) {
			return false;
		}
		$this->deliveries->cancelPending($delivery->getId());
		return true;
	}

	private function isLive(NotificationDelivery $delivery): bool {
		try {
			$request = $this->signRequests->getByIdUncached($delivery->getSignRequestId());
			$document = $this->documents->getByFileId($delivery->getFileId());
			$reviewed = $this->isReviewAlreadyDone($delivery);
			$workflowCanceled = $this->isTargetWorkflowCanceled($delivery, $request);
		} catch (DoesNotExistException) {
			return false;
		}
		return !$reviewed
			&& !$workflowCanceled
			&& $request->getStatusEnum() !== SignRequestStatus::REJECTED
			&& $document->getRejectedAt() === null;
	}

	/** Approvers have nothing left to review once the submitted file is signed. */
	private function isReviewAlreadyDone(NotificationDelivery $delivery): bool {
		return $delivery->getEventType() === IdDocEvent::Submitted->value
			// Bypasses the entity cache: another request may have approved it.
			&& $this->files->getByIdForUpdate($delivery->getFileId())->getStatus() === FileStatus::SIGNED->value;
	}

	/** Signers cannot act on an approval once the target signing workflow is canceled. */
	private function isTargetWorkflowCanceled(NotificationDelivery $delivery, SignRequest $request): bool {
		$targetFileId = $request->getFileId();
		return $delivery->getEventType() === IdDocEvent::Approved->value
			&& $targetFileId !== null
			// Bypasses the entity cache: another request may have canceled it.
			&& $this->files->getByIdForUpdate($targetFileId)->getStatus() === FileStatus::CANCELED->value;
	}
}
