<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Service\FolderService;
use OCP\Files\File;
use OCP\IUserManager;
use OCP\IUserSession;

/** Explicit local operator intervention; never reachable from signer APIs. */
final class OperatorReconciliation {
	public function __construct(
		private SessionStore $sessions,
		private SessionLock $lock,
		private FileMapper $files,
		private FolderService $folders,
		private IUserManager $users,
		private IUserSession $userSession,
	) {
	}

	/** @return array{items:list<array{id:string,signRequestId:int,integrationId:string,revision:int,status:string}>,nextCursor:?int} */
	public function list(?string $integrationId, int $after): array {
		return $this->sessions->listForOperator($integrationId, $after);
	}

	/** @return array{id:string,signRequestId:int,integrationId:string,revision:int,status:string,operationId:?string,attemptStatus:?string,artifact:?PublicationArtifact,artifactRemoved:bool} */
	public function inspect(string $id): array {
		return $this->sessions->inspectForOperator($id);
	}

	/**
	 * The operator must have exhausted recovery and confirmed that all file
	 * writers are stopped before deleting a user-visible artifact. Nextcloud's
	 * node deletion API has no compare-and-delete precondition.
	 *
	 * @return 'no_journal'|'removed'|'already_removed'|'absent_or_unreadable'
	 */
	public function abandon(string $id, int $revision, bool $writersStopped): string {
		return $this->lock->run($id, function () use ($id, $revision, $writersStopped): string {
			$state = $this->sessions->inspectForOperator($id);
			$artifact = $state['artifact'];
			if ($artifact !== null && !$state['artifactRemoved'] && !$writersStopped) {
				throw new \DomainException('Stop HTTP, background jobs and external storage writers before discarding a publication artifact');
			}
			// Close the session before touching the file. A crash after closing
			// leaves the same journal available to the operator for another cleanup.
			$this->sessions->abandonForOperator($id, $revision);
			if ($artifact === null) {
				return 'no_journal';
			}
			if ($state['artifactRemoved']) {
				return 'already_removed';
			}
			return $this->discardArtifact($id, $artifact);
		});
	}

	/** @return 'removed'|'absent_or_unreadable' */
	private function discardArtifact(string $id, PublicationArtifact $artifact): string {
		if ($this->files->countByNodeId($artifact->nodeId) !== 0) {
			throw new \DomainException('CSC artifact is referenced by a LibreSign document; preserving it');
		}
		$owner = $this->users->get($artifact->ownerUid);
		if ($owner === null) {
			throw new \DomainException('CSC artifact owner is unavailable; preserving it');
		}
		$currentUser = $this->userSession->getUser();
		$this->userSession->setVolatileActiveUser($owner);
		try {
			$node = $this->folders->getReadableNodeById($artifact->ownerUid, $artifact->nodeId);
			if ($node === null) {
				return 'absent_or_unreadable';
			}
			if (!$node instanceof File || !$artifact->matches($node)) {
				throw new \DomainException('CSC artifact has been moved, replaced or modified; preserving it');
			}
			if ($this->files->countByNodeId($artifact->nodeId) !== 0) {
				throw new \DomainException('CSC artifact is referenced by a LibreSign document; preserving it');
			}
			$node->delete();
			if ($this->folders->getReadableNodeById($artifact->ownerUid, $artifact->nodeId) !== null) {
				throw new \DomainException('CSC artifact deletion was not confirmed');
			}
			$this->sessions->auditOperatorArtifactRemoval($id);
			return 'removed';
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}
}
