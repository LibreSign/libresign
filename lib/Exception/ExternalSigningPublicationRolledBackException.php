<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

final class ExternalSigningPublicationRolledBackException extends \RuntimeException {
	public function __construct(\Throwable $cause) {
		parent::__construct('Publication transaction was rolled back', 0, $cause);
	}
}
