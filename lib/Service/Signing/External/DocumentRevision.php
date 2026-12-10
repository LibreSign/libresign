<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File as NextcloudFile;

final readonly class DocumentRevision {
	public function __construct(
		public NextcloudFile $node,
		#[\SensitiveParameter] public string $pdf,
		public string $revision,
	) {
	}

	public static function freshEntry(NextcloudFile $node): ICacheEntry {
		$entry = $node->getStorage()->getCache()->get($node->getInternalPath());
		if (!$entry instanceof ICacheEntry || (int)$entry->getId() !== $node->getId()) {
			throw new \DomainException('PDF node changed or no longer exists');
		}
		return $entry;
	}

	public function assertUnchanged(): void {
		if (self::freshEntry($this->node)->getEtag() !== $this->revision
			|| !hash_equals(hash('sha256', $this->pdf), hash('sha256', $this->node->getContent()))) {
			throw new \DomainException('Source document changed before publication');
		}
	}
}
