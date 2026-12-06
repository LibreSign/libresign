<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Notification;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\IdDocEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Notification\INotification;

/** Render the in-app notices of submitted and approved identification documents. */
class IdDocEventNotificationParser {
	public function __construct(
		private IURLGenerator $url,
	) {
	}

	public function parse(INotification $notification, IL10N $l): INotification {
		[$subject, $message, $link] = $notification->getSubject() === IdDocEvent::Submitted->notificationSubject()
			? $this->submitted($l)
			: $this->approved($l);
		$name = (string)($notification->getSubjectParameters()['documentName'] ?? '');
		$notification->setParsedSubject($subject);
		$notification->setParsedMessage(strtr($message, ['{document}' => $name]));
		$notification->setLink($link);
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}

	/** @return array{string, string, string} subject, message template and link */
	private function submitted(IL10N $l): array {
		return [
			// TRANSLATORS Nextcloud notification subject shown to an approver of identification documents.
			$l->t('An identification document is waiting for approval'),
			// TRANSLATORS {document} is the filename of the identification document waiting for approval.
			$l->t('"{document}" was submitted for approval.'),
			$this->url->linkToRouteAbsolute('libresign.page.indexFPath', ['path' => 'docs/id-docs/validation']),
		];
	}

	/** @return array{string, string, string} subject, message template and link */
	private function approved(IL10N $l): array {
		return [
			// TRANSLATORS Nextcloud notification subject shown to the signer.
			$l->t('Your identification document was approved'),
			// TRANSLATORS {document} is the filename of the approved identification document.
			$l->t('"{document}" was approved. You can continue signing.'),
			$this->url->linkToRouteAbsolute('libresign.page.indexF'),
		];
	}
}
