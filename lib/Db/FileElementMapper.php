<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Class FileElementsMapper
 *
 * @package OCA\Libresign\DB
 * @template-extends QBMapper<FileElement>
 */
class FileElementMapper extends QBMapper {
	/** @var FileElement[][] */
	private array $cache = [];

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'libresign_file_element');
	}

	/**
	 * @return FileElement[]
	 */
	public function getByFileId(int $fileId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('fe.*')
			->from($this->getTableName(), 'fe')
			->where(
				$qb->expr()->eq('fe.file_id', $qb->createNamedParameter($fileId))
			);

		/** @var FileElement[] */
		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $fileIds
	 * @return FileElement[]
	 */
	public function getByFileIds(array $fileIds): array {
		if ($fileIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();

		$qb->select('fe.*')
			->from($this->getTableName(), 'fe')
			->where(
				$qb->expr()->in('fe.file_id', $qb->createNamedParameter($fileIds, IQueryBuilder::PARAM_INT_ARRAY))
			);

		/** @var FileElement[] */
		return $this->findEntities($qb);
	}

	/**
	 * @return FileElement[]
	 */
	public function getByFileIdAndSignRequestId(int $fileId, ?int $signRequestId, bool $forUpdate = false): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('fe.*')
			->from($this->getTableName(), 'fe')
			->where(
				$qb->expr()->eq('fe.file_id', $qb->createNamedParameter($fileId))
			);
		if ($forUpdate && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
			// A batch may already have a repeatable-read snapshot from before the signer lock.
			$qb->forUpdate();
		}
		if ($signRequestId) {
			$qb->andWhere(
				$qb->expr()->eq('fe.sign_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT))
			);
		}

		/** @var FileElement[] */
		return $this->findEntities($qb);
	}

	public function getById(int $id): FileElement {
		if (!isset($this->cache['documentElementId'][$id])) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('fe.*')
				->from($this->getTableName(), 'fe')
				->where(
					$qb->expr()->eq('fe.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
				);

			$this->cache['documentElementId'][$id] = $this->findEntity($qb);
		}
		return $this->cache['documentElementId'][$id];
	}
}
