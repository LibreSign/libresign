<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use Psr\Http\Message\StreamInterface;

/**
 * Request body that can be read only once.
 *
 * Guzzle's cURL handler resends a request when cURL ends without an error and
 * without a response, which happens when the provider drops the connection
 * in the middle of the response headers. It must rewind the body to do so, and
 * this body refuses, so the provider never receives the same POST twice.
 */
final class NonRewindableRequestBody implements StreamInterface {
	private int $position = 0;
	private bool $detached = false;

	public function __construct(
		#[\SensitiveParameter]
		private readonly string $contents,
	) {
	}

	#[\Override]
	public function __toString(): string {
		return $this->detached ? '' : substr($this->contents, $this->position);
	}

	#[\Override]
	public function close(): void {
		$this->detached = true;
	}

	#[\Override]
	public function detach() {
		$this->detached = true;
		return null;
	}

	#[\Override]
	public function getSize(): ?int {
		return $this->detached ? null : strlen($this->contents);
	}

	#[\Override]
	public function tell(): int {
		return $this->position;
	}

	#[\Override]
	public function eof(): bool {
		return $this->detached || $this->position >= strlen($this->contents);
	}

	#[\Override]
	public function isSeekable(): bool {
		return false;
	}

	#[\Override]
	public function seek(int $offset, int $whence = SEEK_SET): void {
		throw new \RuntimeException('The external signing request body cannot be rewound.');
	}

	#[\Override]
	public function rewind(): void {
		$this->seek(0);
	}

	#[\Override]
	public function isWritable(): bool {
		return false;
	}

	#[\Override]
	public function write(string $string): int {
		throw new \RuntimeException('The external signing request body is read-only.');
	}

	#[\Override]
	public function isReadable(): bool {
		return !$this->detached;
	}

	#[\Override]
	public function read(int $length): string {
		if ($this->detached || $length < 1) {
			return '';
		}
		$chunk = substr($this->contents, $this->position, $length);
		$this->position += strlen($chunk);
		return $chunk;
	}

	#[\Override]
	public function getContents(): string {
		$contents = $this->__toString();
		$this->position = strlen($this->contents);
		return $contents;
	}

	#[\Override]
	public function getMetadata(?string $key = null) {
		return $key === null ? [] : null;
	}
}
