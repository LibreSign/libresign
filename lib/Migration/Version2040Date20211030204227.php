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
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Auto-generated migration step: Please modify to your needs!
 */
class Version2040Date20211030204227 extends SimpleMigrationStep {
	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ISchemaWrapper {
		$schema = $schemaClosure();
		/** @var ITable */
		$libresignFile = $schema->getTable('libresign_file');
		if (!$libresignFile->hasColumn('status')) {
			$libresignFile->dropColumn('enabled');
			$libresignFile->addColumn('status', ColumnType::Smallint, [
				'notnull' => true,
				'length' => 1,
			]);
		}
		$libresignFileUser = $schema->getTable('libresign_file_user');
		if (!$libresignFileUser->hasColumn('code')) {
			$libresignFileUser->addColumn('code', ColumnType::String, [
				'notnull' => false,
				'length' => 256,
			]);
		}
		return $schema;
	}
}
