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
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Keep historical sessions while releasing expired, never-submitted slots. */
final class Version19010Date20261130235500 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('libresign_ext_sign_session');
		if ($table->hasColumn('active_request_id')) {
			return null;
		}
		$table->addColumn('active_request_id', Types::INTEGER, ['notnull' => false, 'comment' => 'Exclusive active SignRequest slot; null for released historical sessions']);
		// Legacy preparations have no trustworthy profile metadata: never
		// infer an idempotency match from a guessed default.
		$table->addColumn('signing_profile', Types::STRING, ['length' => 32, 'notnull' => false]);
		$table->dropIndex('ls_ext_ss_req_uidx');
		$table->addUniqueIndex(['active_request_id'], 'ls_ext_ss_active_req_uidx');
		return $schema;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('active_request_id', $qb->createFunction('sign_request_id'))
			->where($qb->expr()->isNull('active_request_id'))
			->executeStatement();
	}
}
