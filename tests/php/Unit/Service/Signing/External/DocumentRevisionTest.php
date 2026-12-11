<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\DocumentRevision;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

final class DocumentRevisionTest extends TestCase {
	private function file(string $etag): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('etag-1');
		$file->method('getInternalPath')->willReturn('source.pdf');
		$storage = $this->createMock(IStorage::class);
		$cache = $this->createMock(ICache::class);
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getId')->willReturn(42);
		$entry->method('getEtag')->willReturn($etag);
		$cache->method('get')->with('source.pdf')->willReturn($entry);
		$storage->method('getCache')->willReturn($cache);
		$file->method('getStorage')->willReturn($storage);
		return $file;
	}

	public function testSameRevisionAndContentCanBePublished(): void {
		$file = $this->file('etag-1');
		$file->method('getContent')->willReturn('%PDF-1.7 bytes');
		(new DocumentRevision($file, '%PDF-1.7 bytes', 'etag-1'))->assertUnchanged();
		$this->addToAssertionCount(1);
	}

	public function testChangedRevisionRejectsPublication(): void {
		$file = $this->file('etag-2');
		$file->method('getContent')->willReturn('%PDF-1.7 bytes');
		$this->expectException(\DomainException::class);
		(new DocumentRevision($file, '%PDF-1.7 bytes', 'etag-1'))->assertUnchanged();
	}

	public function testChangedContentWithSameRevisionRejectsPublication(): void {
		$file = $this->file('etag-1');
		$file->method('getContent')->willReturn('%PDF-1.7 altered');
		$this->expectException(\DomainException::class);
		(new DocumentRevision($file, '%PDF-1.7 bytes', 'etag-1'))->assertUnchanged();
	}
}
