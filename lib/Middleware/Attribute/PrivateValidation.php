<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Middleware\Attribute;

use Attribute;

#[Attribute]
class PrivateValidation {
	/**
	 * @param bool $allowValidSignRequestUuid Accept the route UUID as credential.
	 * @param bool $allowParticipantOfFile The route UUID identifies a file, which is not
	 *                                     a credential. Also require, as the `signRequestUuid` parameter,
	 *                                     the UUID of a sign request that gives access to that file.
	 */
	public function __construct(
		private bool $allowValidSignRequestUuid = false,
		private bool $allowParticipantOfFile = false,
	) {
	}

	public function allowParticipantOfFile(): bool {
		return $this->allowParticipantOfFile;
	}

	public function allowValidSignRequestUuid(): bool {
		return $this->allowValidSignRequestUuid;
	}
}
