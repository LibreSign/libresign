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

final class Version19009Date20261222120000 extends SimpleMigrationStep {
	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('libresign_ext_sign_session')) {
			throw new \LogicException('External signing sessions migration 19007 must run first');
		}
		$table = $schema->getTable('libresign_ext_sign_session');
		if ($table->hasColumn('timestamp_enc')) {
			return null;
		}
		$table->addColumn('timestamp_enc', Types::TEXT, [
			'length' => 16777215,
			'notnull' => false,
			'comment' => 'Encrypted document timestamp appended to the signed PDF, kept so that every publication attempt writes the same bytes',
		]);
		return $schema;
	}
}
