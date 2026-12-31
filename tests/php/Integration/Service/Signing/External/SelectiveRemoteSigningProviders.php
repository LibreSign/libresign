<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;

final class SelectiveRemoteSigningProviders implements RemoteSigningProviders {
	/** @var list<string> */
	public array $refusedIds = [];
	public bool $refusesEveryIntegration = false;
	/** @var list<string> */
	public array $personallyAuthorizingIds = [];

	#[\Override]
	public function supports(ExternalIntegrationRecord $integration): bool {
		return !$this->refusesEveryIntegration && !in_array($integration->id, $this->refusedIds, true);
	}

	#[\Override]
	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool {
		return in_array($integration->id, $this->personallyAuthorizingIds, true);
	}

	#[\Override]
	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider {
		throw new \DomainException('Integration access never builds a provider');
	}
}
