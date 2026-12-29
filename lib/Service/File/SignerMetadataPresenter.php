<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

/**
 * Decides which part of a signer's stored metadata a viewer receives.
 *
 * The stored metadata holds the signer's IP address and user agent.
 * Validation responses are public by default, so everyone else only gets
 * what the document itself already shows.
 */
final class SignerMetadataPresenter {
	private const PUBLIC_KEYS = [
		'certificate_info',
	];

	private const REQUESTER_KEYS = [
		...self::PUBLIC_KEYS,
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
		return array_intersect_key($metadata, array_flip($allowedKeys));
	}
}
