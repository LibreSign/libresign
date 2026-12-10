<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\PublicationArtifactNotRecordedException;
use OCP\Files\File as NextcloudFile;
use OCP\Files\Folder;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;

/**
 * Publish a session-specific artifact under a fresh server-generated name.
 * Recovery reuses a verified node rather than moving it onto another path.
 */
final class ImmutableArtifactStore {
	public function __construct(
		private IUserSession $userSession,
		private ILockingProvider $locking,
	) {
	}

	/** @param callable(PublicationArtifact): void $record */
	public function ensure(
		NextcloudFile $source,
		string $sessionId,
		int $fileId,
		int $requestId,
		#[\SensitiveParameter] string $content,
		string $hash,
		?PublicationArtifact $journal,
		callable $record,
	): NextcloudFile {
		if (preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1) {
			throw new \DomainException('Invalid CSC publication session identifier');
		}
		$name = mb_strcut(pathinfo($source->getName(), PATHINFO_FILENAME), 0, 80, 'UTF-8');
		$prefix = $name . '_signed_' . $fileId . '_' . $requestId . '_';
		$legacyFilename = $prefix . substr($sessionId, 0, 12) . '.pdf';
		$folder = $source->getParent();
		// Serialize concurrent CSC publications of this session. Nextcloud
		// separately locks filesystem writes.
		$lock = hash('sha256', 'libresign/csc-publication:' . $folder->getId() . ':' . $legacyFilename);
		$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if ($journal === null && $folder->nodeExists($legacyFilename)) {
				// A legacy matching file can be reused, but is not owned by a
				// new journal and must never be automatically deleted.
				return $this->matchingArtifact($folder, $legacyFilename, $hash);
			}
			$owner = $source->getOwner();
			$currentUser = $this->userSession->getUser();
			if ($currentUser?->getUID() !== $owner->getUID()) {
				$this->userSession->setVolatileActiveUser($owner);
			}
			try {
				if ($journal !== null) {
					return $this->resumeArtifact($folder, $journal, $prefix, $legacyFilename, $hash);
				}
				// Node::move() may replace an existing destination. Never move
				// to a predictable path: allocate the final name with independent
				// random entropy, and recover the exact node after journaling.
				$filename = $prefix . bin2hex(random_bytes(16)) . '.pdf';
				if ($folder->nodeExists($filename)) {
					throw new \DomainException('CSC artifact allocation collided with an existing file');
				}
				$retainArtifact = false;
				try {
					$created = $folder->newFile($filename, $content);
					if (!hash_equals($hash, hash('sha256', $created->getContent()))) {
						throw new \DomainException('New CSC publication artifact failed integrity verification');
					}
					$journal = new PublicationArtifact($created->getId(), $folder->getId(),
						$created->getOwner()->getUID(), $filename, $filename, $hash);
					$retainArtifact = true;
					try {
						$record($journal);
					} catch (PublicationArtifactNotRecordedException $e) {
						$retainArtifact = false;
						// Preserve the controller's original conflict/error mapping.
						throw $e->getPrevious() ?? $e;
					}
					return $this->resumeArtifact($folder, $journal, $prefix, $legacyFilename, $hash);
				} finally {
					// Preserve the node when the journal may have committed.
					if (!$retainArtifact && $folder->nodeExists($filename)) {
						$node = $folder->get($filename);
						if ($journal === null || ($node instanceof NextcloudFile && $journal->matches($node))) {
							$node->delete();
						}
					}
				}
			} finally {
				if ($currentUser?->getUID() !== $owner->getUID()) {
					$this->userSession->setVolatileActiveUser($currentUser);
				}
			}
		} finally {
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function resumeArtifact(Folder $folder, PublicationArtifact $journal, string $prefix, string $legacyFilename, string $hash): NextcloudFile {
		$expectedName = $journal->finalName === $legacyFilename
			|| (str_starts_with($journal->finalName, $prefix)
				&& preg_match('/^[a-f0-9]{32}\.pdf$/D', substr($journal->finalName, strlen($prefix))) === 1);
		if ($journal->folderId !== $folder->getId() || !$expectedName
			|| !hash_equals($journal->sha256, $hash)) {
			throw new \DomainException('CSC publication journal does not match the current source');
		}
		$node = $folder->getFirstNodeById($journal->nodeId);
		if (!$node instanceof NextcloudFile || !$journal->matches($node)) {
			throw new \DomainException('Recorded CSC publication artifact is unavailable or modified');
		}
		// Legacy journals may refer to a staging node. Keep that node at
		// its recorded path rather than risking replacement during a move.
		return $node;
	}

	private function matchingArtifact(Folder $folder, string $filename, string $hash): NextcloudFile {
		$existing = $folder->get($filename);
		if (!$existing instanceof NextcloudFile || !hash_equals($hash, hash('sha256', $existing->getContent()))) {
			throw new \DomainException('Existing CSC publication artifact does not match the validated PDF');
		}
		return $existing;
	}
}
