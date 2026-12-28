<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\BackgroundJob\SignFileJob;
use OCA\Libresign\BackgroundJob\SignSingleFileJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reads the signing jobs still listed for a file.
 *
 * It reads the table directly. IJobList::getJobsIterator() builds every job
 * through the shared job service, which would overwrite the id of the job that
 * is running, and the job list then unlocks the wrong row after the job ends.
 */
class QueuedSigningJobs {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return list<array{id: int, signRequestId: int}> */
	public function forFile(int $fileId): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id', 'argument')
			->from('jobs')
			->where($qb->expr()->in('class', $qb->createNamedParameter(
				[SignFileJob::class, SignSingleFileJob::class],
				IQueryBuilder::PARAM_STR_ARRAY,
			)))
			->executeQuery();
		$jobs = [];
		while (($row = $result->fetch()) !== false) {
			$argument = json_decode((string)$row['argument'], true);
			if (is_array($argument)
				&& ($argument['fileId'] ?? null) === $fileId
				&& is_int($argument['signRequestId'] ?? null)) {
				$jobs[] = ['id' => (int)$row['id'], 'signRequestId' => $argument['signRequestId']];
			}
		}
		$result->closeCursor();
		return $jobs;
	}
}
