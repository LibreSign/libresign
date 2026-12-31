<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationMetadataValidator;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;

/**
 * Decides which part of a signer's stored metadata a viewer receives.
 *
 * The stored metadata holds the signer's IP address, user agent and location.
 * Validation responses are public by default, so everyone else only gets
 * what the document itself already shows.
 */
final class SignerMetadataPresenter {
	private const array PUBLIC_KEYS = [
		SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY,
		'certificate_info',
	];

	private const array REQUESTER_KEYS = [
		...self::PUBLIC_KEYS,
		SignerGeolocationMetadataValidator::METADATA_GEOLOCATION_KEY,
		'notify',
	];

	/**
	 * @param array<string, mixed>|null $metadata
	 * @param bool $isSigner The viewer is authenticated as this signer.
	 * @param bool $isRequester The viewer requested the signatures.
	 * @return array<string, mixed>
	 */
	public static function present(?array $metadata, bool $isSigner, bool $isRequester): array {
		if ($metadata === null) {
			return [];
		}
		if ($isSigner) {
			return $metadata;
		}

		$allowedKeys = $isRequester ? self::REQUESTER_KEYS : self::PUBLIC_KEYS;
		$presented = array_intersect_key($metadata, array_flip($allowedKeys));

		// The requester sees where the signer was, not their IP address.
		$geolocationKey = SignerGeolocationMetadataValidator::METADATA_GEOLOCATION_KEY;
		$ipKey = SignerGeolocationMetadataValidator::METADATA_IP_KEY;
		if (isset($presented[$geolocationKey][$ipKey]) && is_array($presented[$geolocationKey][$ipKey])) {
			unset($presented[$geolocationKey][$ipKey]['sourceIp']);
		}

		return $presented;
	}
}
