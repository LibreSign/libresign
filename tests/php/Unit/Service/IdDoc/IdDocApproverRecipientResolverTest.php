<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Service\IdDoc\IdDocApproverRecipientResolver;
use OCA\Libresign\Service\IdDoc\IdDocsPolicyService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;

final class IdDocApproverRecipientResolverTest extends TestCase {
	private IdDocsPolicyService&MockObject $policy;
	private IGroupManager&MockObject $groups;
	private IdDocApproverRecipientResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->policy = $this->createMock(IdDocsPolicyService::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->resolver = new IdDocApproverRecipientResolver($this->policy, $this->groups);
	}

	private function user(string $uid, ?string $email, bool $enabled = true): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('isEnabled')->willReturn($enabled);
		return $user;
	}

	/** @param array<string, list<IUser>> $members */
	private function groupsWith(array $members): void {
		$this->groups->method('get')->willReturnCallback(function (string $gid) use ($members): ?IGroup {
			if (!array_key_exists($gid, $members)) {
				return null;
			}
			$group = $this->createMock(IGroup::class);
			$group->method('getUsers')->willReturn($members[$gid]);
			return $group;
		});
	}

	public function testReturnsEveryMemberOfTheApprovalGroupsWithTheirEmail(): void {
		$this->policy->method('getApprovalGroups')->willReturn(['reviewers']);
		$this->groupsWith(['reviewers' => [
			$this->user('aprov1', 'aprov1@example.test'),
			$this->user('aprov2', null),
		]]);

		$this->assertSame([
			['uid' => 'aprov1', 'email' => 'aprov1@example.test'],
			['uid' => 'aprov2', 'email' => null],
		], $this->resolver->resolve());
	}

	public function testFallsBackToTheDefaultAdminGroupWhenNoGroupIsConfigured(): void {
		$this->policy->method('getApprovalGroups')->willReturn([]);
		$this->groupsWith(['admin' => [$this->user('root', 'root@example.test')]]);

		$this->assertSame([['uid' => 'root', 'email' => 'root@example.test']], $this->resolver->resolve());
	}

	public function testListsAUserOnlyOnceAcrossGroups(): void {
		$this->policy->method('getApprovalGroups')->willReturn(['a', 'b']);
		$this->groupsWith([
			'a' => [$this->user('aprov1', 'aprov1@example.test')],
			'b' => [$this->user('aprov1', 'aprov1@example.test'), $this->user('aprov2', null)],
		]);

		$this->assertSame(
			['aprov1', 'aprov2'],
			array_column($this->resolver->resolve(), 'uid'),
		);
	}

	public function testSkipsTheUploaderAndDisabledUsers(): void {
		$this->policy->method('getApprovalGroups')->willReturn(['reviewers']);
		$this->groupsWith(['reviewers' => [
			$this->user('uploader', 'uploader@example.test'),
			$this->user('disabled', 'disabled@example.test', false),
			$this->user('aprov2', null),
		]]);

		$this->assertSame(
			[['uid' => 'aprov2', 'email' => null]],
			$this->resolver->resolve('uploader'),
		);
	}

	public function testIgnoresGroupsThatNoLongerExist(): void {
		$this->policy->method('getApprovalGroups')->willReturn(['gone', 'reviewers']);
		$this->groupsWith(['reviewers' => [$this->user('aprov1', null)]]);

		$this->assertSame([['uid' => 'aprov1', 'email' => null]], $this->resolver->resolve());
	}
}
