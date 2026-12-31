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
		return $this->laboratoryFor($integration) instanceof \OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
	}

	#[\Override]
	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool {
		return false;
	}

	#[\Override]
	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider {
		return $this->laboratoryFor($integration)
			?? throw new \DomainException('The CSC provider only serves the synthetic laboratory pinned by the server operator');
	}

	private function laboratoryFor(ExternalIntegrationRecord $integration): ?CscIntegration {
		if ($integration->driverId !== CscDriver::ID) {
			return null;
		}
		if ($integration->hasSecrets) {
			$this->logUnserved($integration, 'CSC integration holds an access token; only the tokenless synthetic laboratory is served.');
			return null;
		}
		try {
			return CscIntegration::fromConfiguredSyntheticLab($this->clientService, $this->systemConfig, $this->logger,
				$integration->configuration);
		} catch (\LogicException $unusable) {
			$this->logUnserved($integration, $unusable->getMessage());
			return null;
		}
	}

	private function logUnserved(ExternalIntegrationRecord $integration, string $reason): void {
		$this->logger->warning('CSC integration cannot be offered to signers', [
			'integrationId' => $integration->id,
			'reason' => $reason,
		]);
	}
}
