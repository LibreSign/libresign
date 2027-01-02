<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;

/** Tell the approvers, inside the upload transaction, that a document awaits review. */
class IdDocSubmissionNotifier {
	public function __construct(
		private IdDocApproverRecipientResolver $recipients,
		private IdDocEventDispatcher $dispatcher,
		private IdDocsPolicyService $policy,
		private IdDocSubmissionThrottle $throttle,
	) {
	}

	public function queue(IdDocs $document, File $file, SignRequest $signRequest, ?string $uploaderUserId): void {
		if (
			!$this->policy->isIdentificationDocumentsEnabled(signRequest: $signRequest)
			|| $this->throttle->shouldSuppress($signRequest, $uploaderUserId)
		) {
			return;
		}
		foreach ($this->recipients->resolve($uploaderUserId) as $recipient) {
			$this->dispatcher->dispatch(
				IdDocEvent::Submitted, $document, $file, $signRequest, $recipient['uid'], $recipient['email'],
			);
		}
	}

	public function flushCommitted(): void {
		$this->dispatcher->flushCommitted();
	}
}
