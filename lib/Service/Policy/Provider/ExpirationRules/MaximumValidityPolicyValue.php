<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\ExpirationRules;

use OCA\Libresign\Db\File as FileEntity;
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

	/** The value stored on this file only, null when it has none. */
	public static function getStoredValue(FileEntity $file): ?int {
		$entry = (($file->getMetadata() ?? [])['policy_snapshot'] ?? [])[ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY] ?? null;
		if (!is_array($entry) || !array_key_exists('effectiveValue', $entry)) {
			return null;
		}
		return self::normalize($entry['effectiveValue']);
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
			static fn (mixed $value): array => ['seconds' => self::normalize($value)],
		);
	}
}
