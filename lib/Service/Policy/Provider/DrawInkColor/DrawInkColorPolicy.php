<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\DrawInkColor;

use OCA\Libresign\Service\Policy\Contract\IPolicyDefinition;
use OCA\Libresign\Service\Policy\Contract\IPolicyDefinitionProvider;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\Helper\PolicyKeyNormalizer;

/**
 * Initial ink color of the draw signature pad. The signer can still
 * choose another color in the pad, so only the system scope is supported.
 */
final class DrawInkColorPolicy implements IPolicyDefinitionProvider {
	public const string KEY = 'draw_ink_color';
	public const string SYSTEM_APP_CONFIG_KEY = self::KEY;
	public const string DEFAULT_COLOR = '#000000';
	private const string COLOR_PATTERN = '/^#[0-9a-f]{6}$/';

	public static function colorOrDefault(mixed $value): string {
		return is_string($value) && self::isValidColor($value) ? $value : self::DEFAULT_COLOR;
	}

	private static function isValidColor(string $value): bool {
		return preg_match(self::COLOR_PATTERN, $value) === 1;
	}

	#[\Override]
	public function keys(): array {
		return [
			self::KEY,
		];
	}

	#[\Override]
	public function get(string|\BackedEnum $policyKey): IPolicyDefinition {
		return match (PolicyKeyNormalizer::normalize($policyKey)) {
			self::KEY => new PolicySpec(
				key: self::KEY,
				defaultSystemValue: self::DEFAULT_COLOR,
				allowedValues: [],
				normalizer: static fn (mixed $rawValue): string => is_string($rawValue) ? strtolower(trim($rawValue)) : '',
				validator: static function (mixed $value): void {
					if (!is_string($value) || !self::isValidColor($value)) {
						throw new \InvalidArgumentException('Invalid value for ' . self::KEY);
					}
				},
				appConfigKey: self::SYSTEM_APP_CONFIG_KEY,
				supportsUserPreference: false,
				supportsRequestOverride: false,
				requestLifecycle: PolicySpec::LIFECYCLE_RUNTIME,
				supportedScopes: [PolicySpec::SCOPE_SYSTEM],
				supportsGroupAdminDelegation: false,
			),
			default => throw new \InvalidArgumentException('Unknown policy key: ' . PolicyKeyNormalizer::normalize($policyKey)),
		};
	}
}
