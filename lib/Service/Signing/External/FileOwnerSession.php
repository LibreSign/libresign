<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\Files\ISetupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Changes files as their owner, because the signer may have no access to them or no account at all.
 *
 * Nextcloud keeps the first filesystem that was set up as the default one. Apps such as files_versions look for the
 * changed file there, so the filesystem of the owner has to be the default while the operation runs.
 */
final class FileOwnerSession {
	private ?string $activeOwner = null;

	public function __construct(
		private IUserSession $userSession,
		private ISetupManager $setupManager,
	) {
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run(?IUser $owner, callable $operation): mixed {
		if (!$owner instanceof IUser || $this->activeOwner === $owner->getUID()) {
			return $operation();
		}
		$currentUser = $this->userSession->getUser();
		$previousOwner = $this->activeOwner;
		$this->activeOwner = $owner->getUID();
		try {
			$this->become($owner);
			return $operation();
		} finally {
			$this->activeOwner = $previousOwner;
			$this->become($currentUser);
		}
	}

	private function become(?IUser $user): void {
		$this->userSession->setVolatileActiveUser($user);
		$this->setupManager->tearDown();
		if ($user instanceof IUser) {
			$this->setupManager->setupForUser($user);
		}
	}
}
