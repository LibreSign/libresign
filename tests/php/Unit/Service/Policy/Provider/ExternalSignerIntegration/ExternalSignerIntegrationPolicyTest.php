<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\ExternalSignerIntegration;

use OCA\Libresign\Service\Policy\Contract\IPolicySource;
use OCA\Libresign\Service\Policy\ExternalSignerIntegrationAuthorizationService;
use OCA\Libresign\Service\Policy\Model\ActorRole;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSignerIntegration\ExternalSignerIntegrationPolicy;
use OCA\Libresign\Service\Policy\Runtime\DefaultPolicyResolver;
use OCA\Libresign\Service\Policy\Runtime\PolicyRegistry;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class ExternalSignerIntegrationPolicyTest extends TestCase {
	public function testProviderBuildsExternalSignerIntegrationDefinition(): void {
		$provider = new ExternalSignerIntegrationPolicy();

		$this->assertSame(['external_signer_integration'], $provider->keys());
		$this->assertSame(ExternalSignerIntegrationPolicy::KEY, ExternalSignerIntegrationPolicy::SYSTEM_APP_CONFIG_KEY);

		$definition = $provider->get(ExternalSignerIntegrationPolicy::KEY);

		$this->assertSame(ExternalSignerIntegrationPolicy::KEY, $definition->key());
		$this->assertSame(ExternalSignerIntegrationPolicy::SYSTEM_APP_CONFIG_KEY, $definition->getAppConfigKey());
		$this->assertFalse($definition->defaultSystemValue());
		$this->assertSame([false, true], $definition->allowedValues(new PolicyContext()));
		$this->assertFalse($definition->supportsUserPreference());
		$this->assertFalse($definition->supportsRequestOverride());
		$this->assertSame(PolicySpec::LIFECYCLE_RUNTIME, $definition->requestLifecycle());
		$this->assertSame([
			PolicySpec::SCOPE_SYSTEM,
			PolicySpec::SCOPE_GROUP,
			PolicySpec::SCOPE_USER,
		], $definition->supportedScopes());
		$this->assertTrue($definition->supportsGroupAdminDelegation());
	}

	public function testProviderIsRegisteredInPolicyProvidersRegistry(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())
			->method('get')
			->with(ExternalSignerIntegrationPolicy::class)
			->willReturn(new ExternalSignerIntegrationPolicy());

		$registry = new PolicyRegistry($container);
		$definition = $registry->get(ExternalSignerIntegrationPolicy::KEY);

		$this->assertSame(ExternalSignerIntegrationPolicy::KEY, $definition->key());
		$this->assertContains(ExternalSignerIntegrationPolicy::KEY, $registry->getAllPolicyKeys());
	}

	public function testProviderRejectsUnknownKey(): void {
		$this->expectException(\InvalidArgumentException::class);

		(new ExternalSignerIntegrationPolicy())->get('unknown_policy');
	}

	#[DataProvider('provideBooleanNormalizationCases')]
	public function testProviderNormalizesBooleanInputs(mixed $rawValue, bool $expected): void {
		$definition = (new ExternalSignerIntegrationPolicy())->get(ExternalSignerIntegrationPolicy::KEY);

		$this->assertSame($expected, $definition->normalizeValue($rawValue));
	}

	/** @return iterable<string, array{0: mixed, 1: bool}> */
	public static function provideBooleanNormalizationCases(): iterable {
		yield 'bool true' => [true, true];
		yield 'int 1' => [1, true];
		yield 'string 1' => ['1', true];
		yield 'string true' => ['true', true];
		yield 'string on' => ['on', true];
		yield 'bool false' => [false, false];
		yield 'int 0' => [0, false];
		yield 'string 0' => ['0', false];
		yield 'string false' => ['false', false];
		yield 'empty string' => ['', false];
		yield 'null' => [null, false];
		yield 'invalid string' => ['unexpected-value', false];
	}

	#[DataProvider('provideInvalidBooleanValues')]
	public function testProviderRejectsNonBooleanValuesDuringValidation(mixed $invalidValue): void {
		$definition = (new ExternalSignerIntegrationPolicy())->get(ExternalSignerIntegrationPolicy::KEY);

		$this->expectException(\InvalidArgumentException::class);
		$definition->validateValue($invalidValue, new PolicyContext());
	}

	/** @return iterable<string, array{0: mixed}> */
	public static function provideInvalidBooleanValues(): iterable {
		yield 'string true' => ['true'];
		yield 'int 1' => [1];
		yield 'null' => [null];
		yield 'array' => [['enabled' => true]];
	}

	#[DataProvider('provideCanCurrentActorManageGroupPolicyCases')]
	public function testCanCurrentActorManageGroupPolicyWithDataProvider(
		ActorRole $actorRole,
		?PolicyLayer $systemPolicy,
		array $groupLayers,
		bool $expected,
	): void {
		$definition = (new ExternalSignerIntegrationPolicy())->get(ExternalSignerIntegrationPolicy::KEY);
		$context = (new PolicyContext())->setActorRole($actorRole);

		$this->assertSame(
			$expected,
			$definition->canCurrentActorManageGroupPolicy($context, $systemPolicy, $groupLayers),
		);
	}

	/** @return iterable<string, array{0: ActorRole, 1: ?PolicyLayer, 2: list<PolicyLayer>, 3: bool}> */
	public static function provideCanCurrentActorManageGroupPolicyCases(): iterable {
		yield 'system admin can always manage group policy' => [
			ActorRole::systemAdmin(),
			null,
			[],
			true,
		];

		yield 'regular user cannot manage group policy' => [
			ActorRole::regularUser(),
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			[],
			false,
		];

		yield 'out-of-scope group admin with zero manageable groups cannot manage group policy' => [
			ActorRole::groupAdmin(0),
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			[],
			false,
		];

		yield 'group admin with explicit global delegation can manage group policy' => [
			ActorRole::groupAdmin(1),
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			[],
			true,
		];

		yield 'group admin with system-created group seed can manage group policy' => [
			ActorRole::groupAdmin(1),
			null,
			[
				self::buildPolicyLayer(
					scope: 'group',
					allowChildOverride: true,
					visibleToChild: true,
					value: true,
					createdBySystemAdmin: true,
				),
			],
			true,
		];

		yield 'group admin with delegated overlay lineage can manage group policy' => [
			ActorRole::groupAdmin(1),
			null,
			[
				self::buildPolicyLayer(
					scope: 'group',
					allowChildOverride: false,
					visibleToChild: true,
					value: true,
					delegatedFromSystemCreatedSeed: true,
				),
			],
			true,
		];

		yield 'group admin without global delegation or overridable seed cannot manage group policy' => [
			ActorRole::groupAdmin(1),
			self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false),
			[
				self::buildPolicyLayer(
					scope: 'group',
					allowChildOverride: false,
					visibleToChild: true,
					value: true,
					createdBySystemAdmin: true,
				),
			],
			false,
		];
	}

	#[DataProvider('provideCanCurrentActorEditSystemCreatedGroupPolicyCases')]
	public function testCanCurrentActorEditSystemCreatedGroupPolicyWithDataProvider(
		ActorRole $actorRole,
		?PolicyLayer $systemPolicy,
		PolicyLayer $existingPolicy,
		bool $expected,
	): void {
		$definition = (new ExternalSignerIntegrationPolicy())->get(ExternalSignerIntegrationPolicy::KEY);
		$context = (new PolicyContext())->setActorRole($actorRole);

		$this->assertSame(
			$expected,
			$definition->canCurrentActorEditSystemCreatedGroupPolicy($context, $systemPolicy, $existingPolicy),
		);
	}

	/** @return iterable<string, array{0: ActorRole, 1: ?PolicyLayer, 2: PolicyLayer, 3: bool}> */
	public static function provideCanCurrentActorEditSystemCreatedGroupPolicyCases(): iterable {
		yield 'system admin can edit any group seed' => [
			ActorRole::systemAdmin(),
			null,
			self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: false, value: true),
			true,
		];

		yield 'group admin can edit visible overridable system-created seed' => [
			ActorRole::groupAdmin(1),
			null,
			self::buildPolicyLayer(
				scope: 'group',
				allowChildOverride: true,
				visibleToChild: true,
				value: true,
				createdBySystemAdmin: true,
			),
			true,
		];

		yield 'group admin can edit seed when explicit global delegation exists' => [
			ActorRole::groupAdmin(1),
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: true),
			true,
		];

		yield 'group admin cannot edit non-system-created seed without explicit global delegation' => [
			ActorRole::groupAdmin(1),
			null,
			self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: true),
			false,
		];

		yield 'group admin cannot edit invisible system-created seed' => [
			ActorRole::groupAdmin(1),
			null,
			self::buildPolicyLayer(
				scope: 'group',
				allowChildOverride: true,
				visibleToChild: false,
				value: true,
				createdBySystemAdmin: true,
			),
			false,
		];

		yield 'group admin cannot edit locked system-created seed' => [
			ActorRole::groupAdmin(1),
			null,
			self::buildPolicyLayer(
				scope: 'group',
				allowChildOverride: false,
				visibleToChild: true,
				value: true,
				createdBySystemAdmin: true,
			),
			false,
		];

		yield 'group admin cannot edit system-created seed with null value' => [
			ActorRole::groupAdmin(1),
			null,
			self::buildPolicyLayer(
				scope: 'group',
				allowChildOverride: true,
				visibleToChild: true,
				value: null,
				createdBySystemAdmin: true,
			),
			false,
		];

		yield 'regular user cannot edit system-created seed' => [
			ActorRole::regularUser(),
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: true),
			self::buildPolicyLayer(
				scope: 'group',
				allowChildOverride: true,
				visibleToChild: true,
				value: true,
				createdBySystemAdmin: true,
			),
			false,
		];
	}

	public function testResolvesDefaultDenialWhenNoExplicitRulesExist(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertFalse($resolved->getEffectiveValue());
		$this->assertSame('system', $resolved->getSourceScope());
		$this->assertFalse($resolved->canSaveAsUserDefault());
		$this->assertFalse($resolved->canUseAsRequestOverride());
		$this->assertFalse($resolved->isEditableByCurrentActor());
	}

	public function testResolvesSystemAuthorizationAndLocksLowerLayersWhenChildOverrideDisallowed(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(
			scope: 'global',
			allowChildOverride: false,
			visibleToChild: true,
			value: true,
			allowedValues: [true],
		);
		$source->groupLayers = [
			self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: false, allowedValues: [false]),
		];
		$source->userPolicy = self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: false);

		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertTrue($resolved->getEffectiveValue());
		$this->assertSame('global', $resolved->getSourceScope());
	}

	public function testResolvesGroupAuthorizationWhenSystemAllowsChildOverride(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
		$source->groupLayers = [
			self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: true, allowedValues: [true]),
		];

		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertTrue($resolved->getEffectiveValue());
		$this->assertSame('group', $resolved->getSourceScope());
	}

	public function testResolvesIndividualAuthorizationWhenHigherLayersAllowChildOverride(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false);
		$source->userPolicy = self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true);

		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertTrue($resolved->getEffectiveValue());
		$this->assertSame('user_policy', $resolved->getSourceScope());
	}

	public function testLockedGroupDenialBlocksIndividualUserAuthorization(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
		$source->groupLayers = [
			self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: false, allowedValues: [false]),
		];
		$source->userPolicy = self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true);

		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertFalse($resolved->getEffectiveValue());
		$this->assertSame('group', $resolved->getSourceScope());
	}

	#[DataProvider('provideConflictingGroupRuleCases')]
	public function testDenialWinsBetweenConflictingGroupRulesInAnyOrder(array $groupLayers, bool $expectedAuthorized): void {
		foreach ([$groupLayers, array_reverse($groupLayers)] as $layers) {
			$source = new InMemoryExternalSignerPolicySource();
			$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
			$source->groupLayers = $layers;

			$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

			$this->assertSame($expectedAuthorized, $resolved->getEffectiveValue());
			$this->assertSame('group', $resolved->getSourceScope());
		}
	}

	/** @return iterable<string, array{0: list<PolicyLayer>, 1: bool}> */
	public static function provideConflictingGroupRuleCases(): iterable {
		foreach ([true, false] as $isAllowOverridable) {
			foreach ([true, false] as $isDenyOverridable) {
				$name = sprintf(
					'%s allow and %s deny',
					$isAllowOverridable ? 'overridable' : 'locked',
					$isDenyOverridable ? 'overridable' : 'locked',
				);
				yield $name => [[self::groupRule(true, $isAllowOverridable), self::groupRule(false, $isDenyOverridable)], false];
			}
		}

		yield 'one deny among several allows' => [[self::groupRule(true, true), self::groupRule(false, true), self::groupRule(true, false)], false];
		yield 'no deny' => [[self::groupRule(true, true), self::groupRule(true, false)], true];
	}

	#[DataProvider('provideAssignedUserGrantOverConflictingGroupsCases')]
	public function testAssignedUserGrantNeedsEveryGroupRuleToAllowOverrides(array $groupLayers, bool $expectedAuthorized): void {
		foreach ([$groupLayers, array_reverse($groupLayers)] as $layers) {
			$source = new InMemoryExternalSignerPolicySource();
			$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
			$source->groupLayers = $layers;
			$source->userPolicy = self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true);

			$this->assertSame(
				$expectedAuthorized,
				$this->resolveForContext($source, PolicyContext::fromUserId('alice'))->getEffectiveValue(),
			);
		}
	}

	/** @return iterable<string, array{0: list<PolicyLayer>, 1: bool}> */
	public static function provideAssignedUserGrantOverConflictingGroupsCases(): iterable {
		yield 'every rule is overridable' => [[self::groupRule(true, true), self::groupRule(false, true)], true];
		yield 'the deny is locked' => [[self::groupRule(true, true), self::groupRule(false, false)], false];
	}

	private static function groupRule(bool $value, bool $allowChildOverride): PolicyLayer {
		return self::buildPolicyLayer(
			scope: 'group',
			allowChildOverride: $allowChildOverride,
			visibleToChild: true,
			value: $value,
			allowedValues: $allowChildOverride ? [] : [$value],
		);
	}

	public function testDelegatedGroupAdminReceivesEditableAndDescendantCreationCapabilitiesWithoutUserOverride(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);

		$resolved = $this->resolveForContext(
			$source,
			PolicyContext::fromUserId('group-admin')->setActorRole(ActorRole::groupAdmin(1)),
		);

		$this->assertTrue($resolved->isEditableByCurrentActor());
		$this->assertTrue($resolved->getMeta()['canCreateDescendantRules'] ?? false);
		$this->assertFalse($resolved->canSaveAsUserDefault());
		$this->assertFalse($resolved->canUseAsRequestOverride());
	}

	public function testPrivilegeEscalationBlocksRegularUserFromEditingOrCreatingRulesEvenWhenDelegated(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);

		$resolved = $this->resolveForContext(
			$source,
			PolicyContext::fromUserId('regular-user')->setActorRole(ActorRole::regularUser()),
		);

		$this->assertFalse($resolved->getEffectiveValue());
		$this->assertFalse($resolved->isEditableByCurrentActor());
		$this->assertFalse($resolved->getMeta()['canCreateDescendantRules'] ?? false);
		$this->assertFalse($resolved->canSaveAsUserDefault());
		$this->assertFalse($resolved->canUseAsRequestOverride());
	}

	public function testPrivilegeEscalationRejectsAndClearsPersonalUserPreference(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
		$source->userPreference = (new PolicyLayer())
			->setScope('user')
			->setValue(true);

		$resolved = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));

		$this->assertFalse($resolved->getEffectiveValue());
		$this->assertSame('global', $resolved->getSourceScope());
		$this->assertTrue($resolved->wasPreferenceCleared());
		$this->assertTrue($source->userPreferenceCleared);
		$this->assertFalse($resolved->canSaveAsUserDefault());
	}

	#[DataProvider('provideRequestOverrideAttemptCases')]
	public function testPrivilegeEscalationIgnoresSubmittedAndStoredRequestOverrides(PolicyContext $context): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);
		$source->requestOverride = (new PolicyLayer())
			->setScope('request')
			->setValue(true);

		$resolved = $this->resolveForContext($source, $context);

		$this->assertFalse($resolved->getEffectiveValue());
		$this->assertSame('global', $resolved->getSourceScope());
		$this->assertSame('global', $resolved->getBlockedBy());
		$this->assertFalse($resolved->canUseAsRequestOverride());
	}

	/** @return iterable<string, array{0: PolicyContext}> */
	public static function provideRequestOverrideAttemptCases(): iterable {
		yield 'submitted request override by system admin' => [
			PolicyContext::fromUserId('admin')
				->setActorRole(ActorRole::systemAdmin())
				->setRequestOverrides([ExternalSignerIntegrationPolicy::KEY => true]),
		];

		yield 'stored request override replay' => [
			PolicyContext::fromUserId('alice')
				->setStoredRequestOverrides([ExternalSignerIntegrationPolicy::KEY => true]),
		];
	}

	public function testPrivilegeEscalationBlocksOutOfScopeGroupAdmin(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false);

		$zeroScopeResolved = $this->resolveForContext(
			$source,
			PolicyContext::fromUserId('out-of-scope-admin')->setActorRole(ActorRole::groupAdmin(0)),
		);

		$this->assertFalse($zeroScopeResolved->isEditableByCurrentActor());
		$this->assertFalse($zeroScopeResolved->getMeta()['canCreateDescendantRules'] ?? false);

		$undelegatedSource = new InMemoryExternalSignerPolicySource();
		$undelegatedSource->systemLayer = self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false);

		$undelegatedResolved = $this->resolveForContext(
			$undelegatedSource,
			PolicyContext::fromUserId('group-admin')->setActorRole(ActorRole::groupAdmin(1)),
		);

		$this->assertFalse($undelegatedResolved->isEditableByCurrentActor());
		$this->assertFalse($undelegatedResolved->getMeta()['canCreateDescendantRules'] ?? false);
	}

	public function testRevocationAcrossSystemGroupAndUserLayersRestoresDenial(): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: true);
		$source->groupLayers = [
			self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: true),
		];
		$source->userPolicy = self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true);

		$this->assertTrue($this->resolveForContext($source, PolicyContext::fromUserId('alice'))->getEffectiveValue());

		// System revokes and locks denial regardless of remaining group/user layers.
		$source->systemLayer = self::buildPolicyLayer(
			scope: 'global',
			allowChildOverride: false,
			visibleToChild: true,
			value: false,
			allowedValues: [false],
		);
		$revokedBySystem = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));
		$this->assertFalse($revokedBySystem->getEffectiveValue());
		$this->assertSame('global', $revokedBySystem->getSourceScope());

		// Re-open system to default denial, clear group & user layers -> returns to default denial.
		$source->systemLayer = self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false);
		$source->groupLayers = [];
		$source->userPolicy = null;

		$revertedToDefault = $this->resolveForContext($source, PolicyContext::fromUserId('alice'));
		$this->assertFalse($revertedToDefault->getEffectiveValue());
		$this->assertSame('system', $revertedToDefault->getSourceScope());
	}

	#[DataProvider('provideGlobalAndTargetedGrantAuthorizationCases')]
	public function testAuthorizationRequiresTargetedGroupOrAssignedUserGrant(
		?PolicyLayer $systemLayer,
		array $groupLayers,
		?PolicyLayer $userPolicy,
		bool $expectedAuthorized,
	): void {
		$source = new InMemoryExternalSignerPolicySource();
		$source->systemLayer = $systemLayer;
		$source->groupLayers = $groupLayers;
		$source->userPolicy = $userPolicy;

		$this->assertSame(
			$expectedAuthorized,
			$this->isUserAuthorizedWithSource($source, PolicyContext::fromUserId('alice')),
		);
	}

	/**
	 * @return iterable<string, array{0: ?PolicyLayer, 1: list<PolicyLayer>, 2: ?PolicyLayer, 3: bool}>
	 */
	public static function provideGlobalAndTargetedGrantAuthorizationCases(): iterable {
		yield 'locked global true without targeted grant does not authorize' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: false, visibleToChild: true, value: true, allowedValues: [true]),
			[],
			null,
			false,
		];

		yield 'overridable global true without targeted grant does not authorize' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: true),
			[],
			null,
			false,
		];

		yield 'locked global true does not allow group or user rules to authorize' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: false, visibleToChild: true, value: true, allowedValues: [true]),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: true)],
			self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true),
			false,
		];

		yield 'group grant authorizes when system delegates' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: true, allowedValues: [true])],
			null,
			true,
		];

		yield 'system-created group rule authorizes' => [
			self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: true, createdBySystemAdmin: true)],
			null,
			true,
		];

		yield 'assigned user grant authorizes' => [
			self::buildPolicyLayer(scope: 'system', allowChildOverride: true, visibleToChild: true, value: false),
			[],
			self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true),
			true,
		];

		yield 'system-created assigned user rule authorizes' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: false),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: true, visibleToChild: true, value: false)],
			self::buildPolicyLayer(scope: 'user_policy', allowChildOverride: false, visibleToChild: true, value: true, createdBySystemAdmin: true),
			true,
		];

		yield 'overridable global true with explicit group true authorizes' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: true),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: true)],
			null,
			true,
		];

		yield 'overridable global true with explicit group denial does not authorize' => [
			self::buildPolicyLayer(scope: 'global', allowChildOverride: true, visibleToChild: true, value: true),
			[self::buildPolicyLayer(scope: 'group', allowChildOverride: false, visibleToChild: true, value: false)],
			null,
			false,
		];
	}

	private function isUserAuthorizedWithSource(InMemoryExternalSignerPolicySource $source, PolicyContext $context): bool {
		$resolved = $this->resolveForContext($source, $context);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($context->getUserId() ?? 'alice');

		$policyService = $this->createMock(PolicyService::class);
		$policyService->expects($this->once())
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn($resolved);

		return (new ExternalSignerIntegrationAuthorizationService($policyService))->isUserAuthorized($user);
	}

	private function resolveForContext(InMemoryExternalSignerPolicySource $source, PolicyContext $context): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy {
		$definition = (new ExternalSignerIntegrationPolicy())->get(ExternalSignerIntegrationPolicy::KEY);

		return (new DefaultPolicyResolver($source))->resolve($definition, $context);
	}

	/**
	 * @param list<mixed> $allowedValues
	 */
	private static function buildPolicyLayer(
		string $scope,
		bool $allowChildOverride,
		bool $visibleToChild,
		mixed $value,
		bool $createdBySystemAdmin = false,
		bool $delegatedFromSystemCreatedSeed = false,
		array $allowedValues = [],
	): PolicyLayer {
		return (new PolicyLayer())
			->setScope($scope)
			->setAllowChildOverride($allowChildOverride)
			->setVisibleToChild($visibleToChild)
			->setValue($value)
			->setCreatedBySystemAdmin($createdBySystemAdmin)
			->setDelegatedFromSystemCreatedSeed($delegatedFromSystemCreatedSeed)
			->setAllowedValues($allowedValues);
	}
}

