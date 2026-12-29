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

final class ImmutableArtifactStore {
	public function __construct(
		private FileOwnerSession $ownerSession,
	) {
	}

	/** @param callable(PublicationArtifact): void $record */
	public function ensure(
		NextcloudFile $source,
		int $fileId,
		int $requestId,
		#[\SensitiveParameter] string $content,
		?PublicationArtifact $journal,
		callable $record,
	): NextcloudFile {
		$folder = $source->getParent();
		$ownerUid = $source->getOwner()?->getUID() ?? '';
		$hash = hash('sha256', $content);
		if (!$journal instanceof \OCA\Libresign\Service\Signing\External\PublicationArtifact) {
			$baseName = mb_strcut(pathinfo($source->getName(), PATHINFO_FILENAME), 0, 80, 'UTF-8');
			$journal = new PublicationArtifact($folder->getId(), $ownerUid,
				$baseName . '_signed_' . $fileId . '_' . $requestId . '_' . bin2hex(random_bytes(16)) . '.pdf', $hash);
			$record($journal);
		} elseif ($journal->folderId !== $folder->getId() || $journal->ownerUid !== $ownerUid
			|| !hash_equals($journal->sha256, $hash)) {
			throw new ExternalSigningPublicationClosedException('Recorded publication artifact does not belong to this document');
		}

		return $this->ownerSession->run($source->getOwner(), fn (): NextcloudFile => $folder->nodeExists($journal->name)
			? $this->recorded($folder, $journal)
			: $this->create($folder, $journal, $content));
	}

	private function recorded(Folder $folder, PublicationArtifact $journal): NextcloudFile {
		$node = $folder->get($journal->name);
		if (!$node instanceof NextcloudFile || !$journal->matches($node)) {
			throw new ExternalSigningPublicationClosedException('Another file already uses the recorded publication artifact name');
		}
		return $node;
	}

	private function create(Folder $folder, PublicationArtifact $journal, #[\SensitiveParameter] string $content): NextcloudFile {
		try {
			$created = $folder->newFile($journal->name, $content);
		} catch (\Throwable $exception) {
			if ($folder->nodeExists($journal->name)) {
				$folder->get($journal->name)->delete();
			}
			throw $exception;
		}
		if (!$journal->matches($created)) {
			// Somebody may have edited it already, so it is kept.
			throw new \DomainException('New publication artifact failed integrity verification');
		}
		return $created;
	}
}
