<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use Psr\Http\Message\StreamInterface;

/**
 * Response sink that refuses to grow past a byte limit.
 *
 * cURL aborts the transfer as soon as a write returns fewer bytes than it was
 * given, so returning 0 for the chunk that would cross the limit stops the
 * download without buffering the excess. The limit applies to the decoded
 * body, so compressed responses cannot expand past it either.
 */
final class BoundedResponseSink implements StreamInterface {
	/** @var resource|null */
	private $resource;
	private int $written = 0;
	private bool $overflowed = false;

	public function __construct(
		private readonly int $limitBytes,
	) {
		$resource = fopen('php://temp', 'w+b');
		if ($resource === false) {
			throw new \RuntimeException('Could not open the response buffer.');
		}
		$this->resource = $resource;
	}

	public function hasOverflowed(): bool {
		return $this->overflowed;
	}

	#[\Override]
	public function write(string $string): int {
		if (strlen($string) > $this->limitBytes - $this->written) {
			$this->overflowed = true;
			return 0;
		}
		$count = fwrite($this->resource(), $string);
		if ($count === false) {
			throw new \RuntimeException('Could not buffer the response.');
		}
		$this->written += $count;
		return $count;
	}

	#[\Override]
	public function __toString(): string {
		if ($this->resource === null) {
			return '';
		}
		rewind($this->resource);
		return (string)stream_get_contents($this->resource);
	}

	#[\Override]
	public function close(): void {
		if ($this->resource !== null) {
			fclose($this->resource);
			$this->resource = null;
		}
	}

	#[\Override]
	public function detach() {
		$resource = $this->resource;
		$this->resource = null;
		return $resource;
	}

	#[\Override]
	public function getSize(): ?int {
		return $this->resource === null ? null : $this->written;
	}

	#[\Override]
	public function tell(): int {
		$position = ftell($this->resource());
		if ($position === false) {
			throw new \RuntimeException('Could not read the response buffer position.');
		}
		return $position;
	}

	#[\Override]
	public function eof(): bool {
		return $this->resource === null || feof($this->resource);
	}

	#[\Override]
	public function isSeekable(): bool {
		return $this->resource !== null;
	}

	#[\Override]
	public function seek(int $offset, int $whence = SEEK_SET): void {
		if (fseek($this->resource(), $offset, $whence) !== 0) {
			throw new \RuntimeException('Could not seek the response buffer.');
		}
	}

	#[\Override]
	public function rewind(): void {
		$this->seek(0);
	}

	#[\Override]
	public function isWritable(): bool {
		return $this->resource !== null;
	}

	#[\Override]
	public function isReadable(): bool {
		return $this->resource !== null;
	}

	#[\Override]
	public function read(int $length): string {
		if ($length < 1) {
			return '';
		}
		$data = fread($this->resource(), $length);
		if ($data === false) {
			throw new \RuntimeException('Could not read the response buffer.');
		}
		return $data;
	}

	#[\Override]
	public function getContents(): string {
		$contents = stream_get_contents($this->resource());
		if ($contents === false) {
			throw new \RuntimeException('Could not read the response buffer.');
		}
		return $contents;
	}

	#[\Override]
	public function getMetadata(?string $key = null) {
		if ($this->resource === null) {
			return $key === null ? [] : null;
		}
		$metadata = stream_get_meta_data($this->resource);
		return $key === null ? $metadata : ($metadata[$key] ?? null);
	}

	/** @return resource */
	private function resource() {
		if ($this->resource === null) {
			throw new \RuntimeException('The response buffer is closed.');
		}
		return $this->resource;
	}
}
