<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20210209004203 extends SimpleMigrationStep {
	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->createTable('libresign_file');

		$table->addColumn('id', ColumnType::Bigint, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('node_id', ColumnType::Bigint, [
			'notnull' => true,
		]);
		$table->addColumn('user_id', ColumnType::String, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('uuid', ColumnType::String, [
			'notnull' => true,
			'length' => 36,
			'default' => '',
		]);
		$table->addColumn('created_at', ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('name', ColumnType::String, [
			'notnull' => true,
			'length' => 256
		]);
		$table->addColumn('callback', ColumnType::String, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('enabled', ColumnType::Smallint, [
			'notnull' => true,
			'length' => 1,
		]);

		$table->setPrimaryKey(['id']);
		$table->addIndex(['node_id']);
		$table->addIndex(['uuid']);
		$table->addUniqueIndex(['uuid'], 'file_uuid_index');

		return $schema;
	}
}
