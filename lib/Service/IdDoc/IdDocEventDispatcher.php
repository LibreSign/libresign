<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Service\Notification\IdDocEventPayload;
use OCA\Libresign\Service\Notification\InAppChannel;
use OCA\Libresign\Service\Notification\InAppPayload;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCA\Libresign\Service\Notification\NotificationPayload;
use OCA\Libresign\Service\NotificationDeliveryService;
use OCA\Libresign\Service\NotificationPreferenceResolver;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;

/** Register the email and in-app intents of one identification document event for one recipient. */
class IdDocEventDispatcher {
	public function __construct(
		private NotificationDeliveryService $notifications,
		private MailChannel $mail,
		private InAppChannel $inApp,
		private IManager $notificationManager,
		private ITimeFactory $clock,
		private NotificationPreferenceResolver $preferences,
	) {
	}

	public function dispatch(
		IdDocEvent $event,
		IdDocs $document,
		File $file,
		SignRequest $signRequest,
		?string $uid,
		?string $email,
	): void {
		$message = fn (string $channel, string $recipient, NotificationPayload $payload): NotificationMessage => new NotificationMessage(
			$event->sourceEventId($document->getId()), $event->value, $channel, $file, $signRequest, $recipient, $payload,
		);
		if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) && !$this->isEmailDisabled($event, $uid)) {
			$payload = new IdDocEventPayload($uid !== null, $uid);
			$this->notifications->dispatch($message('mail', $email, $payload), $this->mail);
		}
		if ($uid !== null && $uid !== '' && !$this->preferences->isInAppNotificationDisabled($uid, $event->activityType())) {
			$payload = $this->inAppPayload($event, $document, $file, $uid);
			$this->notifications->dispatch($message('nextcloud', $uid, $payload), $this->inApp);
		}
	}

	/** Deliver only after the caller's transaction has committed. */
	public function flushCommitted(): void {
		$this->notifications->flushCommitted();
	}

	/** A guest has no account preferences: only the administrator's setting applies. */
	private function isEmailDisabled(IdDocEvent $event, ?string $uid): bool {
		return $uid === null || $uid === ''
			? $this->preferences->isEmailNotificationGloballyDisabled($event->activityType())
			: $this->preferences->isEmailNotificationDisabled($uid, $event->activityType());
	}

	private function inAppPayload(IdDocEvent $event, IdDocs $document, File $file, string $uid): InAppPayload {
		return new InAppPayload($this->notificationManager->createNotification()
			->setApp(Application::APP_ID)
			->setUser($uid)
			->setObject('identificationDocument', (string)$document->getId())
			->setDateTime($this->clock->getDateTime())
			->setSubject($event->notificationSubject(), ['documentName' => $file->getName()]));
	}
}
