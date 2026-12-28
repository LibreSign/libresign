<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider;

use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;

interface RemoteSigningProviders {
	public function supports(ExternalIntegrationRecord $integration): bool;

	public function providesPersonalAuthorization(ExternalIntegrationRecord $integration): bool;

	public function forIntegration(ExternalIntegrationRecord $integration): RemoteSigningProvider;
}
