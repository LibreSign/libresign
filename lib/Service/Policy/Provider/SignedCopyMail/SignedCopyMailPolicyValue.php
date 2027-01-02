<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\SignedCopyMail;

final class SignedCopyMailPolicyValue {
	public const DEFAULT_LINK_VALIDITY_DAYS = 30;
	public const MIN_LINK_VALIDITY_DAYS = 1;
	public const MAX_LINK_VALIDITY_DAYS = 365;

	/** @return array{enabled: bool, link_validity_days: int} */
	public static function defaults(): array {
		return [
			'enabled' => false,
			'link_validity_days' => self::DEFAULT_LINK_VALIDITY_DAYS,
		];
	}

	/** @return array{enabled: bool, link_validity_days: int} */
	public static function normalize(mixed $rawValue): array {
		if (is_string($rawValue)) {
			$trimmed = trim($rawValue);
			if ($trimmed !== '') {
				$decoded = json_decode($trimmed, true);
				if (is_array($decoded)) {
					$rawValue = $decoded;
				}
			}
		}

		if (!is_array($rawValue)) {
			return self::defaults();
		}

		$days = filter_var($rawValue['link_validity_days'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
		return [
			'enabled' => filter_var($rawValue['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
			'link_validity_days' => $days === null
				? self::DEFAULT_LINK_VALIDITY_DAYS
				: max(self::MIN_LINK_VALIDITY_DAYS, min(self::MAX_LINK_VALIDITY_DAYS, $days)),
		];
	}

	/** @param array<string, mixed> $value */
	public static function encode(array $value): string {
		return (string)json_encode(self::normalize($value), JSON_UNESCAPED_SLASHES);
	}
}
