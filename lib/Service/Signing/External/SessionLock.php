<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/** Serialize external side effects and operator reconciliation of one session. */
final class SessionLock {
	public function __construct(
		private ILockingProvider $locking,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run(string $sessionId, callable $operation): mixed {
		$key = hash('sha256', 'libresign:csc:session:' . $sessionId);
		try {
			$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			throw new ExternalSigningRevisionConflictException('Signing session is in use', 0, $e);
		}
		try {
			return $operation();
		} finally {
			try {
				$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			} catch (\Throwable $e) {
				try {
					$this->logger->error('CSC session lock release failed', ['exceptionClass' => $e::class]);
				} catch (\Throwable) {
					// A cleanup failure cannot change the operation outcome.
				}
			}
		}
	}
}
