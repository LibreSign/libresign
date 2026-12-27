<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use OCA\Libresign\Db\File;
use OCA\Libresign\Service\File\FileContentProvider;
use OCA\Libresign\Service\File\MetadataLoader;
use OCA\Libresign\Service\FolderService;
use OCP\Files\IMimeTypeDetector;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use stdClass;

final class MetadataLoaderTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private FolderService|MockObject $folderService;
	private IMimeTypeDetector|MockObject $mimeTypeDetector;
	private IURLGenerator|MockObject $urlGenerator;
	private FileContentProvider|MockObject $contentProvider;
	private LoggerInterface|MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->folderService = $this->createMock(FolderService::class);
		$this->mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->contentProvider = $this->createMock(FileContentProvider::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function getService(): MetadataLoader {
		return new MetadataLoader(
			$this->folderService,
			$this->mimeTypeDetector,
			$this->urlGenerator,
			$this->contentProvider,
			$this->logger,
		);
	}

	public function testLoadMetadataNull(): void {
		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata(null, $fileData);

		$this->assertFalse(property_exists($fileData, 'size'));
		$this->assertFalse(property_exists($fileData, 'mime'));
	}

	public function testLoadMetadataWithFileSize(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);
		$file->setMetadata(['p' => 2, 'd' => [100, 200]]);
		$file->setUuid('uuid-123');

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getSize')->willReturn(5000);
		$fileNode->method('getMimeType')->willReturn('application/pdf');

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($fileNode);

		$this->urlGenerator->method('linkToRoute')->willReturn('http://example.com/page.pdf');

		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertEquals(5000, $fileData->size);
		$this->assertEquals('application/pdf', $fileData->mime);
	}

	public function testValidationMetadataHidesInternalReadyIdWithoutRemovingStoredValue(): void {
		$file = new File();
		$file->setId(1);
		$file->setName('agreement.pdf');
		$file->setUserId('synthetic-user');
		$file->setSignedNodeId(123);
		$file->setMetadata([
			'p' => 1,
			'ready_event_id' => 'internal-transition',
			'status_changed_at' => '2026-11-11T00:00:00+00:00',
		]);
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getSize')->willReturn(1024);
		$node->method('getMimeType')->willReturn('application/pdf');
		$this->folderService->method('getReadableNodeById')->with('synthetic-user', 123)->willReturn($node);

		$response = new stdClass();
		$this->getService()->loadMetadata($file, $response);

		$this->assertArrayNotHasKey('ready_event_id', $response->metadata);
		$this->assertSame('2026-11-11T00:00:00+00:00', $response->metadata['status_changed_at']);
		$this->assertSame('internal-transition', $file->getMetadata()['ready_event_id']);
	}

	public function testLoadMetadataWithPages(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);
		$file->setMetadata(['p' => 2, 'd' => [100, 200]]);
		$file->setUuid('uuid-123');

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getSize')->willReturn(5000);
		$fileNode->method('getMimeType')->willReturn('application/pdf');

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($fileNode);

		$this->urlGenerator->method('linkToRoute')->willReturnCallback(
			fn ($route, $params): string => "http://example.com/page/{$params['page']}"
		);

		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertCount(2, $fileData->pages);
		$this->assertEquals('http://example.com/page/1', $fileData->pages[0]['url']);
		$this->assertEquals(100, $fileData->pages[0]['resolution']);
		$this->assertEquals('http://example.com/page/2', $fileData->pages[1]['url']);
		$this->assertEquals(200, $fileData->pages[1]['resolution']);
	}

	public function testLoadMetadataLogsWarningOnError(): void {
		$file = new File();
		$file->setId(1);
		$file->setName('document.pdf');
		$file->setUserId('user123');
		$file->setSignedNodeId(123);

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willThrowException(new \Exception('File not found'));

		$this->logger
			->expects($this->once())
			->method('warning')
			->with($this->stringContains('Failed to load file metadata'));

		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertIsArray($fileData->metadata);
		$this->assertSame(0, $fileData->metadata['p']);
		$this->assertSame('pdf', $fileData->metadata['extension']);
	}

	#[DataProvider('provideNodeIdPrecedenceScenarios')]
	public function testNodeIdPrecedenceAndFallback(?int $signedNodeId, ?int $nodeId, int $expectedNodeId): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId($signedNodeId);
		$file->setNodeId($nodeId);
		$file->setMetadata(['p' => 0, 'd' => []]);

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getSize')->willReturn(5000);
		$fileNode->method('getMimeType')->willReturn('application/pdf');

		$this->folderService
			->expects($this->once())
			->method('getReadableNodeById')
			->with('user123', $expectedNodeId)
			->willReturn($fileNode);

		$this->urlGenerator->method('linkToRoute')->willReturn('http://example.com/page.pdf');

		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertEquals(5000, $fileData->size);
	}

	public static function provideNodeIdPrecedenceScenarios(): array {
		return [
			'signedNodeId takes precedence when present' => [123, 456, 123],
			'fallback to nodeId when signedNodeId is null' => [null, 456, 456],
		];
	}

	#[DataProvider('provideMetadataFieldScenarios')]
	public function testLoadMetadataDefaults(int $pageCount, ?string $pdfVersion, int $expectedPages, string $expectedPdfVersion): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);
		$metadata = ['p' => $pageCount];
		if ($pdfVersion !== null) {
			$metadata['pdfVersion'] = $pdfVersion;
		}
		$file->setMetadata($metadata);
		$file->setUuid('uuid-123');

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getSize')->willReturn(5000);
		$fileNode->method('getMimeType')->willReturn('application/pdf');

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($fileNode);

		$this->urlGenerator->method('linkToRoute')->willReturn('http://example.com/page.pdf');

		$fileData = new stdClass();

		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertEquals($expectedPages, $fileData->totalPages);
		$this->assertEquals($expectedPdfVersion, $fileData->pdfVersion);
	}

	public static function provideMetadataFieldScenarios(): array {
		return [
			'no pages with no pdfVersion' => [0, null, 0, ''],
			'multiple pages with pdf version' => [5, '1.7', 5, '1.7'],
			'single page with pdf version' => [1, '1.5', 1, '1.5'],
		];
	}

	#[DataProvider('provideMetadataContractNormalizationScenarios')]
	public function testLoadMetadataNormalizesRequiredContractFields(
		string $filename,
		array $initialMetadata,
		int $expectedP,
		string $expectedExtension,
	): void {
		$file = new File();
		$file->setId(1);
		$file->setName($filename);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);
		$file->setMetadata($initialMetadata);
		$file->setUuid('uuid-123');

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getSize')->willReturn(5000);
		$fileNode->method('getMimeType')->willReturn('application/pdf');

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($fileNode);
		$this->urlGenerator->method('linkToRoute')->willReturn('http://example.com/page.pdf');

		$fileData = new stdClass();
		$service = $this->getService();
		$service->loadMetadata($file, $fileData);

		$this->assertIsArray($fileData->metadata);
		$this->assertSame($expectedP, $fileData->metadata['p']);
		$this->assertSame($expectedExtension, $fileData->metadata['extension']);
	}

	public static function provideMetadataContractNormalizationScenarios(): array {
		return [
			'uppercase extension lowercased when not in metadata' => ['contract.PDF', [], 0, 'pdf'],
			'fallback to pdf when filename has no extension' => ['contract', [], 0, 'pdf'],
			'empty extension in metadata treated as missing' => ['contract.pdf', ['extension' => ''], 0, 'pdf'],
			'existing extension in metadata is preserved' => ['renamed.PDF', ['extension' => 'docx'], 0, 'docx'],
			'p in metadata is preserved as totalPages when already set' => ['doc.pdf', ['p' => 99], 99, 'pdf'],
			'non-string extension in metadata treated as missing' => ['doc.pdf', ['extension' => 42], 0, 'pdf'],
		];
	}
}
