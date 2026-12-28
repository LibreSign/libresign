<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\Provider;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

final class RemoteSigningProvidersTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const string PINNED_URL = 'https://synthetic-csc.example.org';
	private const string PINNED_CERTIFICATE_SHA256 = 'a3c9c0b4f6a5e1d2c3b4a5f6e7d8c9b0a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';

	public function testTheApplicationBuildsACscProviderForTheIntegrationPinnedByTheServerOperator(): void {
		$this->pinSyntheticLaboratory(self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256);
		$this->protectOutgoingRequests();
		$providers = Server::get(RemoteSigningProviders::class);
		$integration = self::integration();

		self::assertTrue($providers->supports($integration));
		self::assertInstanceOf(RemoteSigningProvider::class, $providers->forIntegration($integration));
	}

	#[DataProvider('integrationsOutsideThePin')]
	public function testTheApplicationRefusesIntegrationsOutsideTheOperatorPin(
		string $pinnedUrl,
		string $pinnedCertificateSha256,
		ExternalIntegrationRecord $integration,
	): void {
		$this->pinSyntheticLaboratory($pinnedUrl, $pinnedCertificateSha256);
		$this->protectOutgoingRequests();
		$providers = Server::get(RemoteSigningProviders::class);

		self::assertFalse($providers->supports($integration));
		$this->expectException(\DomainException::class);
		$providers->forIntegration($integration);
	}

	public static function integrationsOutsideThePin(): array {
		return [
			'no laboratory pinned' => ['', '', self::integration()],
			'URL pinned without a certificate' => [self::PINNED_URL, '', self::integration()],
			'certificate pin that is not a SHA-256 fingerprint' => [self::PINNED_URL, 'not-a-fingerprint', self::integration()],
			'another service URL' => [self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256,
				self::integration(configuration: ['baseUrl' => 'https://another-csc.example.org'])],
			'integration holding an access token' => [self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256,
				self::integration(hasSecrets: true)],
			'configuration beyond the service URL' => [self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256,
				self::integration(configuration: ['baseUrl' => self::PINNED_URL, 'credential' => 'chosen-by-admin'])],
			'another driver' => [self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256,
				self::integration(driverId: 'another-driver')],
		];
	}

	#[DataProvider('pinnedUrlsTheCscAdapterRefuses')]
	public function testTheApplicationRefusesAPinnedUrlTheCscAdapterCannotUse(string $pinnedUrl): void {
		$this->pinSyntheticLaboratory($pinnedUrl, self::PINNED_CERTIFICATE_SHA256);
		$this->protectOutgoingRequests();

		self::assertFalse(Server::get(RemoteSigningProviders::class)->supports(self::integration(configuration: ['baseUrl' => $pinnedUrl])));
	}

	public static function pinnedUrlsTheCscAdapterRefuses(): array {
		return [
			'reserved test domain' => ['https://csc.example.test'],
			'empty path segment' => ['https://csc.example.org/csc//v1'],
			'encoded path' => ['https://csc.example.org/csc%2Fv1'],
		];
	}

	#[DataProvider('unprotectedOutgoingRequests')]
	public function testTheApplicationRefusesThePinnedIntegrationWhileOutgoingRequestsAreUnprotected(
		bool $allowLocalRemoteServers,
		bool $dnsPinning,
	): void {
		$this->pinSyntheticLaboratory(self::PINNED_URL, self::PINNED_CERTIFICATE_SHA256);
		$this->overwriteSystemConfig('allow_local_remote_servers', $allowLocalRemoteServers);
		$this->overwriteSystemConfig('dns_pinning', $dnsPinning);

		self::assertFalse(Server::get(RemoteSigningProviders::class)->supports(self::integration()));
	}

	public static function unprotectedOutgoingRequests(): array {
		return [
			'local remote servers allowed' => [true, true],
			'DNS pinning disabled' => [false, false],
		];
	}

	private function protectOutgoingRequests(): void {
		$this->overwriteSystemConfig('allow_local_remote_servers', false);
		$this->overwriteSystemConfig('dns_pinning', true);
	}

	private function pinSyntheticLaboratory(string $url, string $certificateSha256): void {
		$this->overwriteSystemConfig('libresign_csc_synthetic_lab_url', $url);
		$this->overwriteSystemConfig('libresign_csc_synthetic_lab_certificate_sha256', $certificateSha256);
	}

	/** @param array<string, mixed> $configuration */
	private static function integration(
		array $configuration = ['baseUrl' => self::PINNED_URL],
		bool $hasSecrets = false,
		string $driverId = CscDriver::ID,
	): ExternalIntegrationRecord {
		return new ExternalIntegrationRecord(
			id: str_repeat('a', 32), driverId: $driverId, name: 'Provider', configuration: $configuration,
			enabled: true, hasSecrets: $hasSecrets, revision: 1,
			createdAt: '2026-12-14T00:00:00+00:00', updatedAt: '2026-12-14T00:00:00+00:00',
		);
	}
}
