<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Policy rules are changed by reading a permission set and writing it back,
 * so it always comes from the database and never from a shared cache.
 *
 * @template-extends QBMapper<PermissionSet>
 */
class PermissionSetMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'libresign_permission_set');
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getById(int $id): PermissionSet {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		/** @var PermissionSet */
		return $this->findEntity($qb);
	}

	/**
	 * @param list<int> $ids
	 * @return list<PermissionSet>
	 */
	public function findByIds(array $ids): array {
		if ($ids === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		/** @var list<PermissionSet> */
		return $this->findEntities($qb);
	}
}
