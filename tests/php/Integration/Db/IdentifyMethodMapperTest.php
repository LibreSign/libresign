<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\ILogger;
use OCP\Log\BeforeMessageLoggedEvent;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class IdentifyMethodMapperTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const int FIRST_SIGN_REQUEST_ID = 900000000;

	private IdentifyMethodMapper $mapper;

	public function setUp(): void {
		parent::setUp();
		$this->mapper = new IdentifyMethodMapper(Server::get(IDBConnection::class));
	}

	/** Nextcloud logs an error for a query with more than 1,000 values in one list. */
	#[DataProvider('provideNumberOfSignRequests')]
	public function testReadsTheMethodsOfAnyNumberOfSignRequestsWithoutLoggingErrors(int $total): void {
		$ids = range(self::FIRST_SIGN_REQUEST_ID, self::FIRST_SIGN_REQUEST_ID + $total - 1);
		$first = $ids[0];
		$last = $ids[$total - 1];
		$errors = 0;
		$countErrors = static function (BeforeMessageLoggedEvent $event) use (&$errors): void {
			if ($event->getLevel() >= ILogger::ERROR) {
				$errors++;
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener(BeforeMessageLoggedEvent::class, $countErrors);
		try {
			$this->insertMethod($first);
			$this->insertMethod($last);

			$methods = array_merge(...$this->mapper->getIdentifyMethodsFromSignRequestIds($ids));
		} finally {
			$dispatcher->removeListener(BeforeMessageLoggedEvent::class, $countErrors);
			$this->mapper->deleteBySignRequestId($first);
			$this->mapper->deleteBySignRequestId($last);
		}

		$found = array_map(static fn (IdentifyMethod $method): int => $method->getSignRequestId(), $methods);
		$this->assertSame([$first, $last], $found);
		$this->assertSame(0, $errors);
	}

	public static function provideNumberOfSignRequests(): array {
		return [
			'few' => [2],
			'at the limit of one query' => [1000],
			'one more than the limit' => [1001],
			'several queries' => [2500],
		];
	}

	private function insertMethod(int $signRequestId): void {
		$method = new IdentifyMethod();
		$method->setSignRequestId($signRequestId);
		$method->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$method->setIdentifierValue($signRequestId . '@example.test');
		$method->setMandatory(1);
		$this->mapper->insert($method);
	}
}
