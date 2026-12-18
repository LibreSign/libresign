<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Notification;

/** Mail data of a submitted or approved identification document. */
final readonly class IdDocEventPayload implements NotificationPayload {
	public function __construct(
		public bool $accountRecipient,
		public ?string $recipientUserId = null,
	) {
	}
}
