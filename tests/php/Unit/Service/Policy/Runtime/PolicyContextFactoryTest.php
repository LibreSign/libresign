<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Runtime;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\Model\ActiveGroupScope;
use OCA\Libresign\Service\Policy\Runtime\PolicyContextFactory;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PolicyContextFactoryTest extends TestCase {
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private ISubAdmin&MockObject $subAdmin;
	private IUserSession&MockObject $userSession;

	protected function setUp(): void {
		parent::setUp();
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->subAdmin = $this->createMock(ISubAdmin::class);
		$this->userSession = $this->createMock(IUserSession::class);
	}

	public function testForCurrentUserUsesSessionUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('john');

		$this->userSession->expects($this->once())->method('getUser')->willReturn($user);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn(['finance']);
		$this->groupManager->expects($this->once())->method('isAdmin')->with('john')->willReturn(false);
		$this->subAdmin->expects($this->once())->method('isSubAdmin')->with($user)->willReturn(true);

		$factory = $this->getFactory();
		$context = $factory->forCurrentUser(['signature_flow' => 'parallel'], ['type' => 'group', 'id' => 'finance']);

		$this->assertSame('john', $context->getUserId());
		$this->assertSame(['finance'], $context->getGroups());
		$this->assertSame(['signature_flow' => 'parallel'], $context->getRequestOverrides());
		$scope = $context->getActiveGroupScope();
		$this->assertInstanceOf(ActiveGroupScope::class, $scope);
		$this->assertSame('finance', $scope->groupId);
		$role = $context->getActorRole();
		$this->assertFalse($role->canManageSystemPolicies);
		$this->assertTrue($role->canManageGroupPolicies);
		$this->assertSame(1, $role->manageableGroupCount);
	}

	public function testForCurrentUserDoesNotGrantGroupPolicyCapabilityToRegularGroupMember(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('john');

		$this->userSession->expects($this->once())->method('getUser')->willReturn($user);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn(['finance', 'staff']);
		$this->groupManager->expects($this->once())->method('isAdmin')->with('john')->willReturn(false);
		$this->subAdmin->expects($this->once())->method('isSubAdmin')->with($user)->willReturn(false);

		$factory = $this->getFactory();
		$context = $factory->forCurrentUser();

		$role = $context->getActorRole();
		$this->assertFalse($role->canManageSystemPolicies);
		$this->assertFalse($role->canManageGroupPolicies);
		$this->assertSame(0, $role->manageableGroupCount);
	}

	public function testForCurrentUserHasNoGroupPolicyCapabilityWhenActorHasNoGroups(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('solo');

		$this->userSession->expects($this->once())->method('getUser')->willReturn($user);
		$this->groupManager->expects($this->once())->method('isAdmin')->with('solo')->willReturn(false);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn([]);
		$this->subAdmin->expects($this->once())->method('isSubAdmin')->with($user)->willReturn(false);

		$factory = $this->getFactory();
		$context = $factory->forCurrentUser();

		$role = $context->getActorRole();
		$this->assertFalse($role->canManageSystemPolicies);
		$this->assertFalse($role->canManageGroupPolicies);
		$this->assertSame(0, $role->manageableGroupCount);
	}

	public function testForCurrentUserGrantsGroupPolicyCapabilityToSubAdminWithAdministeredGroupsWithoutMembership(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('subadmin');

		$groupA = $this->createMock(\OCP\IGroup::class);
		$groupA->method('getGID')->willReturn('group-a');

		$this->userSession->expects($this->once())->method('getUser')->willReturn($user);
		$this->groupManager->expects($this->once())->method('isAdmin')->with('subadmin')->willReturn(false);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn([]);
		$this->subAdmin->expects($this->once())->method('isSubAdmin')->with($user)->willReturn(true);
		$this->subAdmin->expects($this->once())->method('getSubAdminsGroups')->with($user)->willReturn([$groupA]);

		$factory = $this->getFactory();
		$context = $factory->forCurrentUser();

		$role = $context->getActorRole();
		$this->assertFalse($role->canManageSystemPolicies);
		$this->assertTrue($role->canManageGroupPolicies);
		$this->assertSame(1, $role->manageableGroupCount);
	}

	public function testForUserIdLoadsUserWhenAvailable(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())->method('get')->with('john')->willReturn($user);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn(['finance']);

		$factory = $this->getFactory();
		$context = $factory->forUserId('john');

		$this->assertSame('john', $context->getUserId());
		$this->assertSame(['finance'], $context->getGroups());
	}

	public function testForUserIdKeepsUserIdWithoutGroupsWhenUserDoesNotExist(): void {
		$this->userManager->expects($this->once())->method('get')->with('ghost')->willReturn(null);
		$this->groupManager->expects($this->never())->method('getUserGroupIds');

		$factory = $this->getFactory();
		$context = $factory->forUserId('ghost');

		$this->assertSame('ghost', $context->getUserId());
		$this->assertSame([], $context->getGroups());
	}

	#[DataProvider('provideContextBuilders')]
	public function testRejectsUnauthorizedActiveContext(string $builder): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('john');

		$this->userSession->expects($this->once())->method('getUser')->willReturn($user);
		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn(['finance']);
		$this->groupManager->expects($this->never())->method('isAdmin');
		$this->subAdmin->expects($this->never())->method('isSubAdmin');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('You are not allowed to use this policy context.');

		$requestOverrides = ['signature_flow' => 'ordered_numeric'];
		$activeContext = ['type' => 'group', 'id' => 'legal'];
		$factory = $this->getFactory();
		match ($builder) {
			'forCurrentUser' => $factory->forCurrentUser($requestOverrides, $activeContext),
			'forUser' => $factory->forUser($user, $requestOverrides, $activeContext),
			'forUserId' => $factory->forUserId('john', $requestOverrides, $activeContext),
		};
	}

	/** @return array<string, array{0: string}> */
	public static function provideContextBuilders(): array {
		return [
			'current user' => ['forCurrentUser'],
			'user object (file policy apply)' => ['forUser'],
			'user id (file policy sync)' => ['forUserId'],
		];
	}

	private function getFactory(): PolicyContextFactory {
		return new PolicyContextFactory($this->userManager, $this->groupManager, $this->subAdmin, $this->userSession);
	}
}
