<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureValue;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

final class SyntheticRemoteSigningProviders implements RemoteSigningProviders {
	/** @var list<string> */
	public array $integrationsUsed = [];
	public ?\Closure $beforeSupportCheck = null;

	public function __construct(
		public SyntheticCredentialDiscovery $discovery,
		public SyntheticRemoteSigner $signer,
	) {
	}

	#[\Override]
	public function supports(ExternalIntegrationRecord $integration): bool {
		if ($this->beforeSupportCheck instanceof \Closure) {
			$hook = $this->beforeSupportCheck;
			$this->beforeSupportCheck = null;
			$hook();
		}
		return $integration->driverId === CscDriver::ID;
	}

	#[\Override]
	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool {
		return false;
	}

	#[\Override]
	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider {
		if (!$this->supports($integration)) {
			throw new \DomainException('Unsupported synthetic driver');
		}
		$this->integrationsUsed[] = $integration->id;
		return new class($this->discovery, $this->signer) implements RemoteSigningProvider {
			public function __construct(
				private SyntheticCredentialDiscovery $discovery,
				private SyntheticRemoteSigner $signer,
			) {
			}

			#[\Override]
			public function certificates(?string $identifier = null): array {
				return $this->discovery->certificates($identifier);
			}

			#[\Override]
			public function sign(ExternalSigningPayload $payload, RemoteCertificate $certificate): SignatureValue {
				return $this->signer->sign($payload, $certificate);
			}
		};
	}
}
