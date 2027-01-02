<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy;

use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyAuthorizationService;
use OCA\Libresign\Service\Policy\PolicyManagementScopeService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\ExternalSignerIntegration\ExternalSignerIntegrationPolicy;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicyContextFactory;
use OCA\Libresign\Service\Policy\Runtime\PolicyRegistry;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCP\Group\ISubAdmin;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class PolicyManagementScopeServiceTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private IGroupManager&MockObject $groupManager;
	private IUserManager&MockObject $userManager;
	private ISubAdmin&MockObject $subAdmin;
	private PolicyService&MockObject $policyService;
	private PolicyManagementScopeService $service;
	private IUser&MockObject $currentUser;

	protected function setUp(): void {
		parent::setUp();

		$this->userSession = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->subAdmin = $this->createMock(ISubAdmin::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->currentUser = $this->createMock(IUser::class);
		$this->currentUser->method('getUID')->willReturn('current-user');
		$this->userSession->method('getUser')->willReturn($this->currentUser);

		$policyAuthorizationService = new PolicyAuthorizationService(
			$this->groupManager,
			$this->subAdmin,
			$this->policyService,
		);
		$this->service = new PolicyManagementScopeService(
			$this->userSession,
			$this->groupManager,
			$this->userManager,
			$this->subAdmin,
			$this->policyService,
			$policyAuthorizationService,
		);
	}

	public function testResolveVisibleRuleCountsForCurrentActorReturnsAllCountsForSystemAdmin(): void {
		$this->groupManager->expects($this->once())
			->method('isAdmin')
			->with('current-user')
			->willReturn(true);

		$this->policyService->expects($this->once())
			->method('getAllRuleCounts')
			->willReturn($counts = [
				'signature_flow' => ['groupCount' => 2, 'userCount' => 1, 'everyoneCount' => 0],
			]);

		$this->assertSame($counts, $this->service->resolveVisibleRuleCountsForCurrentActor());
	}

	public function testResolveVisibleRuleCountsForCurrentActorFiltersHiddenManagedGroupCountsForSubAdmin(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['board']);

		$managedGroup = $this->createMock(IGroup::class);
		$managedGroup->method('getGID')->willReturn('board');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$managedGroup]);

		$resolved = (new ResolvedPolicy())
			->setEffectiveValue('{"allowGroups":["board"],"denyGroups":[]}')
			->setEditableByCurrentActor(true);
		$this->policyService->method('resolveForUser')->willReturn($resolved);

		$this->policyService->expects($this->once())
			->method('getRuleCounts')
			->with(['board'], [])
			->willReturn([
				RequestSignGroupsPolicy::KEY => ['groupCount' => 3, 'userCount' => 0, 'everyoneCount' => 0],
				'signature_flow' => ['groupCount' => 1, 'userCount' => 2, 'everyoneCount' => 0],
			]);

		$this->policyService->expects($this->exactly(2))
			->method('shouldFilterVisibleGroupCountsForCurrentActor')
			->willReturnCallback(static fn (string $policyKey): bool => $policyKey === RequestSignGroupsPolicy::KEY);

		$this->policyService->expects($this->once())
			->method('countVisibleGroupPoliciesForTargets')
			->with(RequestSignGroupsPolicy::KEY, ['board'])
			->willReturn(1);

		$result = $this->service->resolveVisibleRuleCountsForCurrentActor();

		$this->assertSame(1, $result[RequestSignGroupsPolicy::KEY]['groupCount']);
		$this->assertSame(2, $result['signature_flow']['userCount']);
	}

	/**
	 * @param array<string, list<array{groupId: string, createdBySystemAdmin: bool}>> $groupRules
	 */
	#[DataProvider('compositeVisibleGroupCountScenarios')]
	public function testResolveVisibleRuleCountsForCurrentActorCountsCompositeChildRulesForSubAdmin(array $groupRules, int $expectedParentCount): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['finance', 'legal']);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $class): object => new $class());
		$registry = new PolicyRegistry($container, [ExpirationRulesPolicy::class]);

		$source = $this->createMock(PolicySource::class);
		$source->method('loadSystemPolicy')->willReturn(null);
		$allGroupIds = array_unique(array_column(array_merge(...array_values($groupRules)), 'groupId'));
		$source->method('loadRuleCounts')->with(['finance', 'legal'], [])->willReturn([
			ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => ['groupCount' => count($allGroupIds), 'userCount' => 0, 'everyoneCount' => 0],
		]);
		$source->method('listGroupPoliciesByKeyForTargets')->willReturnCallback(
			static fn (string $policyKey, array $groupIds): array => array_map(
				static fn (array $rule): array => [
					'targetId' => $rule['groupId'],
					'policy' => (new PolicyLayer())->setCreatedBySystemAdmin($rule['createdBySystemAdmin']),
				],
				$groupRules[$policyKey] ?? [],
			),
		);

		$policyService = new PolicyService(
			new PolicyContextFactory($this->userManager, $this->groupManager, $this->subAdmin, $this->userSession),
			$source,
			$registry,
			$this->createStub(IL10N::class),
			$this->createStub(IDBConnection::class),
		);
		$service = new PolicyManagementScopeService(
			$this->userSession,
			$this->groupManager,
			$this->userManager,
			$this->subAdmin,
			$policyService,
			new PolicyAuthorizationService($this->groupManager, $this->subAdmin, $policyService),
		);

		$result = $service->resolveVisibleRuleCountsForCurrentActor();

		$this->assertSame($expectedParentCount, $result[ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY]['groupCount']);
	}

	public static function compositeVisibleGroupCountScenarios(): array {
		$visible = static fn (string $groupId): array => ['groupId' => $groupId, 'createdBySystemAdmin' => false];
		$systemCreated = static fn (string $groupId): array => ['groupId' => $groupId, 'createdBySystemAdmin' => true];

		return [
			'parent and child in different groups' => [
				[
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => [$visible('finance')],
					ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => [$visible('legal')],
				],
				2,
			],
			'parent and child in the same group' => [
				[
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => [$visible('finance')],
					ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => [$visible('finance')],
				],
				1,
			],
			'child only' => [
				[
					ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => [$visible('legal')],
				],
				1,
			],
			'hidden system-created child rule' => [
				[
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => [$visible('finance')],
					ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => [$systemCreated('legal')],
				],
				1,
			],
		];
	}

	public function testCanCurrentActorManageGroupPolicyUsesDelegatedManageableGroupsForRequestSignPolicy(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$managedGroup = $this->createMock(IGroup::class);
		$managedGroup->method('getGID')->willReturn('board');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$managedGroup]);

		$resolved = (new ResolvedPolicy())
			->setEffectiveValue('{"allowGroups":["board"],"denyGroups":[]}')
			->setEditableByCurrentActor(true);
		$this->policyService->method('resolveForUser')->willReturn($resolved);

		$this->assertTrue(
			$this->service->canCurrentActorManageGroupPolicy('board', RequestSignGroupsPolicy::KEY),
		);
	}

	public function testCanCurrentActorManageScopedUserPolicyRequiresSharedManagedGroupAndPolicyDelegation(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$managedGroup = $this->createMock(IGroup::class);
		$managedGroup->method('getGID')->willReturn('board');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$managedGroup]);

		$targetUser = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('target-user')->willReturn($targetUser);
		$this->groupManager->method('getUserGroupIds')->with($targetUser)->willReturn(['board']);

		$this->policyService->expects($this->once())
			->method('canManageUserPolicyForUserId')
			->with('confetti', 'target-user')
			->willReturn(true);

		$this->assertTrue(
			$this->service->canCurrentActorManageScopedUserPolicy('target-user', 'confetti'),
		);
	}

	#[DataProvider('manageableGroupScopeScenarios')]
	public function testResolveCurrentActorManageableGroupIdsForPolicyForCommonActorScopes(bool $hasActor, ?bool $isAdmin, bool $isSubAdmin, ?array $userGroupIds, ?array $expected): void {
		$actor = $hasActor ? $this->createConfiguredMock(IUser::class, ['getUID' => 'current-user']) : null;
		$this->userSession->method('getUser')->willReturn($actor);

		if ($actor instanceof IUser) {
			$this->groupManager->method('isAdmin')->with('current-user')->willReturn($isAdmin ?? false);
			$this->subAdmin->method('isSubAdmin')->with($actor)->willReturn($isSubAdmin);
			if ($userGroupIds !== null) {
				$this->groupManager->method('getUserGroupIds')->with($actor)->willReturn($userGroupIds);
			}
		}

		$this->assertSame($expected, $this->service->resolveCurrentActorManageableGroupIdsForPolicy('signature_flow'));
	}

	public function testResolveCurrentActorManageableGroupIdsForRequestSignPolicyUsesDelegatedGroups(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$managedGroup = $this->createMock(IGroup::class);
		$managedGroup->method('getGID')->willReturn('board');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$managedGroup]);

		$resolved = (new ResolvedPolicy())
			->setEffectiveValue('{"allowGroups":["board"],"denyGroups":[]}')
			->setEditableByCurrentActor(true);
		$this->policyService->method('resolveForUser')->willReturn($resolved);

		$this->assertSame(
			['board'],
			$this->service->resolveCurrentActorManageableGroupIdsForPolicy(RequestSignGroupsPolicy::KEY),
		);
	}

	public function testCanCurrentActorManageGroupPolicyUsesAdministeredGroupsForExternalSignerIntegrationPolicy(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['group-b']);

		$groupA = $this->createMock(IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$groupA]);

		$this->assertTrue(
			$this->service->canCurrentActorManageGroupPolicy('group-a', ExternalSignerIntegrationPolicy::KEY),
		);
		$this->assertFalse(
			$this->service->canCurrentActorManageGroupPolicy('group-b', ExternalSignerIntegrationPolicy::KEY),
		);
	}

	/** @param list<string> $memberGroupIds */
	#[DataProvider('provideMemberGroupsOfSubAdmin')]
	public function testVisibleRuleCountsForExternalSignerIntegrationPolicyFollowAdministeredGroups(array $memberGroupIds, int $rulesInMemberGroups): void {
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->willReturn($memberGroupIds);

		$administeredGroup = $this->createMock(IGroup::class);
		$administeredGroup->method('getGID')->willReturn('administered');
		$this->subAdmin->method('getSubAdminsGroups')->willReturn([$administeredGroup]);

		$this->policyService->method('getRuleCounts')->willReturn([
			ExternalSignerIntegrationPolicy::KEY => ['groupCount' => $rulesInMemberGroups, 'userCount' => 0, 'everyoneCount' => 0],
		]);
		$this->policyService->method('countVisibleGroupPoliciesForTargets')
			->willReturnCallback(static fn (string $policyKey, array $groupIds): int => $groupIds === ['administered'] ? 1 : 0);

		$counts = $this->service->resolveVisibleRuleCountsForCurrentActor();

		$this->assertSame(1, $counts[ExternalSignerIntegrationPolicy::KEY]['groupCount']);
	}

	/** @return iterable<string, array{0: list<string>, 1: int}> */
	public static function provideMemberGroupsOfSubAdmin(): iterable {
		yield 'no group membership' => [[], 0];
		yield 'member of a group without rule' => [['member'], 0];
		yield 'member of groups with rules' => [['member', 'other'], 2];
	}

	public function testResolveCurrentActorManageableGroupIdsForExternalSignerIntegrationPolicyPreservesExactNonBlankAdministeredGroupIds(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['group-b', 'group-c']);

		$groupAWithLeadingSpace = $this->createMock(IGroup::class);
		$groupAWithLeadingSpace->method('getGID')->willReturn(' group-a');
		$emptyGroup = $this->createMock(IGroup::class);
		$emptyGroup->method('getGID')->willReturn('   ');
		$groupA = $this->createMock(IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');
		$groupADuplicate = $this->createMock(IGroup::class);
		$groupADuplicate->method('getGID')->willReturn('group-a');
		$this->subAdmin->method('getSubAdminsGroups')
			->with($this->currentUser)
			->willReturn([$groupAWithLeadingSpace, $emptyGroup, $groupA, $groupADuplicate]);

		$this->assertSame(
			[' group-a', 'group-a'],
			$this->service->resolveCurrentActorManageableGroupIdsForPolicy(ExternalSignerIntegrationPolicy::KEY),
		);
	}

	public function testResolveCurrentActorManageableGroupIdsForExternalSignerIntegrationPolicyDeniesMemberOnlySubAdmin(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['group-b']);
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([]);

		$this->assertSame(
			[],
			$this->service->resolveCurrentActorManageableGroupIdsForPolicy(ExternalSignerIntegrationPolicy::KEY),
		);
		$this->assertFalse(
			$this->service->canCurrentActorManageGroupPolicy('group-b', ExternalSignerIntegrationPolicy::KEY),
		);
	}

	public function testCanCurrentActorManageScopedUserPolicyForExternalSignerIntegrationDeniesGrantToOtherUserOutsideManagedGroups(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$groupA = $this->createMock(IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$groupA]);

		$targetUser = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('target-user')->willReturn($targetUser);
		$this->groupManager->method('getUserGroupIds')->with($targetUser)->willReturn(['group-a', 'group-b']);

		$this->policyService->expects($this->once())
			->method('canManageUserPolicyForUserId')
			->with(ExternalSignerIntegrationPolicy::KEY, 'target-user', ['group-a'])
			->willReturn(false);

		$this->assertFalse(
			$this->service->canCurrentActorManageScopedUserPolicy('target-user', ExternalSignerIntegrationPolicy::KEY),
		);
	}

	public function testCanCurrentActorManageScopedUserPolicyForExternalSignerIntegrationDeniesGrantToSelfOutsideManagedGroups(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$groupA = $this->createMock(IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$groupA]);

		$this->userManager->method('get')->with('current-user')->willReturn($this->currentUser);
		$this->groupManager->method('getUserGroupIds')->with($this->currentUser)->willReturn(['group-b']);

		$this->policyService->expects($this->never())->method('canManageUserPolicyForUserId');

		$this->assertFalse(
			$this->service->canCurrentActorManageScopedUserPolicy('current-user', ExternalSignerIntegrationPolicy::KEY),
		);
	}

	public function testCanCurrentActorManageScopedUserPolicyForExternalSignerIntegrationAllowsSharedManagedGroupDelegation(): void {
		$this->groupManager->method('isAdmin')->with('current-user')->willReturn(false);
		$this->subAdmin->method('isSubAdmin')->with($this->currentUser)->willReturn(true);

		$groupA = $this->createMock(IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');
		$this->subAdmin->method('getSubAdminsGroups')->with($this->currentUser)->willReturn([$groupA]);

		$targetUser = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('target-user')->willReturn($targetUser);
		$this->groupManager->method('getUserGroupIds')->with($targetUser)->willReturn(['group-a', 'group-b']);

		$this->policyService->expects($this->once())
			->method('canManageUserPolicyForUserId')
			->with(ExternalSignerIntegrationPolicy::KEY, 'target-user', ['group-a'])
			->willReturn(true);

		$this->assertTrue(
			$this->service->canCurrentActorManageScopedUserPolicy('target-user', ExternalSignerIntegrationPolicy::KEY),
		);
	}

	public static function manageableGroupScopeScenarios(): array {
		return [
			'no actor' => [
				'hasActor' => false,
				'isAdmin' => null,
				'isSubAdmin' => false,
				'userGroupIds' => null,
				'expected' => [],
			],
			'system admin manages all groups' => [
				'hasActor' => true,
				'isAdmin' => true,
				'isSubAdmin' => false,
				'userGroupIds' => null,
				'expected' => null,
			],
			'regular user manages none' => [
				'hasActor' => true,
				'isAdmin' => false,
				'isSubAdmin' => false,
				'userGroupIds' => null,
				'expected' => [],
			],
			'subadmin manages own groups for standard policies' => [
				'hasActor' => true,
				'isAdmin' => false,
				'isSubAdmin' => true,
				'userGroupIds' => ['board', 'finance'],
				'expected' => ['board', 'finance'],
			],
		];
	}
}
