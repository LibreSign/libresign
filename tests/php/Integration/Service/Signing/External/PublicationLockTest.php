<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OC\Lock\DBLockingProvider;
use OCA\Libresign\Service\Signing\External\PublicationLock;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Lock\LockedException;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

#[Group('DB')]
final class PublicationLockTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private function lock(): PublicationLock {
		// Limits the length of a key, unlike the memcache providers.
		return new PublicationLock(new DBLockingProvider(Server::get(IDBConnection::class), Server::get(ITimeFactory::class)),
			Server::get(LoggerInterface::class));
	}

	public function testASessionIsHeldByOneProcessAtATime(): void {
		$sessionId = bin2hex(random_bytes(16));
		$entered = false;

		$this->lock()->run($sessionId, function () use ($sessionId, &$entered): void {
			try {
				$this->lock()->run($sessionId, static function () use (&$entered): void {
					$entered = true;
				});
				self::fail('The session is already held');
			} catch (LockedException) {
			}
		});

		self::assertFalse($entered);
		self::assertSame('free again', $this->lock()->run($sessionId, static fn (): string => 'free again'));
	}

	public function testASessionIsReleasedWhenTheOperationFails(): void {
		$sessionId = bin2hex(random_bytes(16));
		try {
			$this->lock()->run($sessionId, static fn (): never => throw new \RuntimeException('failed'));
			self::fail('The failure must propagate');
		} catch (\RuntimeException) {
		}

		self::assertTrue($this->lock()->run($sessionId, static fn (): bool => true));
	}

	public function testDifferentSessionsDoNotBlockEachOther(): void {
		$result = $this->lock()->run('one', fn (): string => $this->lock()->run('other', static fn (): string => 'both'));

		self::assertSame('both', $result);
	}
}
