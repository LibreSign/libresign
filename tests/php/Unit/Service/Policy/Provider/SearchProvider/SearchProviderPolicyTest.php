<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\SearchProvider;

use OCA\Libresign\Service\Policy\Model\ActorRole;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\PolicyProviders;
use OCA\Libresign\Service\Policy\Provider\SearchProvider\SearchProviderPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchProviderPolicyTest extends TestCase {
	public function testRegisteredInPolicyRegistry(): void {
		self::assertSame(SearchProviderPolicy::class, PolicyProviders::BY_KEY[SearchProviderPolicy::KEY]);
	}

	public function testStoresTheSystemValueUnderThePolicyKeyLikeOtherProviders(): void {
		$definition = (new SearchProviderPolicy())->get(SearchProviderPolicy::KEY);
		self::assertSame(SearchProviderPolicy::KEY, SearchProviderPolicy::SYSTEM_APP_CONFIG_KEY);
		self::assertSame(SearchProviderPolicy::SYSTEM_APP_CONFIG_KEY, $definition->getAppConfigKey());
	}

	public function testIsEnabledByDefaultAndManagedOnlyByAdministrators(): void {
		$definition = (new SearchProviderPolicy())->get(SearchProviderPolicy::KEY);
		self::assertTrue($definition->defaultSystemValue());
		self::assertSame(['system', 'group', 'user'], $definition->supportedScopes());
		self::assertFalse($definition->supportsRequestOverride());
		self::assertFalse($definition->supportsUserPreference());
		self::assertSame(PolicySpec::LIFECYCLE_RUNTIME, $definition->requestLifecycle());
		self::assertSame([false, true], $definition->allowedValues(new PolicyContext()));
	}

	/** @param list<PolicyLayer> $groupLayers */
	#[DataProvider('provideGroupManagementCases')]
	public function testCanCurrentActorManageGroupPolicy(ActorRole $role, ?PolicyLayer $systemPolicy, array $groupLayers, bool $expected): void {
		$definition = (new SearchProviderPolicy())->get(SearchProviderPolicy::KEY);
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
		$definition = (new SearchProviderPolicy())->get(SearchProviderPolicy::KEY);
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
	public function testNormalizesUnknownValuesToDisabled(mixed $raw, bool $expected): void {
		$definition = (new SearchProviderPolicy())->get(SearchProviderPolicy::KEY);
		self::assertSame($expected, $definition->normalizeValue($raw));
	}

	/** @return iterable<string, array{mixed, bool}> */
	public static function provideValues(): iterable {
		yield 'enabled' => [true, true];
		yield 'disabled' => [false, false];
		yield 'one' => ['1', true];
		yield 'zero' => ['0', false];
		yield 'true string' => ['true', true];
		yield 'false string' => ['false', false];
		yield 'empty string' => ['', false];
		yield 'unknown string' => ['unknown', false];
		yield 'array' => [['enabled' => true], false];
	}
}
