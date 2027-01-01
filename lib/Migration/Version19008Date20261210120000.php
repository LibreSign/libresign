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

final class Version19008Date20261210120000 extends SimpleMigrationStep {
	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('libresign_ext_sign_session')) {
			throw new \LogicException('External signing sessions migration 19007 must run first');
		}
		$table = $schema->getTable('libresign_ext_sign_session');
		if ($table->hasColumn('publication_artifact')) {
			return null;
		}
		$table->addColumn('publication_artifact', ColumnType::Text, [
			'notnull' => false,
			'comment' => 'Folder, owner, file name and SHA-256 of the signed PDF, recorded before the file is created',
		]);
		return $schema;
	}
}
