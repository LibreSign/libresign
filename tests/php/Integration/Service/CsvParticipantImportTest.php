<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\RequestSignatureWorkflowService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IDBConnection;
use OCP\Server;
use Sabre\DAV\UUIDUtil;

#[\PHPUnit\Framework\Attributes\Group('DB')]
final class CsvParticipantImportTest extends TestCase {

	public static function currentOrdinaryGuards(): array {
		$cases = [];
		foreach (['uuid', 'node'] as $route) {
			foreach (['owner', 'closed', 'observer-policy'] as $change) {
				$cases[$route . '-' . $change] = [$route, $change];
			}
		}
		return $cases;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('currentOrdinaryGuards')]
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testOrdinaryGuardsAreRepeatedAfterTheCurrentFileLock(string $route, string $change): void {
		$user = $this->createAccount('csv_guard_owner_' . bin2hex(random_bytes(4)), 'synthetic-password', 'admin');
		$other = $this->createAccount('csv_guard_other_' . bin2hex(random_bytes(4)), 'synthetic-password', 'admin');
		$folder = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($user->getUID());
		$node = $folder->newFile('guard.pdf', file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'));
		$workflow = Server::get(RequestSignatureWorkflowService::class);
		$file = $workflow->createRequest($user, ['nodeId' => $node->getId()], [], 'Guard fixture', [], [], 0)['file'];
		$file->setMetadata([...($file->getMetadata() ?? []), 'policy_snapshot' => [\OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy::KEY => ['effectiveValue' => true]]]);
		$realMapper = Server::get(FileMapper::class);
		$realMapper->update($file);
		$db = Server::get(IDBConnection::class);
		$hooked = $this->getMockBuilder(FileMapper::class)
			->setConstructorArgs([$db, Server::get(\OCP\L10N\IFactory::class)->get('libresign'), Server::get(\OCP\ICacheFactory::class)])
			->onlyMethods(['lockForUpdate', 'getByUuid', 'getByNodeId'])->getMock();
		$hooked->method('getByUuid')->willReturnCallback(fn (string $uuid) => $realMapper->getByUuid($uuid));
		$hooked->method('getByNodeId')->willReturnCallback(fn (int $id) => $realMapper->getByNodeId($id));
		$hooked->expects($this->once())->method('lockForUpdate')->willReturnCallback(function (int $id) use ($db, $realMapper) {
			$this->assertTrue($db->inTransaction(), 'The current file must be locked inside save');
			return $realMapper->lockForUpdate($id);
		});
		$realService = clone Server::get(\OCA\Libresign\Service\RequestSignatureService::class);
		(new \ReflectionProperty($realService, 'fileMapper'))->setValue($realService, $hooked);
		$service = $this->getMockBuilder(\OCA\Libresign\Service\RequestSignatureService::class)
			->disableOriginalConstructor()->onlyMethods(['save', 'validateNewRequestToFile'])->getMock();
		$service->method('validateNewRequestToFile')->willReturnCallback(fn (array $data) => $realService->validateNewRequestToFile($data));
		$service->expects($this->once())->method('save')->willReturnCallback(function (array $data) use ($realService, $file, $other, $change) {
			// Commit the competing change after workflow preflight, before save opens
			// its transaction. SQLite cannot run a second writer inside that transaction.
			$raw = Server::get(\OC\DB\ConnectionFactory::class)->getConnection(Server::get(\OCP\IConfig::class)->getSystemValue('dbtype', 'sqlite3'), []);
			try {
				$qb = $raw->getQueryBuilder();
				$qb->update('libresign_file')->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())));
				if ($change === 'owner') {
					$qb->set('user_id', $qb->createNamedParameter($other->getUID()));
				} elseif ($change === 'closed') {
					$qb->set('status', $qb->createNamedParameter(\OCA\Libresign\Enum\FileStatus::CANCELED->value));
				} else {
					$qb->set('metadata', $qb->createNamedParameter('{}'));
				}
				$this->assertSame(1, $qb->executeStatement());
			} finally {
				$raw->close();
			}
			return $realService->save($data);
		});
		$controlled = clone $workflow;
		(new \ReflectionProperty($controlled, 'requestSignatureService'))->setValue($controlled, $service);
		$signers = [['identifyMethods' => [['method' => 'email', 'value' => 'guard@example.test']], 'participantRole' => 'observer', 'displayName' => 'Guard observer']];
		try {
			if ($route === 'uuid') {
				$controlled->updateExistingRequest($user, $signers, $file->getUuid(), null, [], 0);
			} else {
				$controlled->createRequest($user, ['nodeId' => $node->getId()], [], 'Guard fixture', [], $signers, 0);
			}
			$this->fail('Current ' . $change . ' guard must reject after otherwise valid preflight');
		} catch (\OCA\Libresign\Exception\LibresignException $e) {
			$expected = match ($change) {
				'owner' => 'permission',
				'closed' => 'closed',
				default => 'Observer participants are not enabled',
			};
			$this->assertStringContainsString($expected, $e->getMessage());
		}
		$this->assertCount(0, Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId()));
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testSuccessfulObserverImportPreservesExistingObserverAndFactors(): void {
		$user = $this->createAccount('csv_observer_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Observer fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata(['policy_snapshot' => [\OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy::KEY => ['effectiveValue' => true]]]);
		$file = Server::get(FileMapper::class)->insert($file);
		$workflow = Server::get(RequestSignatureWorkflowService::class);
		$workflow->importCsvParticipants($user, $file->getUuid(), "email,name,role\nobserver@example.test,Observer,observer\n", [1]);
		$mapper = Server::get(SignRequestMapper::class);
		$observer = $mapper->getByFileIdForUpdate($file->getId())[0];
		$this->assertNotEmpty($observer->getUuid());
		$this->assertSame('observer', $observer->getParticipantRole());
		$this->assertSame(0, $observer->getSigningOrder());
		$observer->setMetadata(['synthetic-setting' => 'keep']);
		$observer->setDescription('Observer description');
		$mapper->update($observer);
		$factor = new \OCA\Libresign\Db\IdentifyMethod();
		$factor->setSignRequestId($observer->getId());
		$factor->setIdentifierKey('account');
		$factor->setIdentifierValue($user->getUID());
		Server::get(\OCA\Libresign\Db\IdentifyMethodMapper::class)->insert($factor);
		$read = static function () use ($observer): array {
			$db = Server::get(IDBConnection::class);
			$result = [];
			foreach (['libresign_sign_request' => 'id', 'libresign_identify_method' => 'sign_request_id'] as $table => $column) {
				$qb = $db->getQueryBuilder();
				$result[$table] = $qb->select('*')->from($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($observer->getId())))->orderBy('id')->executeQuery()->fetchAllAssociative();
			}
			return $result;
		};
		$before = $read();
		$this->assertCount(2, $before['libresign_identify_method']);
		$workflow->importCsvParticipants($user, $file->getUuid(), "email,name\nsigner@example.test,Signer\n", [1]);
		$this->assertSame($before, $read());
		$this->assertCount(2, $mapper->getByFileIdForUpdate($file->getId()));
	}

	public static function interleavings(): array {
		return [['import', 'send'], ['send', 'import'], ['import', 'import']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('interleavings')]
	public function testSqliteCompetingWriterSafelyConflicts(string $first, string $competing): void {
		if (!in_array(Server::get(\OCP\IConfig::class)->getSystemValue('dbtype', 'sqlite3'), ['sqlite', 'sqlite3'], true)) {
			$this->markTestSkipped('SQLite-specific competing writer behavior');
		}
		$user = $this->createAccount('csv_interleaving_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Two connection fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		$file = Server::get(FileMapper::class)->insert($file);
		$db = Server::get(IDBConnection::class);
		$rawOther = Server::get(\OC\DB\ConnectionFactory::class)->getConnection('sqlite3', []);
		$rawOther->executeStatement('PRAGMA busy_timeout=0');
		$otherDb = new \OC\DB\ConnectionAdapter($rawOther);
		$otherMapper = new FileMapper($otherDb, Server::get(\OCP\L10N\IFactory::class)->get('libresign'), Server::get(\OCP\ICacheFactory::class));
		$otherService = clone Server::get(\OCA\Libresign\Service\RequestSignatureService::class);
		(new \ReflectionProperty($otherService, 'db'))->setValue($otherService, $otherDb);
		(new \ReflectionProperty($otherService, 'fileMapper'))->setValue($otherService, $otherMapper);
		$signer = ['identifyMethods' => [['method' => 'email', 'value' => 'interleaving@example.test']], 'participantRole' => 'signer'];
		$realMapper = Server::get(FileMapper::class);
		$hookedMapper = $this->getMockBuilder(FileMapper::class)->disableOriginalConstructor()->onlyMethods(['lockForUpdate', 'getByUuid'])->getMock();
		$hookedMapper->method('getByUuid')->willReturnCallback(fn (string $uuid) => $realMapper->getByUuid($uuid));
		$conflicted = false;
		$hookedMapper->method('lockForUpdate')->willReturnCallback(function (int $id) use ($realMapper, $otherService, $user, $file, $signer, $competing, &$conflicted) {
			$locked = $realMapper->lockForUpdate($id);
			try {
				if ($competing === 'import') {
					$otherService->appendDraftParticipants($user, $file->getUuid(), [$signer]);
				} else {
					$otherService->save(['uuid' => $file->getUuid(), 'userManager' => $user, 'status' => 1, 'signers' => [$signer]]);
				}
				$this->fail('The other writer must not cross an owned draft-file lock');
			} catch (\OCP\DB\Exception|\OCA\Libresign\Exception\LibresignException $e) {
				if ($competing === 'import') {
					$this->assertInstanceOf(\OCA\Libresign\Exception\LibresignException::class, $e);
					$this->assertStringContainsString('Refresh the draft and try again', $e->getMessage());
				} else {
					$this->assertInstanceOf(\OCP\DB\Exception::class, $e);
					$this->assertSame(\OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT, $e->getReason());
					$this->assertStringContainsString('database is locked', $e->getMessage());
				}
				$conflicted = true;
			}
			return $locked;
		});
		$service = clone Server::get(\OCA\Libresign\Service\RequestSignatureService::class);
		(new \ReflectionProperty($service, 'fileMapper'))->setValue($service, $hookedMapper);
		$db->beginTransaction();
		try {
			if ($first === 'import') {
				$service->appendDraftParticipants($user, $file->getUuid(), [$signer]);
			} else {
				$service->save(['uuid' => $file->getUuid(), 'userManager' => $user, 'status' => 1, 'signers' => [$signer]]);
			}
			$this->assertTrue($conflicted);
			$this->assertSame($first === 'send' ? 1 : 0, $realMapper->getByIdForUpdate($file->getId())->getStatus());
			$this->assertCount(1, Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId()));
			$this->assertFalse($otherDb->inTransaction(), 'Rejected writer transaction must be rolled back');
		} finally {
			$db->rollBack();
			$rawOther->close();
		}
	}

	public function testOrdinarySaveByNodeReloadsCurrentRegisteredDraft(): void {
		$user = $this->createAccount('csv_node_save_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setNodeId(987654321);
		$file->setName('Existing node fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		$file = Server::get(FileMapper::class)->insert($file);
		Server::get(FileMapper::class)->getByNodeId(987654321);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_file')->set('metadata', $qb->createNamedParameter(json_encode(['concurrent-setting' => 'keep'])))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())))->executeStatement();
		Server::get(\OCA\Libresign\Service\RequestSignatureService::class)->save(['file' => ['nodeId' => 987654321], 'userManager' => $user, 'status' => 0, 'signers' => []]);
		$this->assertSame('keep', Server::get(FileMapper::class)->getByIdForUpdate($file->getId())->getMetadata()['concurrent-setting'] ?? null);
	}

	public function testOrdinarySaveReloadsCurrentFileInsideItsTransaction(): void {
		$user = $this->createAccount('csv_fresh_save_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Concurrent metadata fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		$file = Server::get(FileMapper::class)->insert($file);
		Server::get(FileMapper::class)->getByUuid($file->getUuid());
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_file')->set('metadata', $qb->createNamedParameter(json_encode(['concurrent-setting' => 'keep'])))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())))->executeStatement();
		Server::get(\OCA\Libresign\Service\RequestSignatureService::class)->save(['uuid' => $file->getUuid(), 'userManager' => $user, 'status' => 0, 'signers' => []]);
		$current = Server::get(FileMapper::class)->getByIdForUpdate($file->getId());
		$this->assertSame('keep', $current->getMetadata()['concurrent-setting'] ?? null);
	}

	public function testOwnershipChangeAfterPreviewRefusesBothOperations(): void {
		$user = $this->createAccount('csv_previous_owner', 'synthetic-password', 'admin');
		$other = $this->createAccount('csv_current_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Ownership change fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file = Server::get(FileMapper::class)->insert($file);
		$workflow = Server::get(RequestSignatureWorkflowService::class);
		$csv = "email\na@example.test\n";
		$this->assertSame([], $workflow->previewCsvParticipants($user, $file->getUuid(), $csv)['rows'][0]['errors']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_file')->set('user_id', $qb->createNamedParameter($other->getUID()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())))->executeStatement();
		foreach (['preview', 'import'] as $operation) {
			try {
				if ($operation === 'preview') {
					$workflow->previewCsvParticipants($user, $file->getUuid(), $csv);
				} else {
					$workflow->importCsvParticipants($user, $file->getUuid(), $csv, [1]);
				}
				$this->fail('Previous owner must not operate on the current draft');
			} catch (\OCA\Libresign\Exception\LibresignException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}
		$this->assertCount(0, Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId()));
	}

	public function testObserverPolicyIsReloadedAfterPreview(): void {
		$user = $this->createAccount('csv_policy_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Policy change fixture');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata(['policy_snapshot' => [\OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy::KEY => ['effectiveValue' => true]]]);
		$file = Server::get(FileMapper::class)->insert($file);
		$workflow = Server::get(RequestSignatureWorkflowService::class);
		$csv = "email,role\nobserver@example.test,observer\n";
		$this->assertSame([], $workflow->previewCsvParticipants($user, $file->getUuid(), $csv)['rows'][0]['errors']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_file')->set('metadata', $qb->createNamedParameter('{}'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())))->executeStatement();
		$this->assertNotEmpty($workflow->previewCsvParticipants($user, $file->getUuid(), $csv)['rows'][0]['errors']);
		try {
			$workflow->importCsvParticipants($user, $file->getUuid(), $csv, [1]);
			$this->fail('Disabled observer policy must be checked again on import');
		} catch (\OCA\Libresign\Exception\LibresignException $e) {
			$this->assertStringContainsString('Observer participants are not enabled', $e->getMessage());
		}
		$this->assertCount(0, Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId()));
	}

	public static function invalidRows(): array {
		return [
			'observer disabled' => ["email,role\na@example.test,observer\n"],
			'unsupported role' => ["email,role\na@example.test,manager\n"],
			'invalid email' => ["email\nnot-an-email\n"],
			'overlong display name' => ["email,name\na@example.test," . str_repeat('x', 65) . "\n"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidRows')]
	public function testActualValidationRejectsInvalidRowsWithoutPersistence(string $csv): void {
		$user = $this->createAccount('csv_validation_owner', 'synthetic-password', 'admin');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Synthetic validation draft');
		$file->setStatus(0);
		$file->setUserId($user->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		$file = Server::get(FileMapper::class)->insert($file);
		$workflow = Server::get(RequestSignatureWorkflowService::class);
		$rows = $workflow->previewCsvParticipants($user, $file->getUuid(), $csv);
		$this->assertCount(1, $rows['rows']);
		$this->assertNotEmpty($rows['rows'][0]['errors']);
		try {
			$workflow->importCsvParticipants($user, $file->getUuid(), $csv, [1]);
			$this->fail('Invalid input must never be imported');
		} catch (\OCA\Libresign\Exception\LibresignException $e) {
			$this->assertNotEmpty($e->getMessage());
		}
		$this->assertCount(0, Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId()));
	}

	public function testPreviewDoesNotPersistAndImportAppendsToActualDraft(): void {
		$db = Server::get(IDBConnection::class);
		$db->beginTransaction();
		try {
			$user = $this->createAccount('csv_import_owner', 'synthetic-password', 'admin');
			$this->assertNotNull($user);
			$file = new File();
			$file->setUuid(UUIDUtil::getUUID());
			$file->setName('Synthetic CSV draft');
			$file->setStatus(0);
			$file->setUserId($user->getUID());
			$file->setCreatedAt(new \DateTime());
			$file->setMetadata([]);
			$file = Server::get(FileMapper::class)->insert($file);
			$workflow = Server::get(RequestSignatureWorkflowService::class);
			$countDeliveries = static function () use ($db): int {
				$qb = $db->getQueryBuilder();
				return (int)$qb->select($qb->func()->count('*'))->from('libresign_notification_delivery')->executeQuery()->fetchOne();
			};
			$deliveryCount = $countDeliveries();
			$mapper = Server::get(SignRequestMapper::class);
			$preview = $workflow->previewCsvParticipants($user, $file->getUuid(), "email,name\nfirst@example.test,First\n");
			$this->assertSame([], $preview['rows'][0]['errors']);
			$this->assertCount(0, $mapper->getByFileIdForUpdate($file->getId()));
			$workflow->importCsvParticipants($user, $file->getUuid(), "email,name\nfirst@example.test,First\n", [1]);
			$first = $mapper->getByFileIdForUpdate($file->getId());
			$this->assertCount(1, $first);
			$this->assertSame(0, $first[0]->getStatus());
			$conflict = $workflow->previewCsvParticipants($user, $file->getUuid(), "email\nFIRST@example.test\n");
			$this->assertContains('Duplicate participant email', $conflict['rows'][0]['errors']);
			$qb = $db->getQueryBuilder();
			$qb->update('libresign_identify_method')->set('identifier_value', $qb->createNamedParameter('changed@example.test'))
				->where($qb->expr()->eq('sign_request_id', $qb->createNamedParameter($first[0]->getId())))->executeStatement();
			$changed = $workflow->previewCsvParticipants($user, $file->getUuid(), "email\nchanged@example.test\n");
			$this->assertContains('Duplicate participant email', $changed['rows'][0]['errors'], 'Preview must ignore cached identities');
			$qb = $db->getQueryBuilder();
			$qb->update('libresign_identify_method')->set('identifier_value', $qb->createNamedParameter('first@example.test'))
				->where($qb->expr()->eq('sign_request_id', $qb->createNamedParameter($first[0]->getId())))->executeStatement();
			$existing = $mapper->getByIdUncached($first[0]->getId());
			$existing->setSigningOrder(7);
			$existing->setDescription('Preserve description');
			$existing->setMetadata(['deviceGeolocationRequired' => true, 'synthetic-setting' => 'preserved']);
			$mapper->update($existing);
			$extra = new \OCA\Libresign\Db\IdentifyMethod();
			$extra->setSignRequestId($existing->getId());
			$extra->setIdentifierKey('account');
			$extra->setIdentifierValue($user->getUID());
			Server::get(\OCA\Libresign\Db\IdentifyMethodMapper::class)->insert($extra);
			$readExisting = static function () use ($db, $file, $existing): array {
				$rows = [];
				foreach (['libresign_file' => ['id', $file->getId()], 'libresign_sign_request' => ['id', $existing->getId()], 'libresign_identify_method' => ['sign_request_id', $existing->getId()]] as $table => [$column, $id]) {
					$qb = $db->getQueryBuilder();
					$rows[$table] = $qb->select('*')->from($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))->orderBy('id')->executeQuery()->fetchAllAssociative();
				}
				return $rows;
			};
			$preserved = $readExisting();
			$this->assertCount(2, $preserved['libresign_identify_method']);
			$workflow->importCsvParticipants($user, $file->getUuid(), "email,name\nsecond@example.test,Second\n", [1]);
			$this->assertSame($preserved, $readExisting(), 'Every existing participant/factor/file field must remain byte-for-byte unchanged');
			$after = $mapper->getByFileIdForUpdate($file->getId());
			$this->assertCount(2, $after);
			$this->assertSame($first[0]->getId(), $after[0]->getId());
			$this->assertNotEmpty($first[0]->getUuid());
			$this->assertSame($first[0]->getUuid(), $after[0]->getUuid());
			$this->assertSame('First', $after[0]->getDisplayName());
			$this->assertSame(0, Server::get(FileMapper::class)->getByIdForUpdate($file->getId())->getStatus());
			$this->assertSame($deliveryCount, $countDeliveries(), 'Neither preview nor import may register any invitation');
			try {
				$workflow->importCsvParticipants($user, $file->getUuid(), "email\nthird@example.test\nFIRST@example.test\n", [1, 2]);
				$this->fail('Current participant conflicts must reject the entire batch');
			} catch (\OCA\Libresign\Exception\LibresignException $e) {
				$this->assertSame('Duplicate participant email', $e->getMessage());
			}
			$this->assertCount(2, $mapper->getByFileIdForUpdate($file->getId()));
			$this->assertSame($deliveryCount, $countDeliveries());
			$service = clone Server::get(\OCA\Libresign\Service\RequestSignatureService::class);
			$realWriter = Server::get(\OCA\Libresign\Service\SignRequest\SignRequestService::class);
			$failingWriter = $this->createMock(\OCA\Libresign\Service\SignRequest\SignRequestService::class);
			$calls = 0;
			$failingWriter->method('createOrUpdateSignRequest')->willReturnCallback(static function (...$args) use ($realWriter, &$calls) {
				if (++$calls === 2) {
					throw new \RuntimeException('Synthetic second participant failure');
				}
				return $realWriter->createOrUpdateSignRequest(...$args);
			});
			(new \ReflectionProperty($service, 'signRequestService'))->setValue($service, $failingWriter);
			$rows = (new \OCA\Libresign\Service\CsvParticipantParser())->parse("email\nthird@example.test\nfourth@example.test\n");
			try {
				$service->appendDraftParticipants($user, $file->getUuid(), array_column($rows, 'signer'));
				$this->fail('A persistence failure must reject the whole batch');
			} catch (\RuntimeException $e) {
				$this->assertSame('Synthetic second participant failure', $e->getMessage());
			}
			$this->assertSame(2, $calls);
			$this->assertCount(2, $mapper->getByFileIdForUpdate($file->getId()));
			$this->assertSame($deliveryCount, $countDeliveries());
			$sendSigners = [];
			foreach ($mapper->getByFileIdForUpdate($file->getId()) as $signer) {
				$methods = [];
				foreach (Server::get(\OCA\Libresign\Db\IdentifyMethodMapper::class)->getIdentifyMethodsFromSignRequestId($signer->getId(), true) as $method) {
					$methods[] = ['method' => $method->getIdentifierKey(), 'value' => $method->getIdentifierValue()];
				}
				$sendSigners[] = ['identifyMethods' => $methods, 'displayName' => $signer->getDisplayName(), 'participantRole' => $signer->getParticipantRole(), 'signingOrder' => $signer->getSigningOrder()];
			}
			$this->getMockAppConfig()->setValueBool('libresign', 'notifyUnsignedUser', true);
			$workflow->updateExistingRequest($user, $sendSigners, $file->getUuid(), null, [], 1);
			$this->assertSame(1, Server::get(FileMapper::class)->getByIdForUpdate($file->getId())->getStatus());
			$this->assertGreaterThan($deliveryCount, $countDeliveries(), 'Only ordinary send may register invitations');
			try {
				$workflow->previewCsvParticipants($user, $file->getUuid(), "email\nlast@example.test\n");
				$this->fail('A cached draft must not authorize preview after activation');
			} catch (\OCA\Libresign\Exception\LibresignException $e) {
				$this->assertStringContainsString('draft document', $e->getMessage());
			}
			try {
				$workflow->importCsvParticipants($user, $file->getUuid(), "email\nlast@example.test\n", [1]);
				$this->fail('A preview must not authorize import after activation');
			} catch (\OCA\Libresign\Exception\LibresignException $e) {
				$this->assertStringContainsString('draft document', $e->getMessage());
			}
			$this->assertCount(2, $mapper->getByFileIdForUpdate($file->getId()));
		} finally {
			$db->rollBack();
		}
	}
}
