<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscRemoteSigningProviders;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CscRemoteSigningProvidersTest extends TestCase {
	public function testAnIntegrationTheLaboratoryCannotServeIsLoggedForTheAdministrator(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default = false): bool => $key === 'allow_local_remote_servers' ? true : $default,
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('CSC integration cannot be offered'),
			$this->callback(function (array $context): bool {
				$this->assertSame(str_repeat('b', 32), $context['integrationId']);
				$this->assertSame('CSC requires Nextcloud local-address blocking and DNS pinning.', $context['reason']);
				return true;
			}),
		);
		$providers = new CscRemoteSigningProviders($this->createMock(IClientService::class), $config, $logger);

		$this->assertFalse($providers->supports(new ExternalIntegrationRecord(
			id: str_repeat('b', 32), driverId: CscDriver::ID, name: 'CSC laboratory',
			configuration: ['baseUrl' => 'https://csc.example.org'], enabled: true, hasSecrets: false, revision: 1,
			createdAt: '2026-12-15T00:00:00+00:00', updatedAt: '2026-12-15T00:00:00+00:00',
		)));
	}

	public function testAnIntegrationHoldingAnAccessTokenIsLoggedForTheAdministrator(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('CSC integration cannot be offered'),
			$this->callback(static fn (array $context): bool => $context['integrationId'] === str_repeat('d', 32)
				&& str_contains($context['reason'], 'access token')),
		);
		$providers = new CscRemoteSigningProviders($this->createMock(IClientService::class), $this->createMock(IConfig::class), $logger);

		$this->assertFalse($providers->supports(new ExternalIntegrationRecord(
			id: str_repeat('d', 32), driverId: CscDriver::ID, name: 'CSC with token',
			configuration: ['baseUrl' => 'https://csc.example.org'], enabled: true, hasSecrets: true, revision: 1,
			createdAt: '2026-12-15T00:00:00+00:00', updatedAt: '2026-12-15T00:00:00+00:00',
		)));
	}

	public function testAnIntegrationOfAnotherDriverIsNotLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$providers = new CscRemoteSigningProviders($this->createMock(IClientService::class), $this->createMock(IConfig::class), $logger);

		$this->assertFalse($providers->supports(new ExternalIntegrationRecord(
			id: str_repeat('c', 32), driverId: 'another-driver', name: 'Other provider',
			configuration: [], enabled: true, hasSecrets: false, revision: 1,
			createdAt: '2026-12-15T00:00:00+00:00', updatedAt: '2026-12-15T00:00:00+00:00',
		)));
	}

	public function testTheSyntheticLaboratoryNeverAuthorizesTheSignerPersonally(): void {
		$providers = new CscRemoteSigningProviders($this->createMock(IClientService::class), $this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class));

		$this->assertFalse($providers->providesPersonalAuthorization(new ExternalIntegrationRecord(
			id: str_repeat('d', 32), driverId: CscDriver::ID, name: 'CSC laboratory',
			configuration: ['baseUrl' => 'https://csc.example.org'], enabled: true, hasSecrets: false, revision: 1,
			createdAt: '2026-12-15T00:00:00+00:00', updatedAt: '2026-12-15T00:00:00+00:00',
		)));
	}
}
