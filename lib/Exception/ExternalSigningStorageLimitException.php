<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

final class ExternalSigningStorageLimitException extends \InvalidArgumentException {
	public function __construct(
		public readonly int $requiredBytes,
		public readonly int $limitBytes,
	) {
		parent::__construct('Prepared signing state exceeds the database packet limit');
	}
}
