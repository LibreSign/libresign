<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\Files\File;

/** Server-owned identity of an artifact; older records may include a staging name. */
final readonly class PublicationArtifact {
	public function __construct(
		public int $nodeId,
		public int $folderId,
		public string $ownerUid,
		public string $stagingName,
		public string $finalName,
		public string $sha256,
	) {
		if ($nodeId < 1 || $folderId < 1 || $ownerUid === ''
			|| ($stagingName !== $finalName && preg_match('/^\.libresign-csc-[a-f0-9]{32}\.pdf$/D', $stagingName) !== 1)
			|| ($stagingName === $finalName && preg_match('/_signed_\d+_\d+_[a-f0-9]{32}\.pdf$/D', $finalName) !== 1)
			|| basename($finalName) !== $finalName || !str_ends_with($finalName, '.pdf')
			|| preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
			throw new \InvalidArgumentException('Invalid CSC publication artifact identity');
		}
	}

	public function matches(File $node): bool {
		return $node->getId() === $this->nodeId
			&& $node->getParent()->getId() === $this->folderId
			&& $node->getOwner()->getUID() === $this->ownerUid
			&& in_array($node->getName(), [$this->stagingName, $this->finalName], true)
			&& ($actual = $node->hash('sha256')) !== false
			&& hash_equals($this->sha256, $actual);
	}

	public static function decode(?string $json): ?self {
		if ($json === null) {
			return null;
		}
		$data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($data) || !is_int($data['nodeId'] ?? null)
			|| !is_int($data['folderId'] ?? null) || !is_string($data['ownerUid'] ?? null)
			|| !is_string($data['stagingName'] ?? null) || !is_string($data['finalName'] ?? null)
			|| !is_string($data['sha256'] ?? null)) {
			throw new \UnexpectedValueException('Invalid stored CSC artifact identity');
		}
		return new self($data['nodeId'], $data['folderId'], $data['ownerUid'],
			$data['stagingName'], $data['finalName'], $data['sha256']);
	}
}
