<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OC\DB\Schema\Table as WrappedTable;
use OCA\Libresign\Migration\Version19006Date20261121170000;
use OCA\Libresign\Migration\Version19007Date20261208120000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

final class Version19007Date20261208120000Test extends TestCase {
	private const array SESSION_TABLES = [
		'libresign_ext_sign_session',
		'libresign_ext_sign_private',
		'libresign_ext_sign_audit',
		'libresign_ext_sign_attempt',
	];

	/** @return array{ISchemaWrapper, Schema} */
	private function schema(): array {
		$schema = new Schema();
		$wrapped = $this->createMock(ISchemaWrapper::class);
		$wrapped->method('hasTable')->willReturnCallback(
			static fn (string $name): bool => $schema->hasTable('oc_' . $name),
		);
		$wrapped->method('getTable')->willReturnCallback(
			static fn (string $name): WrappedTable => new WrappedTable($schema->getTable('oc_' . $name)),
		);
		$wrapped->method('createTable')->willReturnCallback(
			static fn (string $name): WrappedTable => new WrappedTable($schema->createTable('oc_' . $name)),
		);
		return [$wrapped, $schema];
	}

	private function createIntegrationTable(ISchemaWrapper $schema): void {
		$output = $this->createMock(IOutput::class);
		self::assertSame($schema, (new Version19006Date20261121170000())->changeSchema($output, static fn (): ISchemaWrapper => $schema, []));
	}

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version19007Date20261208120000())->changeSchema(
			$this->createMock(IOutput::class), static fn (): ISchemaWrapper => $schema, [],
		);
	}

	public function testCreatesEverySessionTableWithDescribedColumns(): void {
		[$wrapped, $schema] = $this->schema();
		$this->createIntegrationTable($wrapped);

		self::assertSame($wrapped, $this->migrate($wrapped));

		foreach (self::SESSION_TABLES as $tableName) {
			$table = $schema->getTable('oc_' . $tableName);
			foreach ($table->getColumns() as $column) {
				self::assertNotSame('', (string)$column->getComment(), $tableName . '.' . $column->getName());
			}
		}
		$session = $schema->getTable('oc_libresign_ext_sign_session');
		self::assertTrue($session->hasColumn('active_request_id'));
		foreach (['sign_request_id', 'active_request_id'] as $signRequestColumn) {
			self::assertInstanceOf(\Doctrine\DBAL\Types\BigIntType::class, $session->getColumn($signRequestColumn)->getType(), $signRequestColumn);
		}
		self::assertFalse($session->getColumn('active_request_id')->getNotnull());
		self::assertTrue($session->getColumn('signing_profile')->getNotnull());
		self::assertFalse($session->hasColumn('publication_artifact'));
		self::assertFalse($session->getColumn('prepared_enc')->getNotnull());
		self::assertFalse($schema->getTable('oc_libresign_ext_sign_private')->getColumn('secrets_enc')->getNotnull());
		self::assertFalse($session->hasIndex('ls_ext_ss_req_uidx'));
		foreach ([
			'ls_ext_ss_public_uidx' => ['public_id'],
			'ls_ext_ss_attempt_uidx' => ['attempt_key'],
			'ls_ext_ss_slot_uidx' => ['signer_slot'],
			'ls_ext_ss_active_req_uidx' => ['active_request_id'],
		] as $index => $columns) {
			self::assertTrue($session->getIndex($index)->isUnique(), $index);
			self::assertSame($columns, $session->getIndex($index)->getColumns(), $index);
		}
		$attempt = $schema->getTable('oc_libresign_ext_sign_attempt');
		self::assertSame(['session_id'], $attempt->getIndex('ls_ext_ss_one_sign_uidx')->getColumns());
		self::assertTrue($attempt->getIndex('ls_ext_ss_one_sign_uidx')->isUnique());
		self::assertTrue($attempt->getIndex('ls_ext_ss_op_uidx')->isUnique());
		self::assertTrue($schema->getTable('oc_libresign_ext_sign_audit')->hasIndex('ls_ext_ss_audit_idx'));
	}

	public function testRunningTwiceChangesNothing(): void {
		[$wrapped] = $this->schema();
		$this->createIntegrationTable($wrapped);
		$this->migrate($wrapped);

		self::assertNull($this->migrate($wrapped));
	}

	public function testOneActiveSessionPerSignRequestWhileReleasedSessionsRemain(): void {
		[$wrapped, $schema] = $this->schema();
		$this->createIntegrationTable($wrapped);
		$this->migrate($wrapped);
		$db = new \PDO('sqlite::memory:');
		$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		foreach ($schema->toSql(new SqlitePlatform()) as $statement) {
			$db->exec($statement);
		}
		$insert = function (string $marker, string $actorId, ?int $activeRequestId) use ($db): void {
			$fields = [
				'public_id' => str_repeat($marker, 32),
				'attempt_key' => str_repeat($marker, 64),
				'signer_slot' => str_repeat($marker, 64),
				'actor_id' => $actorId,
				'sign_request_id' => 123,
				'active_request_id' => $activeRequestId,
				'signing_profile' => 'pdf-basic',
				'integration_id' => str_repeat('c', 32),
				'integration_revision' => 1,
				'credential_id' => 'synthetic-credential',
				'certificate_sha256' => str_repeat('d', 64),
				'document_revision' => 'revision-1',
				'document_sha256' => str_repeat('e', 64),
				'prepared_enc' => 'encrypted fixture',
				'status' => 'preparing',
				'expires_at' => '2026-12-08 12:00:00',
				'created_at' => '2026-12-08 11:00:00',
				'updated_at' => '2026-12-08 11:00:00',
			];
			$statement = $db->prepare('INSERT INTO oc_libresign_ext_sign_session (' . implode(', ', array_keys($fields))
				. ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')');
			$statement->execute(array_values($fields));
		};

		$insert('a', 'alice', null);
		$insert('b', 'alice', null);
		$insert('f', 'alice', 123);

		$this->expectException(\PDOException::class);
		$insert('9', 'guest-bob', 123);
	}

	public function testRefusesToRunWithoutTheIntegrationTable(): void {
		[$wrapped, $schema] = $this->schema();

		try {
			$this->migrate($wrapped);
			self::fail('The session tables must not be created without integrations');
		} catch (\LogicException) {
			self::assertSame([], $schema->getTables());
		}
	}
}
