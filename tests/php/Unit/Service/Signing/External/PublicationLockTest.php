<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\PublicationLock;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PublicationLockTest extends TestCase {
	private function lockThatCannotBeReleased(): PublicationLock {
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('releaseLock')->willThrowException(new \RuntimeException('Locking backend unavailable'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');
		return new PublicationLock($locking, $logger);
	}

	public function testACommittedResultSurvivesAFailedRelease(): void {
		self::assertSame('published', $this->lockThatCannotBeReleased()->run('session', static fn (): string => 'published'));
	}

	public function testTheFailureOfTheOperationIsNotReplacedByAFailedRelease(): void {
		$failure = new \DomainException('The document changed');

		try {
			$this->lockThatCannotBeReleased()->run('session', static fn (): never => throw $failure);
			self::fail('The failure must propagate');
		} catch (\DomainException $exception) {
			self::assertSame($failure, $exception);
		}
	}
}
