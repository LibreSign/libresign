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

	public function resolve(?string $identifierValue, ?IUser $sessionUser = null): ?IUser {
		if ($identifierValue === null || $identifierValue === '') {
			return null;
		}

		$signer = $this->userManager->get($identifierValue);
		if ($signer instanceof IUser) {
			return $signer;
		}

		$byEmail = $this->userManager->getByEmail($identifierValue);
		if (is_array($byEmail)) {
			if (count($byEmail) === 1 && $byEmail[0] instanceof IUser) {
				return $byEmail[0];
			}
			if (count($byEmail) > 1) {
				// Shared emails cannot identify a unique Nextcloud account signer.
				return null;
			}
		}

		// Some backends can miss a direct get() while still returning the exact
		// UID through search. Never collapse case variants here: distinct
		// case-sensitive backend accounts must remain distinct identities.
		foreach ($this->userManager->search($identifierValue) as $candidate) {
			if ($candidate instanceof IUser && $candidate->getUID() === $identifierValue) {
				return $candidate;
			}
		}

		// Last resort when UserManager cannot resolve the identifier but the
		// active session already is that account (UID or unique email value).
		if ($sessionUser instanceof IUser && $this->userMatchesIdentifier($sessionUser, $identifierValue)) {
			return $sessionUser;
		}

		return null;
	}

	/** A shared email never identifies an account, even when the backend also accepts it as a user ID. */
	public function isUniquelyIdentifiedBy(IUser $user, string $identifierValue): bool {
		$userId = $user->getUID();
		if ($this->resolve($identifierValue, $user)?->getUID() !== $userId) {
			return false;
		}
		return $userId === $identifierValue || count($this->userManager->getByEmail($identifierValue)) === 1;
	}

	private function userMatchesIdentifier(IUser $user, string $identifierValue): bool {
		if ($user->getUID() === $identifierValue) {
			return true;
		}
		$email = $user->getEMailAddress();
		return is_string($email) && $email !== '' && strcasecmp($email, $identifierValue) === 0;
	}
}
