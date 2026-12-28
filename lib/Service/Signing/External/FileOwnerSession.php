<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\IUser;
use OCP\IUserSession;

/** Changes files as their owner, because the signer may have no access to them or no account at all. */
final class FileOwnerSession {
	public function __construct(
		private IUserSession $userSession,
	) {
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run(?IUser $owner, callable $operation): mixed {
		$currentUser = $this->userSession->getUser();
		if (!$owner instanceof IUser || $currentUser?->getUID() === $owner->getUID()) {
			return $operation();
		}
		$this->userSession->setVolatileActiveUser($owner);
		try {
			return $operation();
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}
}
