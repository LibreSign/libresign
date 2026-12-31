<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCP\Files\File as NextcloudFile;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

final class PublicationArtifactCleanup {
	public function __construct(
		private SessionStore $sessions,
		private FileMapper $files,
		private IRootFolder $rootFolder,
		private IUserManager $users,
		private PublicationLock $lock,
		private FileOwnerSession $ownerSession,
		private SignedFileWriter $writer,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return 'no_artifact'|'already_removed'|'absent'|'preserved'|'removed'
	 * @throws \OCP\Lock\LockedException when the session is being published or its PDF is being used
	 */
	public function discard(string $sessionId): string {
		return $this->lock->run($sessionId, function () use ($sessionId): string {
			$state = $this->sessions->inspectForOperator($sessionId);
			$artifact = $state['artifact'];
			if ($artifact === null) {
				return 'no_artifact';
			}
			if ($state['artifactRemoved']) {
				return 'already_removed';
			}
			if (!in_array($state['status'], [SessionState::COMPLETING->value, SessionState::FAILED->value], true)) {
				return 'preserved';
			}
			$owner = $this->users->get($artifact->ownerUid);
			$result = $owner instanceof IUser
				? $this->ownerSession->run($owner, fn (): string => $artifact instanceof SignedFileUpdate
					? $this->restore($artifact)
					: $this->remove($artifact))
				: $this->missingOwner($sessionId, $artifact->ownerUid);
			if ($state['status'] === SessionState::FAILED->value && in_array($result, ['absent', 'removed'], true)) {
				$this->sessions->recordArtifactRemoval($sessionId);
			} elseif ($state['status'] === SessionState::FAILED->value && $result === 'preserved') {
				$this->sessions->recordArtifactKept($sessionId);
			}
			return $result;
		});
	}

	/** @return 'absent' */
	private function missingOwner(string $sessionId, string $ownerUid): string {
		$this->logger->warning('The owner of an unpublished external signed PDF was not found; it is treated as removed', [
			'session' => $sessionId,
			'owner' => $ownerUid,
		]);
		return 'absent';
	}

	/** @return 'absent'|'preserved'|'removed' */
	private function restore(SignedFileUpdate $update): string {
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
		return $this->writer->replace($node, $update->sha256, $previous) ? 'removed' : 'preserved';
	}

	/** @return 'absent'|'preserved'|'removed' */
	private function remove(PublicationArtifact $artifact): string {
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
		// delete() takes the lock by itself; an edit saved right before it goes to the trash bin with the file.
		$node->delete();
		return 'removed';
	}
}
