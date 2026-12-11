<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\ExternalSigning;

use OCA\Libresign\Service\Policy\Model\ActorRole;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Policy\Provider\PolicyProviders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExternalSigningPolicyTest extends TestCase {
	public function testRegisteredInPolicyRegistry(): void {
		self::assertSame(ExternalSigningPolicy::class, PolicyProviders::BY_KEY[ExternalSigningPolicy::KEY]);
	}

	public function testStoresTheSystemValueUnderThePolicyKeyLikeOtherProviders(): void {
		$definition = (new ExternalSigningPolicy())->get(ExternalSigningPolicy::KEY);
		self::assertSame(ExternalSigningPolicy::KEY, ExternalSigningPolicy::SYSTEM_APP_CONFIG_KEY);
		self::assertSame(ExternalSigningPolicy::SYSTEM_APP_CONFIG_KEY, $definition->getAppConfigKey());
	}

	public function testUsesDefaultDenyAcrossAllStandardScopes(): void {
		$definition = (new ExternalSigningPolicy())->get(ExternalSigningPolicy::KEY);
		self::assertFalse($definition->defaultSystemValue());
		self::assertSame(['system', 'group', 'user'], $definition->supportedScopes());
		self::assertFalse($definition->supportsRequestOverride());
		self::assertFalse($definition->supportsUserPreference());
		self::assertSame(PolicySpec::LIFECYCLE_RUNTIME, $definition->requestLifecycle());
		self::assertSame([false, true], $definition->allowedValues(new PolicyContext()));
	}

	/** @param list<PolicyLayer> $groupLayers */
	#[DataProvider('provideGroupManagementCases')]
	public function testCanCurrentActorManageGroupPolicy(ActorRole $role, ?PolicyLayer $systemPolicy, array $groupLayers, bool $expected): void {
		$definition = (new ExternalSigningPolicy())->get(ExternalSigningPolicy::KEY);
		$context = (new PolicyContext())->setActorRole($role);
		self::assertSame($expected, $definition->canCurrentActorManageGroupPolicy($context, $systemPolicy, $groupLayers));
	}

	/** @return iterable<string, array{ActorRole, ?PolicyLayer, list<PolicyLayer>, bool}> */
	public static function provideGroupManagementCases(): iterable {
		$global = (new PolicyLayer())->setScope('global')->setValue(false)->setAllowChildOverride(true);
		$seed = (new PolicyLayer())->setScope('group')->setValue(true)->setAllowChildOverride(true)->setCreatedBySystemAdmin(true);
		yield 'system administrator' => [ActorRole::systemAdmin(), null, [], true];
		yield 'regular user with delegation' => [ActorRole::regularUser(), $global, [$seed], false];
		yield 'no manageable groups' => [ActorRole::groupAdmin(0), $global, [$seed], false];
		yield 'no delegation' => [ActorRole::groupAdmin(1), null, [], false];
		yield 'global delegation including false value' => [ActorRole::groupAdmin(1), $global, [], true];
		yield 'system-created group seed' => [ActorRole::groupAdmin(1), null, [$seed], true];
		yield 'hidden seed' => [ActorRole::groupAdmin(1), null, [(clone $seed)->setVisibleToChild(false)], false];
		yield 'non-overridable seed' => [ActorRole::groupAdmin(1), null, [(clone $seed)->setAllowChildOverride(false)], false];
		yield 'delegated overlay lineage' => [ActorRole::groupAdmin(1), null, [(clone $seed)->setCreatedBySystemAdmin(false)->setAllowChildOverride(false)->setDelegatedFromSystemCreatedSeed(true)], true];
	}

	#[DataProvider('provideSystemCreatedRuleEditingCases')]
	public function testCanCurrentActorEditSystemCreatedGroupPolicy(ActorRole $role, ?PolicyLayer $systemPolicy, PolicyLayer $existingPolicy, bool $expected): void {
		$definition = (new ExternalSigningPolicy())->get(ExternalSigningPolicy::KEY);
		$context = (new PolicyContext())->setActorRole($role);
		self::assertSame($expected, $definition->canCurrentActorEditSystemCreatedGroupPolicy($context, $systemPolicy, $existingPolicy));
	}

	/** @return iterable<string, array{ActorRole, ?PolicyLayer, PolicyLayer, bool}> */
	public static function provideSystemCreatedRuleEditingCases(): iterable {
		$global = (new PolicyLayer())->setScope('global')->setValue(true)->setAllowChildOverride(true);
		$seed = (new PolicyLayer())->setScope('group')->setValue(false)->setAllowChildOverride(true)->setCreatedBySystemAdmin(true);
		yield 'system administrator' => [ActorRole::systemAdmin(), null, (clone $seed)->setVisibleToChild(false), true];
		yield 'regular user' => [ActorRole::regularUser(), $global, $seed, false];
		yield 'system-created delegated rule' => [ActorRole::groupAdmin(1), null, $seed, true];
		yield 'explicit global delegation' => [ActorRole::groupAdmin(1), $global, (clone $seed)->setCreatedBySystemAdmin(false), true];
		yield 'no delegation' => [ActorRole::groupAdmin(1), null, (clone $seed)->setCreatedBySystemAdmin(false), false];
		yield 'hidden rule despite global delegation' => [ActorRole::groupAdmin(1), $global, (clone $seed)->setVisibleToChild(false), false];
		yield 'non-overridable rule despite global delegation' => [ActorRole::groupAdmin(1), $global, (clone $seed)->setAllowChildOverride(false), false];
		yield 'missing value despite global delegation' => [ActorRole::groupAdmin(1), $global, (clone $seed)->setValue(null), false];
	}

	#[DataProvider('provideValues')]
	public function testValidatesValuesStrictly(mixed $raw, mixed $normalized, bool $valid): void {
		$definition = (new ExternalSigningPolicy())->get(ExternalSigningPolicy::KEY);
		self::assertSame($normalized, $definition->normalizeValue($raw));
		if (!$valid) {
			$this->expectException(\InvalidArgumentException::class);
		}
		$definition->validateValue($normalized, new PolicyContext());
	}

	/** @return iterable<string, array{mixed, mixed, bool}> */
	public static function provideValues(): iterable {
		yield 'allowed' => [true, true, true];
		yield 'denied' => [false, false, true];
		yield 'true string' => ['true', true, true];
		yield 'false string' => ['false', false, true];
		yield 'invalid string' => ['yes', 'yes', false];
		yield 'invalid array' => [['enabled' => true], ['enabled' => true], false];
	}
}
