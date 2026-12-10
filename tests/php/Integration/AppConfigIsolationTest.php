<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration;

use OCA\Libresign\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Depends;

final class AppConfigIsolationTest extends TestCase {
	private const KEY = 'app_config_isolation_probe';

	public function testValueIsCachedAndThenChangedOutsideTheTestConfiguration(): void {
		$this->writeStoredValue('before');
		$this->getMockAppConfig()->clearCache();
		self::assertSame('before', $this->getMockAppConfig()->getValueString(Application::APP_ID, self::KEY));

		$this->writeStoredValue('after');
	}

	#[Depends('testValueIsCachedAndThenChangedOutsideTheTestConfiguration')]
	public function testNextTestReadsTheStoredValueInsteadOfThePreviousCache(): void {
		try {
			self::assertSame('after', $this->getMockAppConfig()->getValueString(Application::APP_ID, self::KEY));
		} finally {
			$this->deleteStoredValue();
			$this->getMockAppConfig()->clearCache();
		}
	}

	private function writeStoredValue(string $value): void {
		$this->deleteStoredValue();
		$insert = Server::get(IDBConnection::class)->getQueryBuilder();
		$insert->insert('appconfig')
			->values([
				'appid' => $insert->createNamedParameter(Application::APP_ID),
				'configkey' => $insert->createNamedParameter(self::KEY),
				'configvalue' => $insert->createNamedParameter($value),
				'type' => $insert->createNamedParameter(IAppConfig::VALUE_STRING),
				'lazy' => $insert->createNamedParameter(0),
			])
			->executeStatement();
	}

	private function deleteStoredValue(): void {
		$delete = Server::get(IDBConnection::class)->getQueryBuilder();
		$delete->delete('appconfig')
			->where($delete->expr()->eq('appid', $delete->createNamedParameter(Application::APP_ID)))
			->andWhere($delete->expr()->eq('configkey', $delete->createNamedParameter(self::KEY)))
			->executeStatement();
	}
}
