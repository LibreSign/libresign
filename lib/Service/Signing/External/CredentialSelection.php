<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteCertificateDiscoveryInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

final class CredentialSelection {
	private const MAX_CREDENTIALS = 32;
	private const MAX_IDENTIFIER_LENGTH = 255;

	public function __construct(
		private Authorization $authorization,
		private IntegrationAccess $integrationAccess,
		private CredentialEligibility $eligibility,
	) {
	}

	/**
	 * @return list<array{id: string, name: string, driverId: string}>
	 */
	public function listIntegrations(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
	): array {
		$request = $this->authorization->authorizeToInspect($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		return array_map(
			static fn (ExternalIntegrationRecord $integration): array => [
				'id' => $integration->id,
				'name' => $integration->name,
				'driverId' => $integration->driverId,
			],
			$this->integrationAccess->listUsable($request),
		);
	}

	/**
	 * @param \Closure(ExternalIntegrationRecord): RemoteCertificateDiscoveryInterface $discoveryForIntegration
	 * @return list<array{id: string, certificateSha256: string, subject: string, keyType: 'rsa'|'ec', validTo: string}>
	 */
	public function discover(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $integrationId,
		\Closure $discoveryForIntegration,
	): array {
		$request = $this->authorization->authorizeToInspect($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		$integration = $this->integrationAccess->requireUsable($request, $integrationId);
		$remoteCredentials = $discoveryForIntegration($integration)->certificates();
		if (count($remoteCredentials) > self::MAX_CREDENTIALS) {
			throw new \DomainException('Remote signing provider returned too many credentials');
		}
		$eligible = [];
		$seenIdentifiers = [];
		foreach ($remoteCredentials as $remoteCredential) {
			$this->assertValidIdentifier($remoteCredential->identifier);
			if (isset($seenIdentifiers[$remoteCredential->identifier])) {
				throw new \DomainException('Remote signing provider returned a duplicate credential');
			}
			$seenIdentifiers[$remoteCredential->identifier] = true;
			try {
				$eligible[] = $this->eligibility->describe($remoteCredential);
			} catch (\DomainException) {
				continue;
			}
		}
		return $eligible;
	}

	/**
	 * @param \Closure(ExternalIntegrationRecord): RemoteCertificateDiscoveryInterface $discoveryForIntegration
	 */
	public function requireCredentialForSigning(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $integrationId,
		\Closure $discoveryForIntegration,
		string $credentialId,
		string $expectedCertificateSha256,
		?ExternalSigningPayload $payload = null,
	): RemoteCertificate {
		$request = $this->authorization->authorize($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		$integration = $this->integrationAccess->requireUsable($request, $integrationId);
		$this->assertValidIdentifier($credentialId);
		$matches = $discoveryForIntegration($integration)->certificates($credentialId);
		if (count($matches) !== 1 || !hash_equals($credentialId, $matches[0]->identifier)) {
			throw new \DomainException('Remote signing credential is not available');
		}
		$credential = $matches[0];
		$description = $this->eligibility->describe($credential);
		if (!hash_equals($expectedCertificateSha256, $description['certificateSha256'])) {
			throw new \DomainException('Remote signing credential certificate has changed');
		}
		if ($payload !== null) {
			$this->eligibility->assertCompatible($credential, $payload);
		}
		return $credential;
	}

	private function assertValidIdentifier(string $identifier): void {
		if ($identifier === '' || strlen($identifier) > self::MAX_IDENTIFIER_LENGTH) {
			throw new \DomainException('Remote signing credential identifier is invalid');
		}
	}
}