final class InMemoryExternalSignerPolicySource implements IPolicySource {
	public ?PolicyLayer $systemLayer = null;
	/** @var list<PolicyLayer> */
	public array $groupLayers = [];
	public ?PolicyLayer $userPolicy = null;
	public ?PolicyLayer $userPreference = null;
	public ?PolicyLayer $requestOverride = null;
	public bool $userPreferenceCleared = false;

	#[\Override]
	public function loadSystemPolicy(string $policyKey): ?PolicyLayer {
		return $this->systemLayer;
	}

	/** @return list<PolicyLayer> */
	#[\Override]
	public function loadGroupPolicies(string $policyKey, PolicyContext $context): array {
		return $this->groupLayers;
	}

	#[\Override]
	public function loadGroupPolicyConfig(string $policyKey, string $groupId): ?PolicyLayer {
		return $this->groupLayers[0] ?? null;
	}

	/** @return list<array{targetId: string, policy: PolicyLayer}> */
	#[\Override]
	public function listGroupPoliciesByKey(string $policyKey): array {
		return [];
	}

	/**
	 * @param list<string> $groupIds
	 * @return list<array{targetId: string, policy: PolicyLayer}>
	 */
	#[\Override]
	public function listGroupPoliciesByKeyForTargets(string $policyKey, array $groupIds): array {
		return [];
	}

