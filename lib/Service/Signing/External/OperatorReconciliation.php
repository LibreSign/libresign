<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

final class OperatorReconciliation {
	public function __construct(
		private SessionStore $sessions,
		private SessionLock $lock,
	) {
	}

	/** @return array{items:list<array{id:string,signRequestId:int,integrationId:string,revision:int,status:string}>,nextCursor:?int} */
	public function list(?string $integrationId, int $after): array {
		return $this->sessions->listForOperator($integrationId, $after);
	}

	/** @return array{id:string,signRequestId:int,integrationId:string,revision:int,status:string,operationId:?string,attemptStatus:?string} */
	public function inspect(string $id): array {
		return $this->sessions->inspectForOperator($id);
	}

	public function abandon(string $id, int $revision): void {
		$this->lock->run($id, fn () => $this->sessions->abandonForOperator($id, $revision));
	}
}
