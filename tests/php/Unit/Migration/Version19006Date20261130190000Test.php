<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use OCA\Libresign\Migration\Version19006Date20261130190000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Version19006Date20261130190000Test extends TestCase {
	/**
	 * @return array<string, array{bool, list<string>, bool, list<string>, bool}>
	 */
	public static function schemaStates(): array {
		return [
			'upgrade from main' => [true, [], false, ['rejected_at', 'rejected_by', 'rejection_reason'], true],
			'audit columns already migrated' => [true, ['rejected_at', 'rejected_by', 'rejection_reason'], false, [], true],
			'lock table already created' => [true, [], true, ['rejected_at', 'rejected_by', 'rejection_reason'], false],
			'partially migrated columns' => [true, ['rejected_by'], false, ['rejected_at', 'rejection_reason'], true],
			'missing document table' => [false, [], false, [], true],
			'complete schema' => [true, ['rejected_at', 'rejected_by', 'rejection_reason'], true, [], false],
			'missing document table with lock table' => [false, [], true, [], false],
		];
	}

	/**
	 * @param list<string> $existingColumns
	 * @param list<string> $expectedColumns
	 */
	#[DataProvider('schemaStates')]
	public function testConsolidatedSchema(bool $hasDocuments, array $existingColumns, bool $hasLock, array $expectedColumns, bool $createLock): void {
		$documentTable = $this->createMock(ITable::class);
		$documentTable->method('hasColumn')->willReturnCallback(static fn (string $name): bool => in_array($name, $existingColumns, true));
		$addedColumns = [];
		$column = $this->createMock(IColumn::class);
		$documentTable->method('addColumn')->willReturnCallback(static function (string $name, ColumnType $type, array $options) use (&$addedColumns, $column): IColumn {
			$addedColumns[$name] = [$type, $options];
			return $column;
		});
		$lockTable = $this->createMock(ITable::class);
		$lockTable->expects($createLock ? self::once() : self::never())->method('addColumn')
			->with('bucket', ColumnType::Integer, ['notnull' => true, 'unsigned' => true])->willReturn($column);
		$lockTable->expects($createLock ? self::once() : self::never())->method('setPrimaryKey')->with(['bucket'])->willReturnSelf();
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->expects($this->atLeast(2))->method('hasTable')->willReturnMap([
			['libresign_id_docs', $hasDocuments],
			['libresign_iddoc_lock', $hasLock],
		]);
		$schema->method('getTable')->with('libresign_id_docs')->willReturn($documentTable);
		$schema->expects($createLock ? self::once() : self::never())->method('createTable')
			->with('libresign_iddoc_lock')->willReturn($lockTable);

		$result = (new Version19006Date20261130190000())->changeSchema(
			$this->createStub(IOutput::class),
			static fn (): ISchemaWrapper => $schema,
			[],
		);

		$definitions = [
			'rejected_at' => [ColumnType::Datetime, ['notnull' => false]],
			'rejected_by' => [ColumnType::String, ['notnull' => false, 'length' => 64]],
			'rejection_reason' => [ColumnType::String, ['notnull' => false, 'length' => 1024]],
		];
		self::assertSame(array_intersect_key($definitions, array_flip($expectedColumns)), $addedColumns);
		self::assertSame($createLock || $expectedColumns !== [] ? $schema : null, $result);
	}
}
