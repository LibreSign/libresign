<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\Provider;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCP\Server;

final class RemoteSigningProvidersTest extends \OCA\Libresign\Tests\Integration\TestCase {
	public function testTheApplicationSupportsNoDriverUntilOneHasAProvider(): void {
		$providers = Server::get(RemoteSigningProviders::class);

		self::assertFalse($providers->supports(new ExternalIntegrationRecord(
			id: str_repeat('a', 32), driverId: CscDriver::ID, name: 'Provider', enabled: true,
			configuration: [], hasSecrets: false, revision: 1,
			createdAt: '2026-12-11T00:00:00+00:00', updatedAt: '2026-12-11T00:00:00+00:00',
		)));
	}

	public function testTheApplicationRefusesToBuildAProviderForAnyIntegration(): void {
		$providers = Server::get(RemoteSigningProviders::class);

		$this->expectException(\DomainException::class);
		$providers->forIntegration(new ExternalIntegrationRecord(
			id: str_repeat('a', 32), driverId: CscDriver::ID, name: 'Provider', enabled: true,
			configuration: [], hasSecrets: false, revision: 1,
			createdAt: '2026-12-11T00:00:00+00:00', updatedAt: '2026-12-11T00:00:00+00:00',
		));
	}
}
