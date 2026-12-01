<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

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

	public function ensure(
		NextcloudFile $source,
		string $sessionId,
		int $fileId,
		int $requestId,
		#[\SensitiveParameter] string $content,
		string $hash,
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
			if ($folder->nodeExists($filename)) {
				return $this->matchingArtifact($folder, $filename, $hash);
			}
			$owner = $source->getOwner();
			$currentUser = $this->userSession->getUser();
			if ($currentUser?->getUID() !== $owner->getUID()) {
				$this->userSession->setVolatileActiveUser($owner);
			}
			// An interrupted write must never poison the deterministic name.
			// Only the randomly named staging file belongs to this attempt.
			$stagingName = '.libresign-csc-' . bin2hex(random_bytes(16)) . '.pdf';
			try {
				$staged = $folder->newFile($stagingName, $content);
				if (!hash_equals($hash, hash('sha256', $staged->getContent()))) {
					throw new \DomainException('New CSC publication artifact failed integrity verification');
				}
				if ($folder->nodeExists($filename)) {
					return $this->matchingArtifact($folder, $filename, $hash);
				}
				$staged->move($folder->getPath() . '/' . $filename);
				return $this->matchingArtifact($folder, $filename, $hash);
			} finally {
				try {
					if ($folder->nodeExists($stagingName)) {
						$folder->get($stagingName)->delete();
					}
				} finally {
					if ($currentUser?->getUID() !== $owner->getUID()) {
						$this->userSession->setVolatileActiveUser($currentUser);
					}
				}
			}
		} finally {
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function matchingArtifact(Folder $folder, string $filename, string $hash): NextcloudFile {
		$existing = $folder->get($filename);
		if (!$existing instanceof NextcloudFile || !hash_equals($hash, hash('sha256', $existing->getContent()))) {
			throw new \DomainException('Existing CSC publication artifact does not match the validated PDF');
		}
		return $existing;
	}
}
