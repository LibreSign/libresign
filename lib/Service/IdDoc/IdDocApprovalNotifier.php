<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\SignRequestStatus;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/** Tell the signer that their identification document is fully approved. */
class IdDocApprovalNotifier {
	use TTransactional;

	public function __construct(
		private IdDocsMapper $documents,
		private SignRequestMapper $signRequests,
		private IdDocRejectionRecipientResolver $recipients,
		private IdDocEventDispatcher $dispatcher,
		private IDBConnection $db,
		private FileMapper $files,
	) {
	}

	/** Call only after the approval signature has been persisted. */
	public function notify(File $file): void {
		if ($file->getStatus() !== FileStatus::SIGNED->value) {
			return;
		}
		$document = $this->findDocument($file);
		$signRequestId = $document?->getSignRequestId();
		if (!$document instanceof IdDocs || $signRequestId === null || $document->getRejectedAt() !== null) {
			return;
		}
		if ($this->hasRejectingApprover($file)) {
			return;
		}
		$signRequest = $this->findActiveSignRequest($file, $signRequestId);
		if (!$signRequest instanceof SignRequest) {
			return;
		}
		$this->atomic(fn () => $this->queue($document, $file, $signRequestId, $signRequest), $this->db);
		$this->dispatcher->flushCommitted();
	}

	/**
	 * Register every intent first: a transport failure during delivery must not
	 * stop the other channel or recipient.
	 */
	private function queue(IdDocs $document, File $file, int $signRequestId, SignRequest $signRequest): void {
		foreach ($this->recipients->resolve($document->getUserId(), $signRequestId) as $recipient) {
			$this->dispatcher->dispatch(
				IdDocEvent::Approved, $document, $file, $signRequest, $recipient['uid'], $recipient['email'],
			);
		}
	}

	private function findActiveSignRequest(File $idDocFile, int $signRequestId): ?SignRequest {
		try {
			$signRequest = $this->signRequests->getById($signRequestId);
			$targetFileId = $signRequest->getFileId();
			if (
				$targetFileId !== null
				&& $targetFileId !== $idDocFile->getId()
				&& $this->files->getById($targetFileId)->getStatus() === FileStatus::CANCELED->value
			) {
				return null;
			}
			return $signRequest;
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * With a rejection policy that lets the workflow continue, the file can
	 * reach SIGNED although one approver rejected: that is not an approval.
	 */
	private function hasRejectingApprover(File $file): bool {
		foreach ($this->signRequests->getByFileId($file->getId()) as $signRequest) {
			if ($signRequest->getStatusEnum() === SignRequestStatus::REJECTED) {
				return true;
			}
		}
		return false;
	}

	private function findDocument(File $file): ?IdDocs {
		try {
			return $this->documents->getByFileId($file->getId());
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
