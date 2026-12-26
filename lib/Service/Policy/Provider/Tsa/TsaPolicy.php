<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\Tsa;

use OCA\Libresign\Service\Policy\Contract\IPolicyDefinition;
use OCA\Libresign\Service\Policy\Contract\IPolicyDefinitionProvider;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\Helper\PolicyKeyNormalizer;

final class TsaPolicy implements IPolicyDefinitionProvider {
	public const string KEY = 'tsa_settings';
	public const string SYSTEM_APP_CONFIG_KEY = self::KEY;
	public const string PASSWORD_APP_CONFIG_KEY = self::SYSTEM_APP_CONFIG_KEY . '.password';

	public function __construct(
		private TsaPolicyManagedValue $managedValue,
	) {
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
				defaultSystemValue: TsaPolicyValue::encode(TsaPolicyValue::defaults()),
				allowedValues: static fn (): array => [],
				normalizer: fn (mixed $rawValue): string => $this->managedValue->normalizeForPersistence($rawValue),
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
