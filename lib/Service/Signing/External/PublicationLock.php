<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Only one process at a time publishes a session or removes what an unfinished publication left behind.
 */
final class PublicationLock {
	public function __construct(
		private ILockingProvider $locking,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Fails with a LockedException when another process holds the session.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run(string $sessionId, callable $operation): mixed {
		// Hashed because the database locking provider stores at most 64 characters.
		$key = 'libresign/publication/' . md5($sessionId);
		$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			return $operation();
		} finally {
			$this->release($key);
		}
	}

	/** What the operation did is already committed, so a failure here must not replace its outcome. The lock expires by itself. */
	private function release(string $key): void {
		try {
			$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable $exception) {
			$this->logger->error('Publication lock release failed', ['exception' => $exception]);
		}
	}
}
