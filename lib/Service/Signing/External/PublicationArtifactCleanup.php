<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Files\File as NextcloudFile;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

final class PublicationArtifactCleanup {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
		private SessionStore $sessions,
		private FileMapper $files,
		private SignRequestMapper $signRequests,
		private IRootFolder $rootFolder,
		private IUserManager $users,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	/** @return 'no_artifact'|'already_removed'|'absent'|'preserved'|'removed' */
	public function discard(string $sessionId): string {
		$state = $this->sessions->inspectForOperator($sessionId);
		if ($state['artifact'] === null) {
			return 'no_artifact';
		}
		if ($state['artifactRemoved']) {
			return 'already_removed';
		}
		$fileId = $this->requestFileId($state['signRequestId']) ?? $this->updatedFileId($state['artifact']);
		return $this->atomic(function () use ($sessionId, $fileId): string {
			if ($fileId !== null) {
				try {
					$this->files->getByIdForUpdate($fileId);
				} catch (DoesNotExistException) {
					// The file row is gone while its signing request remains: there is nothing to lock.
				}
			}
			$state = $this->sessions->inspectForOperator($sessionId);
			$artifact = $state['artifact'];
			if ($artifact === null || $state['artifactRemoved']
				|| !in_array($state['status'], [SessionState::COMPLETING->value, SessionState::FAILED->value], true)) {
				return 'preserved';
			}
			$result = $artifact instanceof SignedFileUpdate ? $this->restoreAsOwner($sessionId, $artifact) : $this->removeAsOwner($sessionId, $artifact);
			if ($state['status'] === SessionState::FAILED->value && in_array($result, ['absent', 'removed'], true)) {
				$this->sessions->recordArtifactRemoval($sessionId);
			} elseif ($state['status'] === SessionState::FAILED->value && $result === 'preserved') {
				$this->sessions->recordArtifactKept($sessionId);
			}
			return $result;
		}, $this->db);
	}

	/** @return 'absent' */
	private function missingOwner(string $sessionId, string $ownerUid): string {
		$this->logger->warning('The owner of an unpublished external signed PDF was not found; it is treated as removed', [
			'session' => $sessionId,
			'owner' => $ownerUid,
		]);
		return 'absent';
	}

	private function updatedFileId(PublicationArtifact|SignedFileUpdate $artifact): ?int {
		if (!$artifact instanceof SignedFileUpdate) {
			return null;
		}
		try {
			return $this->files->getByNodeId($artifact->nodeId)->getId();
		} catch (DoesNotExistException) {
			return null;
		}
	}

	private function requestFileId(int $signRequestId): ?int {
		try {
			return (int)$this->signRequests->getById($signRequestId)->getFileId();
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return 'absent'|'preserved'|'removed' */
	private function restoreAsOwner(string $sessionId, SignedFileUpdate $update): string {
		$owner = $this->users->get($update->ownerUid);
		if ($owner === null) {
			return $this->missingOwner($sessionId, $update->ownerUid);
		}
		$currentUser = $this->userSession->getUser();
		$this->userSession->setVolatileActiveUser($owner);
		try {
			$node = $this->rootFolder->getUserFolder($update->ownerUid)->getFirstNodeById($update->nodeId);
			if (!$node instanceof NextcloudFile) {
				return 'absent';
			}
			$content = $node->getContent();
			if (hash_equals($update->previousSha256, hash('sha256', $content))) {
				return 'absent';
			}
			$previous = $update->previousContent($content);
			if ($previous === null) {
				return 'preserved';
			}
			$node->putContent($previous);
			return 'removed';
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}

	/** @return 'absent'|'preserved'|'removed' */
	private function removeAsOwner(string $sessionId, PublicationArtifact $artifact): string {
		$owner = $this->users->get($artifact->ownerUid);
		if ($owner === null) {
			return $this->missingOwner($sessionId, $artifact->ownerUid);
		}
		$currentUser = $this->userSession->getUser();
		$this->userSession->setVolatileActiveUser($owner);
		try {
			$folder = $this->rootFolder->getUserFolder($artifact->ownerUid)->getFirstNodeById($artifact->folderId);
			if (!$folder instanceof Folder || !$folder->nodeExists($artifact->name)) {
				return 'absent';
			}
			$node = $folder->get($artifact->name);
			if (!$node instanceof NextcloudFile || $this->files->countByNodeId($node->getId()) !== 0) {
				return 'preserved';
			}
			$node->lock(ILockingProvider::LOCK_SHARED);
			try {
				$unchanged = $artifact->matches($node);
			} finally {
				$node->unlock(ILockingProvider::LOCK_SHARED);
			}
			if (!$unchanged) {
				return 'preserved';
			}
			$node->delete();
			return 'removed';
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}
}
