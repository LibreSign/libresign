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
 * Publish an immutable, session-specific artifact. Existing bytes are never
 * overwritten, including when recovering an interrupted database commit.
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
		$name = substr(pathinfo($source->getName(), PATHINFO_FILENAME), 0, 80);
		$filename = $name . '_signed_' . $fileId . '_' . $requestId . '_' . substr($sessionId, 0, 12) . '.pdf';
		$folder = $source->getParent();
		// Serialize concurrent CSC publications of the same deterministic name.
		// This application lock is separate from the filesystem locks that
		// Nextcloud itself takes during newFile() and move().
		$lock = hash('sha256', 'libresign/csc-publication:' . $folder->getId() . ':' . $filename);
		$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if ($journal === null && $folder->nodeExists($filename)) {
				// A legacy matching file can be reused, but is not owned by a
				// new journal and must never be automatically deleted.
				return $this->matchingArtifact($folder, $filename, $hash);
			}
			$owner = $source->getOwner();
			$currentUser = $this->userSession->getUser();
			if ($currentUser?->getUID() !== $owner->getUID()) {
				$this->userSession->setVolatileActiveUser($owner);
			}
			try {
				if ($journal !== null) {
					return $this->resumeArtifact($folder, $journal, $filename, $hash);
				}
				// A crash after the journal commit can be recovered by node ID,
				// regardless of whether the final rename took place.
				$stagingName = '.libresign-csc-' . bin2hex(random_bytes(16)) . '.pdf';
				$retainStaging = false;
				try {
					$staged = $folder->newFile($stagingName, $content);
					if (!hash_equals($hash, hash('sha256', $staged->getContent()))) {
						throw new \DomainException('New CSC publication artifact failed integrity verification');
					}
					$journal = new PublicationArtifact($staged->getId(), $folder->getId(),
						$staged->getOwner()->getUID(), $stagingName, $filename, $hash);
					$retainStaging = true;
					try {
						$record($journal);
					} catch (PublicationArtifactNotRecordedException $e) {
						$retainStaging = false;
						// Preserve the controller's original conflict/error mapping.
						throw $e->getPrevious() ?? $e;
					}
					return $this->resumeArtifact($folder, $journal, $filename, $hash);
				} finally {
					// Preserve the node when the journal may have committed.
					if (!$retainStaging && $folder->nodeExists($stagingName)) {
						$node = $folder->get($stagingName);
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

	private function resumeArtifact(Folder $folder, PublicationArtifact $journal, string $filename, string $hash): NextcloudFile {
		if ($journal->folderId !== $folder->getId() || $journal->finalName !== $filename
			|| !hash_equals($journal->sha256, $hash)) {
			throw new \DomainException('CSC publication journal does not match the current source');
		}
		$node = $folder->getFirstNodeById($journal->nodeId);
		if (!$node instanceof NextcloudFile || !$journal->matches($node)) {
			throw new \DomainException('Recorded CSC publication artifact is unavailable or modified');
		}
		if ($node->getName() === $filename) {
			return $node;
		}
		if ($folder->nodeExists($filename)) {
			throw new \DomainException('CSC publication destination already exists');
		}
		$moved = $node->move($folder->getPath() . '/' . $filename);
		if (!$moved instanceof NextcloudFile || !$journal->matches($moved) || $moved->getName() !== $filename) {
			throw new \DomainException('Moved CSC artifact does not match the publication journal');
		}
		return $moved;
	}

	private function matchingArtifact(Folder $folder, string $filename, string $hash): NextcloudFile {
		$existing = $folder->get($filename);
		if (!$existing instanceof NextcloudFile || !hash_equals($hash, hash('sha256', $existing->getContent()))) {
			throw new \DomainException('Existing CSC publication artifact does not match the validated PDF');
		}
		return $existing;
	}
}
