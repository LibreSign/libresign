<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCP\IDBConnection;
use OCP\Server;

/** @group DB */
final class DatabasePacketLimitTest extends \OCA\Libresign\Tests\Integration\TestCase {
	public function testOnlyMysqlReportsTheLargestPacketItAccepts(): void {
		$db = Server::get(IDBConnection::class);

		$limit = (new DatabasePacketLimit($db))->bytes();

		if ($db->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL) {
			self::assertSame((int)$db->executeQuery('SELECT @@max_allowed_packet')->fetchOne(), $limit);
			self::assertGreaterThan(0, $limit);
		} else {
			self::assertNull($limit);
		}
	}
}
