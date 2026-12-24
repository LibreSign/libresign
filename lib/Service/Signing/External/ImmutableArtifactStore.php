<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCP\Files\File as NextcloudFile;
use OCP\Files\Folder;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;

final class ImmutableArtifactStore {
	public function __construct(
		private IUserSession $userSession,
		private ILockingProvider $locking,
	) {
	}

	/**
	 * @param callable(PublicationArtifact): void $record
	 * @param null|callable(): void $assertStillPublishing
	 */
	public function ensure(
		NextcloudFile $source,
		int $fileId,
		int $requestId,
		#[\SensitiveParameter] string $content,
		?PublicationArtifact $journal,
		callable $record,
		?callable $assertStillPublishing = null,
	): NextcloudFile {
		$folder = $source->getParent();
		$ownerUid = $source->getOwner()?->getUID() ?? '';
		$hash = hash('sha256', $content);
		if ($journal === null) {
			$baseName = mb_strcut(pathinfo($source->getName(), PATHINFO_FILENAME), 0, 80, 'UTF-8');
			$journal = new PublicationArtifact($folder->getId(), $ownerUid,
				$baseName . '_signed_' . $fileId . '_' . $requestId . '_' . bin2hex(random_bytes(16)) . '.pdf', $hash);
			$record($journal);
		} elseif ($journal->folderId !== $folder->getId() || $journal->ownerUid !== $ownerUid
			|| !hash_equals($journal->sha256, $hash)) {
			throw new ExternalSigningPublicationClosedException('Recorded publication artifact does not belong to this document');
		}

		$lock = 'libresign/publication-artifact/' . md5($folder->getId() . '/' . $journal->name);
		$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		$currentUser = $this->userSession->getUser();
		$owner = $source->getOwner();
		try {
			if ($owner !== null && $currentUser?->getUID() !== $owner->getUID()) {
				$this->userSession->setVolatileActiveUser($owner);
			}
			if ($folder->nodeExists($journal->name)) {
				return $this->recorded($folder, $journal);
			}
			return $this->create($folder, $journal, $content, $assertStillPublishing);
		} finally {
			if ($owner !== null && $currentUser?->getUID() !== $owner->getUID()) {
				$this->userSession->setVolatileActiveUser($currentUser);
			}
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function recorded(Folder $folder, PublicationArtifact $journal): NextcloudFile {
		$node = $folder->get($journal->name);
		if (!$node instanceof NextcloudFile || !$journal->matches($node)) {
			throw new ExternalSigningPublicationClosedException('Another file already uses the recorded publication artifact name');
		}
		return $node;
	}

	private function create(
		Folder $folder,
		PublicationArtifact $journal,
		#[\SensitiveParameter] string $content,
		?callable $assertStillPublishing,
	): NextcloudFile {
		try {
			$created = $folder->newFile($journal->name, $content);
			if (!$journal->matches($created)) {
				throw new \DomainException('New publication artifact failed integrity verification');
			}
			if ($assertStillPublishing !== null) {
				$assertStillPublishing();
			}
			return $created;
		} catch (\Throwable $exception) {
			if ($folder->nodeExists($journal->name)) {
				$folder->get($journal->name)->delete();
			}
			throw $exception;
		}
	}
}
