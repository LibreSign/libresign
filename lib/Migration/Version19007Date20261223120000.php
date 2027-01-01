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
 * Let signers left in draft by the status backfill in v12.2.0 and v13.0.0 sign again.
 *
 * Version15000Date20251209000000 made unsigned requests able to sign only on
 * files that were waiting for their first signature. On a file that was already
 * partially signed during the upgrade, the other signers kept the draft status,
 * so they cannot sign even though they were sent the request.
 *
 * Only repair unsigned signers on partially signed files without an ordered
 * flow. Later versions could also remind deliberately drafted signers, so
 * require a notification before signer statuses shipped on 2026-02-17 UTC.
 * Leave ambiguous requests for the requester to release manually.
 */
final class Version19007Date20261223120000 extends SimpleMigrationStep {
	private const int CHUNK = 500;
	private const int SIGNER_STATUS_RELEASE = 1771286400; // 2026-02-17 00:00 UTC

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
			$output->info(sprintf('Signers able to sign again after the status backfill in v12.2.0 and v13.0.0: %d', count($ids)));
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
			->andWhere($qb->expr()->eq('f.status', $qb->createNamedParameter(FileStatus::PARTIAL_SIGNED->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('f.signature_flow', $qb->createNamedParameter(SignatureFlow::NUMERIC_ORDERED_NUMERIC, IQueryBuilder::PARAM_INT)))
			->orderBy('sr.id');

		$ids = [];
		$result = $qb->executeQuery();
		try {
			while (($row = $result->fetchAssociative()) !== false) {
				if ($this->wasNotifiedBeforeSignerStatuses($row['metadata'])) {
					$ids[] = (int)$row['id'];
				}
			}
		} finally {
			$result->closeCursor();
		}
		return $ids;
	}

	private function wasNotifiedBeforeSignerStatuses(mixed $metadata): bool {
		if (!is_string($metadata) || $metadata === '') {
			return false;
		}
		$decoded = json_decode($metadata, true);
		if (!is_array($decoded['notify'] ?? null)) {
			return false;
		}
		foreach ($decoded['notify'] as $notification) {
			$date = $notification['date'] ?? null;
			if (is_int($date) && $date > 0 && $date < self::SIGNER_STATUS_RELEASE) {
				return true;
			}
		}
		return false;
	}
}
