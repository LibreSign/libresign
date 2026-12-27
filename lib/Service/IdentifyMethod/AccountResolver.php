<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use OCP\IUser;
use OCP\IUserManager;

/** Finds the account behind the identifier of the account method: a user ID or an email. */
class AccountResolver {
	public function __construct(
		private IUserManager $userManager,
	) {
	}

	public function resolve(string $identifierValue): ?IUser {
		$signer = $this->userManager->get($identifierValue);
		if ($signer instanceof IUser) {
			return $signer;
		}
		// Shared emails cannot identify a unique Nextcloud account signer.
		$byEmail = $this->userManager->getByEmail($identifierValue);
		return count($byEmail) === 1 ? current($byEmail) : null;
	}
}
