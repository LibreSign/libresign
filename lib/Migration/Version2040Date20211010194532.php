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

/**
 * Auto-generated migration step: Please modify to your needs!
 */
class Version2040Date20211010194532 extends SimpleMigrationStep {
	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('libresign_file_element')) {
			$table = $schema->createTable('libresign_file_element');
			$table->addColumn('id', ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('file_id', ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('file_user_id', ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('type', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
				'unsigned' => true,
			]);
			$table->addColumn('metadata', ColumnType::Text, [
				'notnull' => false,
			]);
			$table->addColumn('page', ColumnType::Smallint, [
				'notnull' => true,
				'default' => 1,
				'unsigned' => true,
			]);
			$table->addColumn('urx', ColumnType::Smallint, [
				'notnull' => true,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('ury', ColumnType::Smallint, [
				'notnull' => true,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('llx', ColumnType::Smallint, [
				'notnull' => false,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('lly', ColumnType::Smallint, [
				'notnull' => false,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('created_at', ColumnType::Datetime, [
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->setPrimaryKey(['id']);
		}
		return $schema;
	}
}
