<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCA\Libresign\AppInfo\Application;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version13000Date20250117140000 extends SimpleMigrationStep {
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('libresign_crl')) {
			$table = $schema->createTable('libresign_crl');

			$table->addColumn('id', ColumnType::Bigint, [
				'autoincrement' => true,
				'unsigned' => true,
			]);

			$table->addColumn('serial_number', ColumnType::Bigint, [
				'unsigned' => true,
			]);

			$table->addColumn('owner', ColumnType::String, [
				'length' => 255,
			]);

			$table->addColumn('revoked_by', ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);

			$table->addColumn('reason_code', ColumnType::Smallint, [
				'notnull' => false,
				'unsigned' => true,
			]);

			$table->addColumn('revoked_at', ColumnType::Datetime, [
				'notnull' => false,
			]);

			$table->addColumn('invalidity_date', ColumnType::Datetime, [
				'notnull' => false,
			]);

			$table->addColumn('issued_at', ColumnType::Datetime, [
			]);

			$table->addColumn('valid_to', ColumnType::Datetime, [
				'notnull' => false,
			]);

			$table->addColumn('status', ColumnType::String, [
				'length' => 32,
				'default' => 'issued',
			]);

			$table->addColumn('crl_number', ColumnType::Bigint, [
				'notnull' => false,
				'unsigned' => true,
			]);

			$table->addColumn('comment', ColumnType::Text, [
				'notnull' => false,
			]);

			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['serial_number'], 'libresign_crl_serial_uk');
			$table->addIndex(['status'], 'libresign_crl_status_idx');
			$table->addIndex(['valid_to'], 'libresign_crl_valid_to_idx');
			$table->addIndex(['reason_code'], 'libresign_crl_reason_code_idx');
		}

		$this->appConfig->deleteKey(Application::APP_ID, 'authkey');

		return $schema;
	}
}