	/** @return list<PolicyLayer> */
	#[\Override]
	public function loadCirclePolicies(string $policyKey, PolicyContext $context): array {
		return [];
	}

	#[\Override]
	public function loadUserPolicy(string $policyKey, PolicyContext $context): ?PolicyLayer {
		return $this->userPolicy;
	}

	#[\Override]
	public function loadUserPolicyConfig(string $policyKey, string $userId): ?PolicyLayer {
		return $this->userPolicy;
	}

	/** @return list<array{targetId: string, policy: PolicyLayer}> */
	#[\Override]
	public function listUserPoliciesByKey(string $policyKey): array {
		return [];
	}

	#[\Override]
	public function loadUserPreference(string $policyKey, PolicyContext $context): ?PolicyLayer {
		return $this->userPreference;
	}

	#[\Override]
	public function loadRequestOverride(string $policyKey, PolicyContext $context): ?PolicyLayer {
		return $this->requestOverride;
	}

	/**
	 * @param list<string> $policyKeys
	 * @return array<string, list<PolicyLayer>>
	 */
	#[\Override]
	public function loadAllGroupPolicies(array $policyKeys, PolicyContext $context): array {
		return array_fill_keys($policyKeys, $this->groupLayers);
	}

	/**
	 * @param list<string> $policyKeys
	 * @return array<string, PolicyLayer>
	 */
	#[\Override]
	public function loadAllUserPolicies(array $policyKeys, PolicyContext $context): array {
		return $this->userPolicy instanceof \OCA\Libresign\Service\Policy\Model\PolicyLayer ? array_fill_keys($policyKeys, $this->userPolicy) : [];
	}

