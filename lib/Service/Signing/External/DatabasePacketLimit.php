<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\IDBConnection;

class DatabasePacketLimit {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function bytes(): ?int {
		if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_MYSQL) {
			return null;
		}
		$limit = $this->db->executeQuery('SELECT @@max_allowed_packet')->fetchOne();
		return is_numeric($limit) ? (int)$limit : null;
	}
}
