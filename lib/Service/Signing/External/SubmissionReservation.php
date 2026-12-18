<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

final readonly class SubmissionReservation {
	public function __construct(
		public string $sessionId,
		public string $actorId,
		public int $revision,
		public string $operationId,
	) {
	}
}
