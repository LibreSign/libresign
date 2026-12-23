<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Let signers left in draft by the 15.0 status backfill sign again.
 *
 * Version15000Date20251209000000 made unsigned requests able to sign only on
 * files that were waiting for their first signature. On a file that was already
 * partially signed during the upgrade, the other signers kept the draft status,
 * so they cannot sign even though they were sent the request.
 *
 * A request is repaired only when nothing current can explain the draft status:
 * it was notified (only requests able to sign are), it is unsigned, it belongs
 * to a sent file without an ordered flow (the only flow that keeps signers
 * waiting) and its participant is a signer.
 */
final class Version19007Date20261223120000 extends SimpleMigrationStep {
	private const CHUNK = 500;

	public function __construct(
		private IDBConnection $connection,
	) {
	}

	/** @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$ids = $this->findStuckSigners();
		foreach (array_chunk($ids, self::CHUNK) as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$qb->update('libresign_sign_request')
				->set('status', $qb->createNamedParameter(SignRequestStatus::ABLE_TO_SIGN->value, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				// Changed since it was read: leave it.
				->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(SignRequestStatus::DRAFT->value, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->isNull('signed'))
				->executeStatement();
		}
		if ($ids !== []) {
			$output->info(sprintf('Signers able to sign again after the 15.0 status backfill: %d', count($ids)));
		}
	}

	/** @return list<int> */
	private function findStuckSigners(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('sr.id', 'sr.metadata')
			->from('libresign_sign_request', 'sr')
			->join('sr', 'libresign_file', 'f', $qb->expr()->eq('f.id', 'sr.file_id'))
			->where($qb->expr()->eq('sr.status', $qb->createNamedParameter(SignRequestStatus::DRAFT->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('sr.signed'))
			->andWhere($qb->expr()->eq('sr.participant_role', $qb->createNamedParameter(ParticipantRole::SIGNER->value)))
			->andWhere($qb->expr()->in('f.status', $qb->createNamedParameter([
				FileStatus::ABLE_TO_SIGN->value,
				FileStatus::PARTIAL_SIGNED->value,
			], IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->neq('f.signature_flow', $qb->createNamedParameter(SignatureFlow::NUMERIC_ORDERED_NUMERIC, IQueryBuilder::PARAM_INT)))
			->orderBy('sr.id');

		$ids = [];
		$result = $qb->executeQuery();
		try {
			while (($row = $result->fetch()) !== false) {
				if ($this->wasNotified($row['metadata'])) {
					$ids[] = (int)$row['id'];
				}
			}
		} finally {
			$result->closeCursor();
		}
		return $ids;
	}

	private function wasNotified(mixed $metadata): bool {
		if (!is_string($metadata) || $metadata === '') {
			return false;
		}
		$decoded = json_decode($metadata, true);
		return is_array($decoded) && is_array($decoded['notify'] ?? null) && $decoded['notify'] !== [];
	}
}
