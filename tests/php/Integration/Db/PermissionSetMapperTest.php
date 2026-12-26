<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use OC\Memcache\ArrayCache;
use OCA\Libresign\Db\PermissionSet;
use OCA\Libresign\Db\PermissionSetMapper;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class PermissionSetMapperTest extends \Test\TestCase {
	private PermissionSetMapper $mapper;
	private PermissionSet $permissionSet;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		// The test environment may have no cache, which would hide stale reads.
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(true);
		$cacheFactory->method('createDistributed')->willReturn(new ArrayCache());
		$this->overwriteService(ICacheFactory::class, $cacheFactory);
		$this->mapper = \OC::$server->resolve(PermissionSetMapper::class);

		$permissionSet = new PermissionSet();
		$permissionSet->setName('group:concurrent-change');
		$permissionSet->setScopeType('group');
		$permissionSet->setPolicyJson(['policy' => 'old']);
		$permissionSet->setCreatedAt(new \DateTime());
		$permissionSet->setUpdatedAt(new \DateTime());
		$this->permissionSet = $this->mapper->insert($permissionSet);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->mapper->delete($this->permissionSet);
		$this->restoreService(ICacheFactory::class);
		parent::tearDown();
	}

	/** @return array<string, array{\Closure(PermissionSetMapper, int): PermissionSet}> */
	public static function providerReads(): array {
		return [
			'one permission set' => [static fn (PermissionSetMapper $mapper, int $id): PermissionSet => $mapper->getById($id)],
			'list of permission sets' => [static fn (PermissionSetMapper $mapper, int $id): PermissionSet => $mapper->findByIds([$id])[0]],
		];
	}

	/** @param \Closure(PermissionSetMapper, int): PermissionSet $read */
	#[DataProvider('providerReads')]
	public function testReadsSeeAChangeMadeByAnotherRequest(\Closure $read): void {
		$id = $this->permissionSet->getId();
		$this->assertSame(['policy' => 'old'], $read($this->mapper, $id)->getDecodedPolicyJson());

		$this->changePolicyInAnotherRequest($id, ['policy' => 'new']);

		$this->assertSame(['policy' => 'new'], $read($this->mapper, $id)->getDecodedPolicyJson());
	}

	/** @param array<string, string> $policy */
	private function changePolicyInAnotherRequest(int $id, array $policy): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_permission_set')
			->set('policy_json', $qb->createNamedParameter(json_encode($policy, JSON_THROW_ON_ERROR)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeStatement();
	}
}
