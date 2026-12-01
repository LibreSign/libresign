<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version19006Date20261130190000 extends SimpleMigrationStep {
	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		if ($schema->hasTable('libresign_id_docs')) {
			$table = $schema->getTable('libresign_id_docs');
			if (!$table->hasColumn('rejected_at')) {
				$table->addColumn('rejected_at', Types::DATETIME, ['notnull' => false]);
				$changed = true;
			}
			if (!$table->hasColumn('rejected_by')) {
				$table->addColumn('rejected_by', Types::STRING, ['notnull' => false, 'length' => 64]);
				$changed = true;
			}
			if (!$table->hasColumn('rejection_reason')) {
				$table->addColumn('rejection_reason', Types::STRING, ['notnull' => false, 'length' => 1024]);
				$changed = true;
			}
		}
		if (!$schema->hasTable('libresign_iddoc_lock')) {
			$table = $schema->createTable('libresign_iddoc_lock');
			$table->addColumn('bucket', Types::INTEGER, ['notnull' => true, 'unsigned' => true]);
			$table->setPrimaryKey(['bucket']);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
