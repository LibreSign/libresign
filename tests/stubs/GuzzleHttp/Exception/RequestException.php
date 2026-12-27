<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace GuzzleHttp\Exception;

class RequestException extends TransferException {
	/** @return array<string, mixed> */
	public function getHandlerContext(): array {
		return [];
	}
}
