<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use DateTime;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\SystemConfig;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCP\DB\Exception as DbException;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\UUIDUtil;

/**
 * @group DB
 */
final class EnvelopeFinalizationLockTest extends \Test\TestCase {
	#[DataProvider('provideLockTargets')]
	public function testConcurrentFinalizationReadsCommittedState(bool $lockRequests): void {
		$dbA = Server::get(IDBConnection::class);
		$platform = $dbA->getDatabaseProvider();
		if (!in_array($platform, [IDBConnection::PLATFORM_POSTGRES, IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_MARIADB], true)) {
			$this->markTestSkipped('This test exercises SELECT FOR UPDATE row locks.');
		}

		// A second, nonpersistent connection shares the CI test database, but not A's transaction.
		$config = Server::get(SystemConfig::class);
		$cacheFactory = Server::get(ICacheFactory::class);
		$factory = new ConnectionFactory($config, $cacheFactory);
		$dbB = new ConnectionAdapter($factory->getConnection($config->getValue('dbtype', 'sqlite'), ['persistent' => false]));
		$filesA = Server::get(FileMapper::class);
		$requestsA = Server::get(SignRequestMapper::class);
		$l10n = Server::get(IFactory::class)->get('libresign');
		$filesB = new FileMapper($dbB, $l10n, $cacheFactory);
		$requestsB = new SignRequestMapper($dbB, $l10n, $filesB, Server::get(IURLGenerator::class), $cacheFactory);
		$files = [];
		$requests = [];
		try {
			$envelope = $this->createFile($filesA, null);
			$files[] = $envelope;
			$child = $this->createFile($filesA, $envelope->getId());
			$files[] = $child;
			$rootA = $this->createRequest($requestsA, $envelope->getId(), false);
			$requests[] = $rootA;
			$rootB = $this->createRequest($requestsA, $envelope->getId(), false);
			$requests[] = $rootB;
			$childA = $this->createRequest($requestsA, $child->getId(), true);
			$requests[] = $childA;
			$childB = $this->createRequest($requestsA, $child->getId(), true);
			$requests[] = $childB;

			$staleEnvelope = $filesB->getByIdUncached($envelope->getId());
			$this->assertSame(FileStatus::PARTIAL_SIGNED, $staleEnvelope->getStatusEnum());
			if ($platform === IDBConnection::PLATFORM_POSTGRES) {
				$dbB->executeStatement("SET lock_timeout = '1s'");
			} else {
				$dbB->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
			}

			$dbA->beginTransaction();
			// Verify the two mapper locks independently. The service acquires
			// the signer rows first, then the envelope row.
			if ($lockRequests) {
				$requestsA->getByFileIdForUpdate($envelope->getId());
			} else {
				$filesA->getByIdForUpdate($envelope->getId());
			}
			$dbB->beginTransaction();
			try {
				if ($lockRequests) {
					$requestsB->getByFileIdForUpdate($envelope->getId());
				} else {
					$filesB->getByIdForUpdate($envelope->getId());
				}
				$this->fail('A concurrent finalization must not read a locked row');
			} catch (DbException $error) {
				// PostgreSQL's lock_timeout uses SQLSTATE 55P03; MySQL/MariaDB
				// report a lock-wait timeout through the Nextcloud DB API.
				$sqlState = $error->getPrevious() instanceof \Doctrine\DBAL\Exception\DriverException
					? $error->getPrevious()->getSQLState()
					: null;
				$this->assertTrue($error->getReason() === DbException::REASON_LOCK_WAIT_TIMEOUT || $sqlState === '55P03', $error->getMessage());
			} finally {
				$dbB->rollBack();
			}

			$rootA->setSigned(new DateTime('2026-01-01T10:00:00Z'));
			$rootA->setStatusEnum(SignRequestStatus::SIGNED);
			$requestsA->updateWithoutCache($rootA);
			$dbA->commit();

			$dbB->beginTransaction();
			$rootRequests = $requestsB->getByFileIdForUpdate($envelope->getId());
			$currentEnvelope = $filesB->getByIdForUpdate($envelope->getId());
			$this->assertNotNull($rootRequests[0]->getSigned());
			$this->assertSame($rootA->getId(), $rootRequests[0]->getId());
			$this->assertSame($rootB->getId(), $rootRequests[1]->getId());
			$rootRequests[1]->setSigned(new DateTime('2026-01-01T11:00:00Z'));
			$rootRequests[1]->setStatusEnum(SignRequestStatus::SIGNED);
			$requestsB->updateWithoutCache($rootRequests[1]);
			$currentEnvelope->setStatus((new EnvelopeStatusDeterminer())->determineStatus(
				$filesB->getChildrenFiles($envelope->getId()),
				[$child->getId() => $requestsB->getByFileId($child->getId())],
				$rootRequests,
			));
			$filesB->updateWithoutCache($currentEnvelope);
			$dbB->commit();

			$this->assertSame(FileStatus::SIGNED, $filesA->getByIdUncached($envelope->getId())->getStatusEnum());
		} finally {
			if ($dbB->inTransaction()) {
				$dbB->rollBack();
			}
			$dbB->close();
			if ($dbA->inTransaction()) {
				$dbA->rollBack();
			}
			foreach (array_reverse($requests) as $request) {
				$requestsA->delete($request);
			}
			foreach (array_reverse($files) as $file) {
				$filesA->delete($file);
			}
		}
	}

	public static function provideLockTargets(): array {
		return [
			'envelope row' => [false],
			'envelope signer rows' => [true],
		];
	}

	private function createFile(FileMapper $mapper, ?int $parentId): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('envelope-finalization-test.pdf');
		$file->setUserId('test-owner');
		$file->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$file->setParentFileId($parentId);
		$file->setNodeType($parentId === null ? 'envelope' : 'file');
		$file->setStatusEnum($parentId === null ? FileStatus::PARTIAL_SIGNED : FileStatus::SIGNED);
		return $mapper->insert($file);
	}

	private function createRequest(SignRequestMapper $mapper, int $fileId, bool $signed): SignRequest {
		$request = new SignRequest();
		$request->setUuid(UUIDUtil::getUUID());
		$request->setFileId($fileId);
		$request->setDisplayName('Synthetic envelope signer');
		$request->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$request->setStatusEnum($signed ? SignRequestStatus::SIGNED : SignRequestStatus::ABLE_TO_SIGN);
		if ($signed) {
			$request->setSigned(new DateTime('2026-01-01T09:00:00Z'));
		}
		return $mapper->insert($request);
	}
}
