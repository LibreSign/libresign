<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

final readonly class SignedFileUpdate implements \JsonSerializable {
	public function __construct(
		public int $nodeId,
		public string $ownerUid,
		public int $previousLength,
		public string $previousSha256,
		public string $sha256,
	) {
		if ($nodeId < 1 || $ownerUid === '' || strlen($ownerUid) > 64 || $previousLength < 1
			|| preg_match('/^[a-f0-9]{64}$/D', $previousSha256) !== 1
			|| preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
			throw new \InvalidArgumentException('Invalid signed file update identity');
		}
	}

	public function previousContent(#[\SensitiveParameter] string $signedContent): ?string {
		if (strlen($signedContent) <= $this->previousLength || !hash_equals($this->sha256, hash('sha256', $signedContent))) {
			return null;
		}
		$previous = substr($signedContent, 0, $this->previousLength);
		return hash_equals($this->previousSha256, hash('sha256', $previous)) ? $previous : null;
	}

	/** @return array{nodeId:int,ownerUid:string,previousLength:int,previousSha256:string,sha256:string} */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'nodeId' => $this->nodeId,
			'ownerUid' => $this->ownerUid,
			'previousLength' => $this->previousLength,
			'previousSha256' => $this->previousSha256,
			'sha256' => $this->sha256,
		];
	}

	/** @param array<mixed> $data */
	public static function fromArray(array $data): self {
		if (!is_int($data['nodeId'] ?? null) || !is_string($data['ownerUid'] ?? null)
			|| !is_int($data['previousLength'] ?? null) || !is_string($data['previousSha256'] ?? null)
			|| !is_string($data['sha256'] ?? null)) {
			throw new \UnexpectedValueException('Invalid stored signed file update identity');
		}
		return new self($data['nodeId'], $data['ownerUid'], $data['previousLength'], $data['previousSha256'], $data['sha256']);
	}
}
