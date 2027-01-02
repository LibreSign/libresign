<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Notification;

use OCA\Libresign\Exception\NotificationPreparationException;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\SignedCopy\SignedCopyLinkService;
use OCA\Libresign\Service\SignedCopyMailService;

final class MailChannel implements NotificationChannel {
	public function __construct(
		private MailService $mail,
		private SignedCopyLinkService $signedCopyLinks,
	) {
	}

	#[\Override]
	public function supports(string $channel): bool {
		return $channel === 'mail';
	}

	#[\Override]
	public function deliver(NotificationMessage $message): void {
		if ($message->payload instanceof IdDocRejectionPayload && $message->eventType === 'id_doc_rejected') {
			$this->mail->notifyIdentificationDocumentRejected(
				$message->signRequest,
				$message->recipient,
				$message->file,
				$message->payload->reason,
				$message->payload->accountSigner,
				$message->payload->recipientUserId,
			);
			return;
		}
		if (!$message->payload instanceof MailPayload) {
			throw new \InvalidArgumentException('Invalid mail notification payload');
		}
		$signRequest = $message->signRequest;
		$email = $message->recipient;
		switch ($message->eventType) {
			case 'sign_request':
				if ($message->payload->firstNotification) {
					$this->mail->notifyUnsignedUser($signRequest, $email, $signRequest->getDescription());
				} else {
					$this->mail->notifySignDataUpdated($signRequest, $email, $signRequest->getDescription());
				}
				break;
			case 'file_signed':
				$this->mail->notifySignedUser($signRequest, $email, $message->file, $message->payload->displayName ?? '');
				break;
			case 'sign_request_canceled':
				$this->mail->notifyCanceledRequest($signRequest, $email, $message->file);
				break;
			case SignedCopyMailService::EVENT_TYPE:
				try {
					$links = $this->signedCopyLinks->build(
						$message->file,
						$message->payload->signRequestIds,
						$message->payload->linkValidityDays,
					);
				} catch (SignedCopyAccessDeniedException $e) {
					throw $e;
				} catch (\Throwable $e) {
					throw new NotificationPreparationException('signed_copy_link_preparation_failed', $e);
				}
				$this->mail->notifySignedCopy(
					$message->file,
					$email,
					$message->payload->displayName ?? '',
					$links,
					$message->payload->linkValidityDays,
				);
				break;
			default:
				throw new \InvalidArgumentException('Unsupported mail notification event');
		}
	}
}