	/**
	 * @param list<string> $policyKeys
	 * @return array<string, PolicyLayer>
	 */
	#[\Override]
	public function loadAllUserPreferences(array $policyKeys, PolicyContext $context): array {
		return $this->userPreference instanceof \OCA\Libresign\Service\Policy\Model\PolicyLayer ? array_fill_keys($policyKeys, $this->userPreference) : [];
	}

	#[\Override]
	public function saveSystemPolicy(string $policyKey, mixed $value, bool $allowChildOverride = false): void {
	}

	#[\Override]
	public function clearSystemPolicy(string $policyKey): void {
	}

	#[\Override]
	public function saveGroupPolicy(string $policyKey, string $groupId, mixed $value, bool $allowChildOverride, bool $createdBySystemAdmin = false, ?PolicyContext $context = null): void {
	}

	#[\Override]
	public function clearGroupPolicy(string $policyKey, string $groupId, bool $preserveSystemCreatedBase = false): void {
	}

	#[\Override]
	public function saveUserPreference(string $policyKey, PolicyContext $context, mixed $value): void {
	}

	#[\Override]
	public function saveUserPolicy(string $policyKey, PolicyContext $context, mixed $value, bool $allowChildOverride): void {
	}

	#[\Override]
	public function clearUserPreference(string $policyKey, PolicyContext $context): void {
		$this->userPreferenceCleared = true;
	}

	#[\Override]
	public function clearUserPolicy(string $policyKey, PolicyContext $context): void {
	}
}
