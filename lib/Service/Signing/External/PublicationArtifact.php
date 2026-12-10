<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\Files\File;

final readonly class PublicationArtifact implements \JsonSerializable {
	public function __construct(
		public int $folderId,
		public string $ownerUid,
		public string $name,
		public string $sha256,
	) {
		if ($folderId < 1 || $ownerUid === '' || strlen($ownerUid) > 64
			|| strlen($name) > 255 || basename($name) !== $name
			|| preg_match('/_signed_\d+_\d+_[a-f0-9]{32}\.pdf$/D', $name) !== 1
			|| preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
			throw new \InvalidArgumentException('Invalid publication artifact identity');
		}
	}

	public function matches(File $node): bool {
		return $node->getParent()->getId() === $this->folderId
			&& $node->getOwner()?->getUID() === $this->ownerUid
			&& $node->getName() === $this->name
			&& ($actual = $node->hash('sha256')) !== false
			&& hash_equals($this->sha256, $actual);
	}

	/** @return array{folderId:int,ownerUid:string,name:string,sha256:string} */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'folderId' => $this->folderId,
			'ownerUid' => $this->ownerUid,
			'name' => $this->name,
			'sha256' => $this->sha256,
		];
	}

	public static function decode(?string $json): ?self {
		if ($json === null || $json === '') {
			return null;
		}
		$data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		if (!is_array($data) || !is_int($data['folderId'] ?? null) || !is_string($data['ownerUid'] ?? null)
			|| !is_string($data['name'] ?? null) || !is_string($data['sha256'] ?? null)) {
			throw new \UnexpectedValueException('Invalid stored publication artifact identity');
		}
		return new self($data['folderId'], $data['ownerUid'], $data['name'], $data['sha256']);
	}
}
