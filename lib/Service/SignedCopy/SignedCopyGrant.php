<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\SignedCopy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;

/** One authorized recipient and the single document the link opens. */
final readonly class SignedCopyGrant {
	public function __construct(
		public SignRequest $signRequest,
		public FileEntity $document,
	) {
	}
}
