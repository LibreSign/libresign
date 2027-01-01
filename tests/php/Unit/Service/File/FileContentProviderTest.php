<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\FileProcessingValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\File\FileContentProvider;
use OCA\Libresign\Service\File\MimeService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

final class FileContentProviderTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private const string URL = 'https://example.com/file.pdf';
	private const string PDF = '%PDF-1.4 content';

	private IClientService|MockObject $client;
	private MimeService $mimeService;
	private FolderService|MockObject $folderService;
	private LoggerInterface|MockObject $logger;
	private IL10N|MockObject $l10n;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClientService::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(fn (string $text): string => $text);

		$detector = $this->createMock(IMimeTypeDetector::class);
		$detector->method('detectString')->willReturnCallback(
			fn (string $content): string => str_starts_with($content, '%PDF') ? 'application/pdf' : 'text/plain',
		);
		$this->mimeService = new MimeService($detector, new FileInputValidator(
			$this->l10n,
			$this->createStub(SignRequestMapper::class),
			$this->createStub(FileMapper::class),
			$detector,
			$this->folderService,
		));
	}

	private function getService(): FileContentProvider {
		return new FileContentProvider(
			$this->client,
			$this->mimeService,
			$this->folderService,
			$this->logger,
			$this->l10n,
		);
	}

	private function serveDocument(string $contentType, string $body): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getHeader')->willReturn($contentType);
		$response->method('getBody')->willReturn($body);

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('get')->with(self::URL)->willReturn($response);
		$this->client->method('newClient')->willReturn($httpClient);
	}

	#[DataProvider('providerAcceptedSources')]
	public function testAcceptedSourceReturnsTheDocument(array $file, string $contentType = ''): void {
		$this->serveDocument($contentType, self::PDF);

		$this->assertSame(self::PDF, $this->getService()->getContentFromData(['file' => $file]));
	}

	public static function providerAcceptedSources(): array {
		return [
			'URL' => [['url' => self::URL], 'application/pdf'],
			'URL with parameters in the content type' => [['url' => self::URL], 'application/pdf; charset=utf-8'],
			'URL served with the generic content type' => [['url' => self::URL], 'application/octet-stream'],
			'base64 with type' => [['base64' => 'data:application/pdf;base64,' . base64_encode(self::PDF)]],
			'base64 with type and parameters' => [['base64' => 'data:application/pdf;name=file.pdf;base64,' . base64_encode(self::PDF)]],
			'base64 without type' => [['base64' => base64_encode(self::PDF)]],
		];
	}

	#[DataProvider('providerRefusedSources')]
	public function testRefusedSourceIsAnErrorTheUserCanSee(array $file, string $contentType = '', string $body = ''): void {
		$this->serveDocument($contentType, $body);

		$this->expectException(FileProcessingValidationException::class);

		$this->getService()->getContentFromData(['file' => $file]);
	}

	public static function providerRefusedSources(): array {
		return [
			'no source' => [[]],
			'empty URL' => [['url' => '']],
			'malformed URL' => [['url' => 'not-a-url']],
			'URL that returns nothing' => [['url' => self::URL], 'application/octet-stream', ''],
			'URL whose content is not of the announced type' => [['url' => self::URL], 'text/html', self::PDF],
			'URL of a document that is not a PDF' => [['url' => self::URL], 'text/plain', 'plain text'],
			'URL of a document that is not a PDF, served with the generic content type' => [['url' => self::URL], 'application/octet-stream', 'plain text'],
			'base64 of a document that is not a PDF' => [['base64' => 'data:text/plain;base64,' . base64_encode('plain text')]],
			'base64 without type of a document that is not a PDF' => [['base64' => base64_encode('plain text')]],
			'base64 with type and no content' => [['base64' => 'data:application/pdf;base64,']],
			'base64 whose content is not of the announced type' => [['base64' => 'data:image/png;base64,' . base64_encode(self::PDF)]],
		];
	}

	#[DataProvider('providerDownloadFailures')]
	public function testDownloadFailureIsLoggedWithoutTheUrlSecrets(string $reason, int $code): void {
		$url = self::URL . '?token=secret';
		$failure = new \RuntimeException("$reason for $url", $code);
		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('get')->willThrowException($failure);
		$this->client->method('newClient')->willReturn($httpClient);

		$logged = '';
		$this->logger = new class($logged) extends AbstractLogger {
			public function __construct(
				private string &$logged,
			) {
			}

			public function log($level, string|\Stringable $message, array $context = []): void {
				$this->logged .= $message . ' ' . implode(' ', array_map(strval(...), $context));
			}
		};

		$invalidUrl = $this->getUrlFailure('not-a-url');
		$downloadFailure = $this->getUrlFailure($url);

		$this->assertSame(422, $downloadFailure->getCode());
		$this->assertNotSame($invalidUrl->getMessage(), $downloadFailure->getMessage());
		$this->assertStringContainsString((string)$code, $logged);
		$this->assertStringContainsString($failure::class, $logged);
		$this->assertStringNotContainsString('secret', $logged);
	}

	public static function providerDownloadFailures(): array {
		return [
			'site unavailable' => ['503 Service Unavailable', 503],
			'document not found' => ['404 Not Found', 404],
			'access denied' => ['403 Forbidden', 403],
			'site unreachable' => ['Could not resolve host', 0],
		];
	}

	private function getUrlFailure(string $url): FileProcessingValidationException {
		try {
			$this->getService()->getContentFromUrl($url);
		} catch (FileProcessingValidationException $e) {
			return $e;
		}
		$this->fail('The URL should have been refused: ' . $url);
	}

	public function testGetContentFromLibresignFileSuccess(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getContent')->willReturn('PDF content');

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($fileNode);

		$service = $this->getService();
		$result = $service->getContentFromLibresignFile($file);

		$this->assertSame('PDF content', $result);
	}

	public function testGetContentFromLibresignFileUsesNodeId(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(null);
		$file->setNodeId(456);

		$fileNode = $this->createMock(\OCP\Files\File::class);
		$fileNode->method('getContent')->willReturn('PDF content');

		$this->folderService->method('getReadableNodeById')->with('user123', 456)->willReturn($fileNode);

		$service = $this->getService();
		$result = $service->getContentFromLibresignFile($file);

		$this->assertSame('PDF content', $result);
	}

	public function testGetContentFromLibresignFileNotFound(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(null);
		$file->setNodeId(456);

		$this->folderService->method('getReadableNodeById')->with('user123', 456)->willReturn(null);

		$this->expectException(LibresignException::class);

		$service = $this->getService();
		$service->getContentFromLibresignFile($file);
	}

	public function testGetContentFromLibresignFileIsFolder(): void {
		$file = new File();
		$file->setId(1);
		$file->setUserId('user123');
		$file->setSignedNodeId(123);

		$folderNode = $this->createStub(Folder::class);

		$this->folderService->method('getReadableNodeById')->with('user123', 123)->willReturn($folderNode);

		$this->expectException(LibresignException::class);

		$service = $this->getService();
		$service->getContentFromLibresignFile($file);
	}
}
