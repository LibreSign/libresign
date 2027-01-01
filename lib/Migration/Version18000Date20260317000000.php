<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version18000Date20260317000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('libresign_permission_set')) {
			$permissionSetTable = $schema->getTable('libresign_permission_set');
		} else {
			$permissionSetTable = $schema->createTable('libresign_permission_set');
			$permissionSetTable->addColumn('id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$permissionSetTable->addColumn('name', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$permissionSetTable->addColumn('description', ColumnType::Text, [
				'notnull' => false,
			]);
			$permissionSetTable->addColumn('scope_type', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$permissionSetTable->addColumn('enabled', ColumnType::Smallint, [
				'notnull' => true,
				'default' => 1,
			]);
			$permissionSetTable->addColumn('priority', ColumnType::Smallint, [
				'notnull' => true,
				'default' => 0,
			]);
			$permissionSetTable->addColumn('policy_json', ColumnType::Text, [
				'notnull' => true,
				'default' => '{}',
			]);
			$permissionSetTable->addColumn('created_at', ColumnType::Datetime, [
				'notnull' => true,
			]);
			$permissionSetTable->addColumn('updated_at', ColumnType::Datetime, [
				'notnull' => true,
			]);
			$permissionSetTable->setPrimaryKey(['id']);
			$permissionSetTable->addIndex(['scope_type'], 'ls_perm_set_scope_idx');
		}

		if (!$schema->hasTable('libresign_permission_set_binding')) {
			$table = $schema->createTable('libresign_permission_set_binding');
			$table->addColumn('id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('permission_set_id', ColumnType::Integer, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('target_type', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('target_id', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('created_at', ColumnType::Datetime, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['permission_set_id'], 'ls_perm_bind_set_idx');
			$table->addUniqueIndex(['target_type', 'target_id'], 'ls_perm_bind_target_uidx');
			$table->addForeignKeyConstraint($permissionSetTable, ['permission_set_id'], ['id'], [
				'onDelete' => 'CASCADE',
			]);
		}

		return $schema;
	}
}
