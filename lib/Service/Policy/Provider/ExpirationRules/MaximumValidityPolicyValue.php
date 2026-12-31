<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\ExpirationRules;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Service\Policy\FrozenFilePolicySnapshotResolver;

/**
 * The maximum validity of a signing request, in seconds. 0 means the request
 * does not expire.
 */
final class MaximumValidityPolicyValue {
	public static function normalize(mixed $rawValue): int {
		if (is_int($rawValue)) {
			return max(0, $rawValue);
		}
		if (is_string($rawValue) && is_numeric(trim($rawValue))) {
			return max(0, (int)trim($rawValue));
		}
		if (is_float($rawValue) && is_finite($rawValue)) {
			return max(0, (int)$rawValue);
		}
		return ExpirationRulesPolicy::DEFAULT_MAXIMUM_VALIDITY;
	}

	/**
	 * The snapshot resolver answers with arrays, so the seconds travel wrapped in one.
	 *
	 * @return array{seconds: int}
	 */
	public static function wrap(mixed $rawValue): array {
		return ['seconds' => self::normalize($rawValue)];
	}

	/**
	 * Reads the value stored on a request, the envelope's answering for its
	 * documents.
	 *
	 * @return FrozenFilePolicySnapshotResolver<array{seconds: int}>
	 */
	public static function snapshotResolver(FileMapper $fileMapper): FrozenFilePolicySnapshotResolver {
		return new FrozenFilePolicySnapshotResolver(
			$fileMapper,
			ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY,
			self::wrap(...),
		);
	}
}
