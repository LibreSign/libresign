<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Activity\Settings;

use OCA\Libresign\Enum\IdDocEvent;
use OCP\IL10N;

class IdDocSubmitted extends LibresignActivitySettings {
	public function __construct(
		protected IL10N $l,
	) {
	}

	#[\Override]
	public function getIdentifier(): string {
		return IdDocEvent::Submitted->activityType();
	}

	#[\Override]
	public function getName(): string {
		// TRANSLATORS Activity app setting label for the notice that approvers receive when a signer submits an identification document. Keep the <strong> markup.
		return $this->l->t('An identification document is <strong>waiting for approval</strong>');
	}

	#[\Override]
	public function getPriority(): int {
		return 53;
	}
}
