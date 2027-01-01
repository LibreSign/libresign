<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * @package OCA\Libresign\DB
 * @template-extends QBMapper<FileType>
 */
class FileTypeMapper extends QBMapper {
	private array $types = [];

	public function __construct(
		IDBConnection $db,
		private IL10N $l,
	) {
		parent::__construct($db, 'libresign_file_type');
	}

	/**
	 * @param string $type
	 */
	public function getNameOfType($type): string {
		if (!isset($this->types[$type])) {
			$this->getTypes();
		}
		return $this->types[$type]['name'];
	}

	/**
	 * @param string $type
	 */
	public function getDescriptionOfType($type): string {
		if (!isset($this->types[$type])) {
			$this->getTypes();
		}
		return $this->types[$type]['description'];
	}

	public function getTypes(): array {
		if ($this->types === []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName());
			$cursor = $qb->executeQuery();

			$this->types['IDENTIFICATION'] = [
				'type' => 'IDENTIFICATION',
				// TRANSLATORS Display name of the LibreSign file type used for identity documents that signers upload for approval before signing.
				'name' => $this->l->t('Identification Document'),
				// TRANSLATORS Description of the LibreSign file type used for identity documents that signers upload for approval before signing.
				'description' => $this->l->t('Identification Document'),
			];
			while ($row = $cursor->fetchAssociative()) {
				$this->types[$row['type']] = $this->mapRowToEntity($row);
			}
		}
		return $this->types;
	}
}
