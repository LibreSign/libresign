<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

final class CscRemoteSigningProviders implements RemoteSigningProviders {
	public function __construct(
		private IClientService $clientService,
		private IConfig $systemConfig,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function supports(ExternalIntegrationRecord $integration): bool {
		$pinnedUrl = $this->systemConfig->getSystemValueString('libresign_csc_synthetic_lab_url', '');
		$pinnedCertificateSha256 = $this->systemConfig->getSystemValueString('libresign_csc_synthetic_lab_certificate_sha256', '');
		return $integration->driverId === CscDriver::ID
			&& !$integration->hasSecrets
			&& !$this->systemConfig->getSystemValueBool('allow_local_remote_servers', false)
			&& $this->systemConfig->getSystemValueBool('dns_pinning', true)
			&& preg_match('/^[a-f0-9]{64}$/D', $pinnedCertificateSha256) === 1
			&& $integration->configuration === ['baseUrl' => $pinnedUrl];
	}

	#[\Override]
	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider {
		if (!$this->supports($integration)) {
			throw new \DomainException('The CSC provider only serves the synthetic laboratory pinned by the server operator');
		}
		return CscIntegration::fromConfiguredSyntheticLab($this->clientService, $this->systemConfig, $this->logger,
			['baseUrl' => (string)$integration->configuration['baseUrl']]);
	}
}
