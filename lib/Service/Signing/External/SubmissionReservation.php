<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

/**
 * Internal receipt of a committed private-key reservation. A receipt is not
 * signer authorization and is never included in a controller response.
 * Settlement must verify its operation ID against the durable ledger.
 */
final readonly class SubmissionReservation {
	public function __construct(
		public string $sessionId,
		public string $actorId,
		public int $revision,
		public string $operationId,
	) {
	}
}
