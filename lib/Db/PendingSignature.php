<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

/** A document that an account can sign now. */
final readonly class PendingSignature {
	public function __construct(
		public File $file,
		public string $signRequestUuid,
	) {
	}
}
