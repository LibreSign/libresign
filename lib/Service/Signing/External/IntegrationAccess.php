<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;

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
		$integration = $this->policyAllows($request->file, $request->signRequest) ? $this->integrations->find($integrationId) : null;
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
		if (!$this->policyAllows($request->file, $request->signRequest)) {
			return [];
		}
		return $this->usableIntegrations(false);
	}

	public function isOfferedTo(File $file, SignRequest $signRequest): bool {
		return $this->policyAllows($file, $signRequest) && $this->usableIntegrations(true) !== [];
	}

	/** @return list<ExternalIntegrationRecord> */
	private function usableIntegrations(bool $firstOnly): array {
		$availableDriverIds = $this->availableDriverIds();
		$usable = [];
		$cursor = 0;
		do {
			$page = $this->integrations->listPage($cursor, self::PAGE_SIZE);
			foreach ($page['items'] as $integration) {
				if ($this->canStartSigning($integration, $availableDriverIds)) {
					$usable[] = $integration;
					if ($firstOnly) {
						return $usable;
					}
				}
			}
			$cursor = $page['nextCursor'];
		} while ($cursor !== null);
		return $usable;
	}

	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool {
		return $this->providers->providesPersonalAuthorization($integration);
	}

	private function policyAllows(File $file, SignRequest $signRequest): bool {
		if (!RequestedSigningMethod::forRequest($signRequest)->allowsExternalCertificate()
			|| $this->nativeRequirements->requiredFor($file, $signRequest)) {
			return false;
		}
		return $this->ownerPolicyAllows($file);
	}

	public function ownerPolicyAllows(File $file): bool {
		$ownerId = $file->getUserId();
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
