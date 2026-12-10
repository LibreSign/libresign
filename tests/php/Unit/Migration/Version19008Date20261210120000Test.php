<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Schema;
use OC\DB\Schema\Table as WrappedTable;
use OCA\Libresign\Migration\Version19006Date20261121170000;
use OCA\Libresign\Migration\Version19007Date20261208120000;
use OCA\Libresign\Migration\Version19008Date20261210120000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

final class Version19008Date20261210120000Test extends TestCase {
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

	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version19008Date20261210120000())->changeSchema(
			$this->createMock(IOutput::class), static fn (): ISchemaWrapper => $schema, [],
		);
	}

	private function createSessionTables(ISchemaWrapper $schema): void {
		$output = $this->createMock(IOutput::class);
		(new Version19006Date20261121170000())->changeSchema($output, static fn (): ISchemaWrapper => $schema, []);
		(new Version19007Date20261208120000())->changeSchema($output, static fn (): ISchemaWrapper => $schema, []);
	}

	public function testAddsADescribedNullablePublicationArtifactColumn(): void {
		[$wrapped, $schema] = $this->schema();
		$this->createSessionTables($wrapped);

		self::assertSame($wrapped, $this->migrate($wrapped));

		$column = $schema->getTable('oc_libresign_ext_sign_session')->getColumn('publication_artifact');
		self::assertFalse($column->getNotnull());
		self::assertNotSame('', (string)$column->getComment());
	}

	public function testRunningTwiceChangesNothing(): void {
		[$wrapped] = $this->schema();
		$this->createSessionTables($wrapped);
		$this->migrate($wrapped);

		self::assertNull($this->migrate($wrapped));
	}

	public function testRefusesToRunWithoutTheSessionTable(): void {
		[$wrapped, $schema] = $this->schema();

		try {
			$this->migrate($wrapped);
			self::fail('The publication journal must not be added without signing sessions');
		} catch (\LogicException) {
			self::assertSame([], $schema->getTables());
		}
	}
}
