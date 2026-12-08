<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscCredentialEligibility;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;

/**
 * Provider-neutral signer-facing discovery, restricted to synthetic CSC v1.
 *
 * The real-provider path deliberately remains closed until individual CSC
 * authentication and hash-bound private-key authorization are implemented.
 * An administrator token alone cannot satisfy this requirement.
 *
 * No method accepts a client-provided actor ID, certificate or preparation.
 */
final class CredentialSelection {
	/**
	 * Resolve a server-discovered credential and its permitted PDF profile.
	 *
	 * Keep this pure: the caller must authorize and refresh discovery first.
	 * No database, HTTP client or signer identity is required to test this
	 * decision. Never accept a client-submitted list of eligible credentials.
	 *
	 * @param list<array<string, mixed>> $choices
	 * @return array<string, mixed>
	 */
	public static function requireEligibleCredential(array $choices, string $credentialId, string $profile): array {
		foreach ($choices as $choice) {
			if (($choice['id'] ?? null) !== $credentialId) {
				continue;
			}
			if (is_array($choice['profiles'] ?? null)
				&& in_array($profile, $choice['profiles'], true)
				&& is_string($choice['certificateSha256'] ?? null)) {
				return $choice;
			}
			break;
		}
		throw new \DomainException('Selected CSC credential or PDF profile is not eligible');
	}

}
