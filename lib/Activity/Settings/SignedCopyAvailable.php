<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Activity\Settings;

use OCA\Libresign\Service\SignedCopyMailService;
use OCP\IL10N;

/** Lets account holders choose whether they get the signed document link by email. */
class SignedCopyAvailable extends LibresignActivitySettings {
	public function __construct(
		protected IL10N $l,
	) {
	}

	#[\Override]
	public function getIdentifier(): string {
		return SignedCopyMailService::ACTIVITY_TYPE;
	}

	#[\Override]
	public function getName(): string {
		// TRANSLATORS Activity app setting label for the email with the link to a signed document after every participant signed. Keep the <strong> markup.
		return $this->l->t('A signed document is <strong>available</strong>');
	}

	#[\Override]
	public function getPriority(): int {
		return 53;
	}

	#[\Override]
	public function canChangeNotification(): bool {
		return false;
	}

	#[\Override]
	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}
