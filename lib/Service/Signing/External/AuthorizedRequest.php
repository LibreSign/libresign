<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;

final readonly class AuthorizedRequest {
	public function __construct(
		public File $file,
		public SignRequest $signRequest,
		public string $actorId,
	) {
	}

	public static function actorOf(int $signRequestId): string {
		return 'sign-request:' . $signRequestId;
	}
}
