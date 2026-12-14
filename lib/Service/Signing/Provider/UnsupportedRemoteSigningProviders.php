<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;

final class UnsupportedRemoteSigningProviders implements RemoteSigningProviders {
	#[\Override]
	public function supports(ExternalIntegrationRecord $integration): bool {
		return false;
	}

	#[\Override]
	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider {
		throw new \DomainException('No remote signing provider supports this integration driver');
	}
}
