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

class Version1000Date20210209011129 extends SimpleMigrationStep {
	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->createTable('libresign_file_user');

		$table->addColumn('id', ColumnType::Bigint, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('file_id', ColumnType::String, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('user_id', ColumnType::String, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('uuid', ColumnType::String, [
			'notnull' => true,
			'length' => 36,
			'default' => '',
		]);
		$table->addColumn('email', ColumnType::String, [
			'notnull' => false,
			'length' => 255,
			'default' => '',
		]);
		$table->addColumn('display_name', ColumnType::String, [
			'notnull' => true,
			'length' => 255,
			'default' => '',
		]);
		$table->addColumn('description', ColumnType::Text, [
			'notnull' => false,
		]);
		$table->addColumn('created_at', ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('signed', ColumnType::Bigint, [
			'notnull' => false,
			'length' => 20,
			'unsigned' => true,
		]);

		$table->setPrimaryKey(['id']);
		$table->addIndex(['uuid']);
		$table->addUniqueIndex(['uuid'], 'file_user_uuid_index');

		return $schema;
	}
}
