<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;

final class IntegrationAccess {
	private const int PAGE_SIZE = 100;

	public function __construct(
		private ExternalIntegrationStore $integrations,
		private ExternalIntegrationAvailability $availability,
		private ExternalSigningDriverCatalog $drivers,
		private PolicyService $policies,
		private RemoteSigningProviders $providers,
		private NativeSigningRequirements $nativeRequirements,
	) {
	}

	public function requireUsable(AuthorizedRequest $request, string $integrationId): ExternalIntegrationRecord {
		$integration = $this->policyAllows($request) ? $this->integrations->find($integrationId) : null;
		if (!$integration instanceof \OCA\Libresign\Service\Signing\ExternalIntegrationRecord || !$this->canStartSigning($integration, $this->availableDriverIds())) {
			throw new ExternalSigningAccessDeniedException('External signing integration is not available');
		}
		return $integration;
	}

	public function requireRecoverable(string $integrationId): ExternalIntegrationRecord {
		$integration = $this->integrations->findRetainedReference($integrationId);
		if (!$integration instanceof \OCA\Libresign\Service\Signing\ExternalIntegrationRecord
			|| !$this->availability->canRecoverSigning(in_array($integration->driverId, $this->availableDriverIds(), true))) {
			throw new ExternalSigningAccessDeniedException('External signing integration is not available');
		}
		return $integration;
	}

	/** @return list<ExternalIntegrationRecord> */
	public function listUsable(AuthorizedRequest $request): array {
		if (!$this->policyAllows($request)) {
			return [];
		}
		$availableDriverIds = $this->availableDriverIds();
		$usable = [];
		$cursor = 0;
		do {
			$page = $this->integrations->listPage($cursor, self::PAGE_SIZE);
			foreach ($page['items'] as $integration) {
				if ($this->canStartSigning($integration, $availableDriverIds)) {
					$usable[] = $integration;
				}
			}
			$cursor = $page['nextCursor'];
		} while ($cursor !== null);
		return $usable;
	}

	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool {
		return $this->providers->providesPersonalAuthorization($integration);
	}

	private function policyAllows(AuthorizedRequest $request): bool {
		if ($this->nativeRequirements->requiredFor($request)) {
			return false;
		}
		$ownerId = $request->file->getUserId();
		if ($ownerId === null || $ownerId === '') {
			return false;
		}
		return $this->policies->resolveForUserId(ExternalSigningPolicy::KEY, $ownerId)->getEffectiveValueAsBool(false);
	}

	/** @param list<string> $availableDriverIds */
	private function canStartSigning(ExternalIntegrationRecord $integration, array $availableDriverIds): bool {
		return $this->availability->canStartSigning($integration, in_array($integration->driverId, $availableDriverIds, true))
			&& $this->providers->supports($integration);
	}

	/** @return list<string> */
	private function availableDriverIds(): array {
		$available = [];
		foreach ($this->drivers->listDrivers() as $driver) {
			if ($driver['available'] === true) {
				$available[] = $driver['id'];
			}
		}
		return $available;
	}
}
