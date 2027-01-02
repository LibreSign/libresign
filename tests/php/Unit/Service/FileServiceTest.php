<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;

final class FileServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private \PHPUnit\Framework\MockObject\MockObject $fileMapper;
	private \PHPUnit\Framework\MockObject\MockObject $signRequestMapper;
	private Stub $fileElementMapper;
	private \PHPUnit\Framework\MockObject\MockObject $fileElementService;
	private \PHPUnit\Framework\MockObject\MockObject $folderService;
	private \PHPUnit\Framework\MockObject\MockObject $idDocsMapper;
	private Stub $identifyMethodService;
	private \PHPUnit\Framework\MockObject\MockObject $userManager;
	private \PHPUnit\Framework\MockObject\MockObject $urlGenerator;
	private Stub $mimeTypeDetector;
	private \PHPUnit\Framework\MockObject\MockObject $pkcs12Handler;
	private Stub $docMdpHandler;
	private \PHPUnit\Framework\MockObject\MockObject $pdfValidator;
	private Stub $logger;
	private \PHPUnit\Framework\MockObject\MockObject $l10n;
	private \PHPUnit\Framework\MockObject\MockObject $envelopeService;
	private \PHPUnit\Framework\MockObject\MockObject $signersLoader;
	private \PHPUnit\Framework\MockObject\MockObject $uploadHelper;
	private Stub $envelopeAssembler;
	private Stub $envelopeProgressService;
	private Stub $certificateChainService;
	private \PHPUnit\Framework\MockObject\MockObject $mimeService;
	private \PHPUnit\Framework\MockObject\MockObject $contentProvider;
	private Stub $uploadProcessor;
	private Stub $metadataLoader;
	private Stub $settingsLoader;
	private Stub $messagesLoader;
	private Stub $fileStatusService;

	protected function setUp(): void {
		parent::setUp();

		$this->fileMapper = $this->createMock(\OCA\Libresign\Db\FileMapper::class);
		$this->signRequestMapper = $this->createMock(\OCA\Libresign\Db\SignRequestMapper::class);
		$this->fileElementMapper = $this->createStub(\OCA\Libresign\Db\FileElementMapper::class);
		$this->fileElementService = $this->createMock(\OCA\Libresign\Service\FileElementService::class);
		$this->folderService = $this->createMock(\OCA\Libresign\Service\FolderService::class);
		$this->idDocsMapper = $this->createMock(\OCA\Libresign\Db\IdDocsMapper::class);
		$this->identifyMethodService = $this->createStub(\OCA\Libresign\Service\IdentifyMethodService::class);
		$this->userManager = $this->createMock(\OCP\IUserManager::class);
		$this->urlGenerator = $this->createMock(\OCP\IURLGenerator::class);
		$this->mimeTypeDetector = $this->createStub(\OCP\Files\IMimeTypeDetector::class);
		$this->pkcs12Handler = $this->createMock(\OCA\Libresign\Handler\SignEngine\Pkcs12Handler::class);
		$this->docMdpHandler = $this->createStub(\OCA\Libresign\Handler\DocMdpHandler::class);
		$this->pdfValidator = $this->createMock(\OCA\Libresign\Service\File\Pdf\PdfValidator::class);
		$this->logger = $this->createStub(\Psr\Log\LoggerInterface::class);
		$this->l10n = $this->createMock(\OCP\IL10N::class);
		$this->envelopeService = $this->createMock(\OCA\Libresign\Service\Envelope\EnvelopeService::class);
		$this->signersLoader = $this->createMock(\OCA\Libresign\Service\File\SignersLoader::class);
		$this->uploadHelper = $this->createMock(\OCA\Libresign\Helper\FileUploadHelper::class);
		$this->envelopeAssembler = $this->createStub(\OCA\Libresign\Service\File\EnvelopeAssembler::class);
		$this->envelopeProgressService = $this->createStub(\OCA\Libresign\Service\File\EnvelopeProgressService::class);
		$this->certificateChainService = $this->createStub(\OCA\Libresign\Service\File\CertificateChainService::class);
		$this->mimeService = $this->createMock(\OCA\Libresign\Service\File\MimeService::class);
		$this->contentProvider = $this->createMock(\OCA\Libresign\Service\File\FileContentProvider::class);
		$this->uploadProcessor = $this->createStub(\OCA\Libresign\Service\File\UploadProcessor::class);
		$this->metadataLoader = $this->createStub(\OCA\Libresign\Service\File\MetadataLoader::class);
		$this->settingsLoader = $this->createStub(\OCA\Libresign\Service\File\SettingsLoader::class);
		$this->messagesLoader = $this->createStub(\OCA\Libresign\Service\File\MessagesLoader::class);
		$this->fileStatusService = $this->createStub(\OCA\Libresign\Service\FileStatusService::class);
	}

	private function createFileService(): FileService {
		return new FileService(
			$this->fileMapper,
			$this->signRequestMapper,
			$this->fileElementMapper,
			$this->fileElementService,
			$this->folderService,
			$this->idDocsMapper,
			$this->identifyMethodService,
			$this->userManager,
			$this->urlGenerator,
			$this->mimeTypeDetector,
			$this->pkcs12Handler,
			$this->docMdpHandler,
			$this->pdfValidator,
			$this->logger,
			$this->l10n,
			$this->envelopeService,
			$this->signersLoader,
			$this->uploadHelper,
			$this->envelopeAssembler,
			$this->envelopeProgressService,
			$this->certificateChainService,
			$this->mimeService,
			$this->contentProvider,
			$this->uploadProcessor,
			$this->metadataLoader,
			$this->settingsLoader,
			$this->messagesLoader,
			$this->fileStatusService,
			$this->createStub(\OCP\IDBConnection::class),
		);
	}

	public function testValidateExternalPdfFromUpload(): void {
		$temporaryFile = tempnam(sys_get_temp_dir(), 'libresign-validation-');
		self::assertNotFalse($temporaryFile);
		file_put_contents($temporaryFile, file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'));

		$this->uploadHelper->expects($this->once())
			->method('validateUploadedFile');
		$this->mimeService->expects($this->once())
			->method('getMimeType')
			->willReturn('application/pdf');
		$this->pkcs12Handler->expects($this->once())
			->method('getCertificateChain')
			->willThrowException(new LibresignException('Not signed'));
		$this->fileMapper->expects($this->once())
			->method('getBySignedHash')
			->willThrowException(new DoesNotExistException('Not a LibreSign file'));
		$this->envelopeService->expects($this->never())
			->method('getEnvelopeByFileId');
		$this->urlGenerator->expects($this->never())
			->method('linkToRoute');

		try {
			$result = $this->createFileService()
				->setFileFromRequest([
					'tmp_name' => $temporaryFile,
					'name' => 'external.pdf',
					'size' => filesize($temporaryFile),
				])
				->showVisibleElements()
				->showSigners()
				->showSettings()
				->showMessages()
				->showValidateFile()
				->toArray();
		} finally {
			if (file_exists($temporaryFile)) {
				unlink($temporaryFile);
			}
		}

		self::assertSame(FileStatus::NOT_LIBRESIGN_FILE->value, $result['status']);
		self::assertSame('external.pdf', $result['name']);
		self::assertArrayNotHasKey('file', $result['files'][0]);
		// The contract requires these values even when no record backs the file.
		self::assertSame(0, $result['totalPages']);
		self::assertSame('', $result['pdfVersion']);
		self::assertSame('pdf', $result['metadata']['extension']);
		self::assertSame(0, $result['metadata']['p']);
		self::assertSame($result['metadata'], $result['files'][0]['metadata']);
		self::assertSame(0, $result['files'][0]['totalPages']);
		self::assertSame('', $result['files'][0]['pdfVersion']);
	}

	public function testValidateExternalSignedPdfFromUploadLoadsCertificateSigners(): void {
		$temporaryFile = tempnam(sys_get_temp_dir(), 'libresign-validation-');
		self::assertNotFalse($temporaryFile);
		file_put_contents($temporaryFile, file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid-signed.pdf'));
		$certData = [['chain' => [['subject' => ['CN' => 'External signer']]]]];

		$this->mimeService->method('getMimeType')->willReturn('application/pdf');
		$this->pkcs12Handler->method('getCertificateChain')->willReturn($certData);
		$this->fileMapper->method('getBySignedHash')
			->willThrowException(new DoesNotExistException('Not a LibreSign file'));
		$this->signersLoader->expects($this->once())
			->method('loadSignersFromCertData')
			->with($this->isInstanceOf(\stdClass::class), $certData, '');

		try {
			$result = $this->createFileService()
				->setFileFromRequest([
					'tmp_name' => $temporaryFile,
					'name' => 'external-signed.pdf',
					'size' => filesize($temporaryFile),
				])
				->showSigners()
				->toArray();
		} finally {
			if (file_exists($temporaryFile)) {
				unlink($temporaryFile);
			}
		}

		self::assertSame(FileStatus::NOT_LIBRESIGN_FILE->value, $result['status']);
	}

	public function testValidateFileContentSkipsNonPdfFiles(): void {
		$service = $this->createFileService();

		$this->expectNotToPerformAssertions();
		$service->validateFileContent('any content', 'text-file', 'txt');
		$service->validateFileContent('{"json": true}', 'payload', 'json');
	}

	public function testSetFileByIdThrowsOnInvalid(): void {
		$this->fileMapper->method('getById')->willThrowException(new \Exception('not found'));

		$service = $this->createFileService();

		$this->expectException(LibresignException::class);
		$service->setFileById(123);
	}

	public function testSetFileByIdSetsFile(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setStatus(1);

		$this->fileMapper->method('getById')->willReturn($file);

		$service = $this->createFileService();

		$returned = $service->setFileById(123);
		$this->assertInstanceOf(FileService::class, $returned);
		$this->assertSame(1, $service->getStatus());
	}

	public function testGetNodeFromDataWithNodeId(): void {
		$node = $this->createStub(\OCP\Files\File::class);
		$this->folderService->method('getUserId')->willReturn('testuser');
		$this->folderService->expects($this->atLeastOnce())->method('getFileByNodeId')->with(35523)->willReturn($node);

		$userManager = $this->createMock(\OCP\IUser::class);
		$userManager->method('getUID')->willReturn('testuser');

		$service = $this->createFileService();

		$data = [
			'file' => ['nodeId' => 35523],
			'userManager' => $userManager,
		];

		$result = $service->getNodeFromData($data);
		$this->assertSame($node, $result);
	}

	public function testGetNodeFromDataPrefersPathOverNodeId(): void {
		$nodeFromPath = $this->createStub(\OCP\Files\File::class);
		$this->folderService->method('getUserId')->willReturn('testuser');
		$this->folderService->expects($this->once())
			->method('getFileByPath')
			->with('/Documents/contract.pdf')
			->willReturn($nodeFromPath);

		$userManager = $this->createMock(\OCP\IUser::class);
		$userManager->method('getUID')->willReturn('testuser');

		$service = $this->createFileService();

		$data = [
			'file' => [
				'path' => '/Documents/contract.pdf',
				'nodeId' => 35523,
			],
			'userManager' => $userManager,
		];

		$result = $service->getNodeFromData($data);
		$this->assertSame($nodeFromPath, $result);
	}

	#[DataProvider('nodeFromDataFileNameProvider')]
	public function testGetNodeFromDataResolvesFileNameWithoutDuplicateExtension(string $inputName, string $expectedName): void {
		$content = '%PDF-1.4';
		$extension = 'pdf';
		$node = $this->createStub(\OCP\Files\File::class);
		$folder = $this->createMock(\OCP\Files\Folder::class);

		$this->contentProvider->method('getContentFromData')->willReturn($content);
		$this->mimeService->method('getExtension')->willReturn($extension);
		$this->pdfValidator->expects($this->once())
			->method('validate')
			->with($content, $inputName);
		$this->folderService->method('getFolderForFile')->willReturn($folder);
		$folder->expects($this->once())
			->method('newFile')
			->with($expectedName, $content)
			->willReturn($node);

		$service = $this->createFileService();

		$data = [
			'name' => $inputName,
			'file' => [],
			'userManager' => '',
		];

		$result = $service->getNodeFromData($data);
		$this->assertSame($node, $result);
	}

	public static function nodeFromDataFileNameProvider(): array {
		return [
			'keeps extension with spaces' => ['My File.pdf', 'My_File.pdf'],
			'keeps extension with trim' => ['  invoice.pdf  ', 'invoice.pdf'],
			'keeps extension case-insensitive' => ['report.PDF', 'report.PDF'],
			'appends extension when missing' => ['My File', 'My_File.pdf'],
		];
	}

	#[DataProvider('blockedIdentificationDocumentDeletionCases')]
	public function testGeneralDeletionPreservesIdentificationDocumentAudit(int $status, bool $rejected, bool $deletePhysicalFile, string $message): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeId(100);
		$file->setStatus($status);
		$doc = new \OCA\Libresign\Db\IdDocs();
		if ($rejected) {
			$doc->setRejectedAt(new \DateTime('2026-11-30T12:00:00Z'));
		}
		$this->fileMapper->expects($this->atLeastOnce())->method('lockForIdDocDecision')->with(1)->willReturn($file);
		$this->idDocsMapper->expects($this->atLeastOnce())->method('getByFileId')->with(1)->willReturn($doc);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->fileMapper->expects($this->never())->method('delete');
		$this->idDocsMapper->expects($this->never())->method('deleteByFileId');
		$this->fileElementService->expects($this->never())->method('deleteVisibleElements');
		$this->signRequestMapper->expects($this->never())->method('delete');
		$this->folderService->expects($this->never())->method('getFileByNodeId');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage($message);
		$this->createFileService()->delete(1, $deletePhysicalFile);
	}

	public static function blockedIdentificationDocumentDeletionCases(): array {
		return [
			'keep rejected record and physical file' => [FileStatus::ABLE_TO_SIGN->value, true, true, 'Rejected documents are retained for audit purposes.'],
			'keep rejected record when physical deletion disabled' => [FileStatus::ABLE_TO_SIGN->value, true, false, 'Rejected documents are retained for audit purposes.'],
			'do not delete during approval' => [FileStatus::SIGNING_IN_PROGRESS->value, false, true, 'This document is being signed.'],
		];
	}

	#[DataProvider('documentsBeingSigned')]
	public function testADocumentIsKeptWhileItsSigningJobMayStillBeRunning(array $metadata, string $createdAt, bool $insideAnEnvelope, bool $deletePhysicalFile, bool $deleted): void {
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::PARTIAL_SIGNED->value);
		$document = new \OCA\Libresign\Db\File();
		$document->setId(2);
		$document->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
		$document->setMetadata($metadata);
		$document->setCreatedAt(new \DateTime($createdAt));
		if ($insideAnEnvelope) {
			$document->setParentFileId(1);
		}
		$this->fileMapper->expects($this->exactly($insideAnEnvelope ? 2 : 1))->method('lockForIdDocDecision')->willReturnMap([[1, $envelope], [2, $document]]);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$document]);
		$this->fileMapper->method('getById')->with(1)->willReturn($envelope);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturn($envelope);
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('No identification document'));
		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->l10n->method('t')->willReturnArgument(0);

		if ($deleted) {
			$this->fileMapper->expects($this->exactly($insideAnEnvelope ? 2 : 1))->method('delete');
		} else {
			$this->fileMapper->expects($this->never())->method('delete');
			$this->fileElementService->expects($this->never())->method('deleteVisibleElements');
			$this->expectException(LibresignException::class);
		}
		$this->createFileService()->delete($insideAnEnvelope ? 1 : 2, $deletePhysicalFile);
	}

	public static function documentsBeingSigned(): array {
		$recent = ['status_changed_at' => (new \DateTime('-1 minute'))->format(\DateTimeInterface::ATOM)];
		$old = ['status_changed_at' => (new \DateTime('-30 minutes'))->format(\DateTimeInterface::ATOM)];
		return [
			'signing started a minute ago' => [$recent, '-1 day', false, true, false],
			'signing started a minute ago, keeping the file' => [$recent, '-1 day', false, false, false],
			'a document of the envelope started a minute ago' => [$recent, '-1 day', true, false, false],
			'created a minute ago, no status time' => [[], '-1 minute', false, true, false],
			'unreadable status time' => [['status_changed_at' => 'not a date'], '-1 day', false, true, false],
			'interrupted 30 minutes ago' => [$old, '-1 day', false, true, true],
			'interrupted 30 minutes ago, keeping the file' => [$old, '-1 day', false, false, true],
			'a document of the envelope interrupted 30 minutes ago' => [$old, '-1 day', true, false, true],
			'created a day ago, no status time' => [[], '-1 day', false, false, true],
		];
	}

	#[DataProvider('childDeletionOutcomes')]
	public function testChildDeletionDoesNotPublishUncommittedEnvelopeCount(bool $fail): void {
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setMetadata(['filesCount' => 2]);
		$child = new \OCA\Libresign\Db\File();
		$child->setId(2);
		$child->setParentFileId(1);
		$this->fileMapper->expects($this->atLeastOnce())->method('lockForIdDocDecision')->with(2)->willReturn($child);
		$this->fileMapper->method('getById')->with(1)->willReturn(clone $envelope);
		$this->fileMapper->expects($this->atLeastOnce())->method('getByIdForUpdate')->with(1)->willReturn($envelope);
		$this->fileMapper->expects($this->never())->method('update');
		$this->fileMapper->expects($this->once())->method('updateWithoutCache')
			->with($this->callback(static function (Entity $file): bool {
				self::assertSame(1, $file->getMetadata()['filesCount']);
				return true;
			}));
		$invalidated = [];
		$this->fileMapper->method('invalidateCachedEntity')->willReturnCallback(static function ($file) use (&$invalidated): void {
			$invalidated[] = $file->getId();
		});
		$this->folderService->expects($this->never())->method('getFileByNodeId');
		if ($fail) {
			$this->fileElementService->method('deleteVisibleElements')->willThrowException(new \RuntimeException('Synthetic deletion failure'));
			$this->fileMapper->expects($this->never())->method('delete');
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('Synthetic deletion failure');
		} else {
			$this->fileMapper->expects($this->once())->method('delete')->with($child);
		}
		try {
			$this->createFileService()->delete(2);
		} finally {
			$this->assertSame($fail ? [1] : [1, 2], $invalidated);
		}
	}

	public static function childDeletionOutcomes(): array {
		return [
			'transaction rolls back' => [true],
			'transaction commits' => [false],
		];
	}

	public function testPhysicalDeletionAttemptsEveryNodeEvenWhenOneIsLocked(): void {
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setMetadata(['filesCount' => 2]);
		$first = new \OCA\Libresign\Db\File();
		$first->setId(2);
		$first->setParentFileId(1);
		$first->setSignedNodeId(20);
		$first->setNodeId(21);
		$second = new \OCA\Libresign\Db\File();
		$second->setId(3);
		$second->setParentFileId(1);
		$second->setNodeId(30);
		$this->fileMapper->expects($this->atLeast(3))->method('lockForIdDocDecision')->willReturnMap([[1, $envelope], [2, $first], [3, $second]]);
		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')->with(1)->willReturn([$first, $second]);
		$this->fileMapper->method('getById')->with(1)->willReturn($envelope);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturn($envelope);
		$parentFolder = $this->createMock(\OCP\Files\Folder::class);
		$parentFolder->method('getDirectoryListing')->willReturn([$this->createMock(\OCP\Files\File::class)]);
		$locked = $this->createMock(\OCP\Files\File::class);
		$locked->method('getParent')->willReturn($parentFolder);
		$locked->expects($this->once())->method('delete')->willThrowException(new \RuntimeException('Locked node'));
		$remaining = $this->createMock(\OCP\Files\File::class);
		$remaining->method('getParent')->willReturn($parentFolder);
		$remaining->expects($this->exactly(2))->method('delete');
		$this->folderService->expects($this->exactly(3))->method('getFileByNodeId')->willReturnMap([[20, $locked], [21, $remaining], [30, $remaining]]);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Locked node');
		$this->createFileService()->delete(1);
	}

	public function testDeleteRemovesEmptyFolder(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeId(100);
		$file->setNodeType('single');
		$file->setParentFileId(null);

		$parentFolder = $this->createMock(\OCP\Files\Folder::class);
		$parentFolder->expects($this->once())
			->method('getDirectoryListing')
			->willReturn([]);
		$parentFolder->expects($this->once())
			->method('delete');

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->expects($this->once())
			->method('getParent')
			->willReturn($parentFolder);
		$nextcloudFile->expects($this->once())
			->method('delete');

		$this->fileMapper->method('lockForIdDocDecision')->willReturn($file);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$this->folderService->expects($this->once())
			->method('getFileByNodeId')
			->with(100)
			->willReturn($nextcloudFile);

		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->fileElementService->expects($this->once())->method('deleteVisibleElements');
		$this->idDocsMapper->expects($this->once())->method('deleteByFileId');

		$service = $this->createFileService();

		$service->delete(1, true);
	}

	public function testDeleteKeepsNonEmptyFolder(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeId(100);
		$file->setNodeType('single');
		$file->setParentFileId(null);

		$parentFolder = $this->createMock(\OCP\Files\Folder::class);
		$existingFile = $this->createStub(\OCP\Files\File::class);
		$parentFolder->expects($this->once())
			->method('getDirectoryListing')
			->willReturn([$existingFile]);
		$parentFolder->expects($this->never())
			->method('delete');

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->expects($this->once())
			->method('getParent')
			->willReturn($parentFolder);
		$nextcloudFile->expects($this->once())
			->method('delete');

		$this->fileMapper->method('lockForIdDocDecision')->willReturn($file);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$this->folderService->expects($this->once())
			->method('getFileByNodeId')
			->with(100)
			->willReturn($nextcloudFile);

		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->fileElementService->expects($this->once())->method('deleteVisibleElements');
		$this->idDocsMapper->expects($this->once())->method('deleteByFileId');

		$service = $this->createFileService();

		$service->delete(1, true);
	}

	public function testDeleteWithoutDeletingFile(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeId(100);
		$file->setNodeType('single');
		$file->setParentFileId(null);

		$this->fileMapper->method('lockForIdDocDecision')->willReturn($file);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$this->folderService->expects($this->never())->method('getFileByNodeId');

		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->fileElementService->expects($this->once())->method('deleteVisibleElements');
		$this->idDocsMapper->expects($this->once())->method('deleteByFileId');

		$service = $this->createFileService();

		$service->delete(1, false);
	}

	public function testDeleteWithNullNodeIdDoesNotCallFolderService(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeType('single');
		$file->setParentFileId(null);
		$file->setNodeId(null);
		$file->setSignedNodeId(null);

		$this->fileMapper->method('lockForIdDocDecision')->willReturn($file);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$this->folderService->expects($this->never())->method('getFileByNodeId');

		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->fileElementService->expects($this->once())->method('deleteVisibleElements');
		$this->idDocsMapper->expects($this->once())->method('deleteByFileId');

		$service = $this->createFileService();

		$service->delete(1, true);
	}

	public function testDeleteIgnoresMissingPhysicalFile(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setNodeId(100);
		$file->setSignedNodeId(null);
		$file->setNodeType('single');
		$file->setParentFileId(null);

		$this->fileMapper->method('lockForIdDocDecision')->willReturn($file);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$this->folderService->expects($this->once())
			->method('getFileByNodeId')
			->with(100)
			->willThrowException(new \OCP\Files\NotFoundException());

		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->fileElementService->expects($this->once())->method('deleteVisibleElements');
		$this->idDocsMapper->expects($this->once())->method('deleteByFileId');

		$service = $this->createFileService();

		$service->delete(1, true);
	}

	#[DataProvider('providerTestVisibleElements')]
	public function testVisibleElements(bool $showVisibleElementsFlag, bool $expectedInResult): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setUuid('test-uuid');
		$file->setName('test.pdf');
		$file->setStatus(1);
		$file->setCreatedAt(new \DateTime());
		$file->setNodeId(100);
		$file->setSignatureFlow('');
		$file->setDocmdpLevel('');

		$file->setUserId('testuser');

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getDisplayName')->willReturn('Test User');

		$this->fileMapper->method('getById')->willReturn($file);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Status text');
		$this->userManager->method('get')->willReturn($user);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		if ($showVisibleElementsFlag) {
			$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		}

		$service = $this->createFileService();
		$chainedService = $service->setFile($file);

		if ($showVisibleElementsFlag) {
			$chainedService->showVisibleElements();
		}

		$result = $chainedService->toArray();

		if ($expectedInResult) {
			$this->assertArrayHasKey('visibleElements', $result);
			$this->assertIsArray($result['visibleElements']);
		} else {
			$this->assertArrayNotHasKey('visibleElements', $result);
		}
	}

	public function testVisibleElementsAreAssignedBySignRequestId(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setUuid('test-uuid');
		$file->setName('test.pdf');
		$file->setStatus(1);
		$file->setCreatedAt(new \DateTime());
		$file->setNodeId(100);
		$file->setSignatureFlow('');
		$file->setDocmdpLevel('');
		$file->setUserId('testuser');
		$file->setMetadata([]);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getDisplayName')->willReturn('Test User');
		$this->userManager->method('get')->willReturn($user);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Pending');
		$this->signersLoader->method('loadLibreSignSigners')->willReturnCallback(
			static function (?File $file, \stdClass $fileData): void {
				$fileData->signers = [
					(object)['signRequestId' => 20, 'visibleElements' => []],
					(object)['signRequestId' => 10, 'visibleElements' => []],
					(object)['displayName' => 'Certificate-only signer'],
				];
			}
		);
		$signRequest = new \OCA\Libresign\Db\SignRequest();
		$signRequest->setId(10);
		$signRequest->setFileId(1);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getByMultipleFileId')->with([1])->willReturn([$signRequest]);
		$element = new \OCA\Libresign\Db\FileElement();
		$element->setFileId(1);
		$element->setSignRequestId(10);
		$this->signRequestMapper->expects($this->once())->method('getVisibleElementsFromSigners')
			->with([$signRequest])->willReturn([10 => [$element]]);
		$formatted = [['elementId' => 5, 'signRequestId' => 10, 'fileId' => 1]];
		$this->fileElementService->expects($this->once())->method('formatVisibleElements')
			->with([$element], [])->willReturn($formatted);

		$result = $this->createFileService()->setFile($file)->showSigners()->showVisibleElements()->toArray();

		$this->assertSame($formatted, $result['visibleElements']);
		$this->assertSame([], $result['signers'][0]['visibleElements']);
		$this->assertSame($formatted, $result['signers'][1]['visibleElements']);
		$this->assertSame([], $result['signers'][2]['visibleElements']);
		$this->assertCount(2, $result['files'][0]['signers']);
		foreach ($result['files'][0]['signers'] as $index => $signer) {
			$this->assertSame($result['signers'][$index]['signRequestId'], $signer['signRequestId']);
			$this->assertSame($result['signers'][$index]['visibleElements'], $signer['visibleElements']);
		}
	}

	public static function providerTestVisibleElements(): array {
		return [
			'visible elements included when showVisibleElements() called' => [true, true],
			'visible elements not included when showVisibleElements() not called' => [false, false],
		];
	}

	public function testEnvelopeVisibleElementsIncludesChildFileElements(): void {
		$envelopeFile = new \OCA\Libresign\Db\File();
		$envelopeFile->setId(10);
		$envelopeFile->setUuid('envelope-uuid');
		$envelopeFile->setName('envelope.pdf');
		$envelopeFile->setStatus(1);
		$envelopeFile->setCreatedAt(new \DateTime());
		$envelopeFile->setNodeId(100);
		$envelopeFile->setNodeType('envelope');
		$envelopeFile->setSignatureFlow('');
		$envelopeFile->setDocmdpLevel('');
		$envelopeFile->setUserId('testuser');
		$envelopeFile->setMetadata(['filesCount' => 1]);

		$childFile = new \OCA\Libresign\Db\File();
		$childFile->setId(20);
		$childFile->setNodeType('file');
		$childFile->setMetadata(['d' => [['w' => 595, 'h' => 842]]]);

		$childSignRequest = new \OCA\Libresign\Db\SignRequest();
		$childSignRequest->setId(200);
		$childSignRequest->setFileId(20);

		$fileElement = new \OCA\Libresign\Db\FileElement();
		$fileElement->setId(300);
		$fileElement->setSignRequestId(200);
		$fileElement->setFileId(20);
		$fileElement->setType('signature');
		$fileElement->setPage(1);
		$fileElement->setUrx(200);
		$fileElement->setUry(400);
		$fileElement->setLlx(100);
		$fileElement->setLly(350);
		$fileElement->setMetadata([]);

		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')
			->with(10)
			->willReturn([$childFile]);

		$this->signRequestMapper->expects($this->atLeastOnce())->method('getByMultipleFileId')
			->with([10, 20])
			->willReturn([$childSignRequest]);

		$this->signRequestMapper->expects($this->atLeastOnce())->method('getVisibleElementsFromSigners')
			->with([$childSignRequest])
			->willReturn([200 => [$fileElement]]);

		$expectedFormatted = [[
			'elementId' => 300,
			'signRequestId' => 200,
			'fileId' => 20,
			'type' => 'signature',
			'coordinates' => [
				'page' => 1,
				'urx' => 200,
				'ury' => 400,
				'llx' => 100,
				'lly' => 350,
				'left' => 100,
				'top' => 442,
				'width' => 100,
				'height' => 50,
			],
		]];

		$this->fileElementService->method('formatVisibleElements')
			->willReturn($expectedFormatted);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getDisplayName')->willReturn('Test User');
		$this->userManager->method('get')->willReturn($user);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Status text');
		$this->signRequestMapper->method('getByFileId')->willReturn([]);

		$service = $this->createFileService();
		$result = $service
			->setFile($envelopeFile)
			->showVisibleElements()
			->toArray();

		$this->assertArrayHasKey('visibleElements', $result);
		$this->assertCount(1, $result['visibleElements']);
		$this->assertSame(300, $result['visibleElements'][0]['elementId']);
		$this->assertSame(200, $result['visibleElements'][0]['signRequestId']);
		$this->assertSame(20, $result['visibleElements'][0]['fileId']);
	}

	public function testToArrayUsesSignerScopedSignRequestUuidForCurrentSignerUrl(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setUuid('file-uuid');
		$file->setName('contract.pdf');
		$file->setStatus(1);
		$file->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		$file->setNodeId(100);
		$file->setSignatureFlow('');
		$file->setDocmdpLevel('');
		$file->setUserId('creator-user');

		$creator = $this->createMock(\OCP\IUser::class);
		$creator->method('getDisplayName')->willReturn('Creator User');

		$this->fileMapper->method('getTextOfStatus')->willReturn('Status text');
		$this->fileMapper->method('getChildrenFiles')->willReturn([]);
		$this->userManager->expects($this->atLeastOnce())->method('get')->with('creator-user')->willReturn($creator);
		$this->urlGenerator->method('linkToRoute')->willReturnCallback(static fn (string $route, array $params): string => sprintf('%s:%s', $route, $params['uuid']));
		$this->signersLoader->expects($this->once())
			->method('loadLibreSignSigners')
			->willReturnCallback(static function (?File $fileEntity, \stdClass $fileData): void {
				$fileData->signers = [
					(object)[
						'me' => true,
						'sign_request_uuid' => 'sign-request-uuid',
					],
				];
			});

		$service = $this->createFileService();
		$result = $service
			->setFile($file)
			->showSigners()
			->toArray();

		$this->assertSame('libresign.page.getPdfFile:sign-request-uuid', $result['url']);
		$this->assertArrayNotHasKey('signUuid', $result);
		$this->assertSame('sign-request-uuid', $result['signers'][0]['sign_request_uuid']);
		$this->assertSame(1, $result['filesCount']);
		$this->assertIsArray($result['files']);
		$this->assertCount(1, $result['files']);
		$this->assertSame('file-uuid', $result['files'][0]['uuid']);
		$this->assertSame('libresign.page.getPdf:file-uuid', $result['files'][0]['file']);
	}

	#[DataProvider('provideRequesterFiles')]
	public function testToArrayTellsTheRequesterWhetherThePolicySnapshotIsFrozen(int $status, ?int $envelopeStatus, bool $expected): void {
		$file = $this->createRequestedFile($status);
		if ($envelopeStatus !== null) {
			$envelope = $this->createRequestedFile($envelopeStatus);
			$envelope->setId(10);
			$envelope->setNodeType('envelope');
			$file->setParentFileId(10);
			$this->envelopeService->expects($this->atLeastOnce())->method('getEnvelopeByFileId')->with(1)->willReturn($envelope);
		}

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertSame($expected, $result['policySnapshotFrozen']);
	}

	/** @return iterable<string, array{0: int, 1: ?int, 2: bool}> */
	public static function provideRequesterFiles(): iterable {
		yield 'draft' => [FileStatus::DRAFT->value, null, false];
		yield 'sent' => [FileStatus::ABLE_TO_SIGN->value, null, true];
		yield 'draft document of a sent envelope' => [FileStatus::DRAFT->value, FileStatus::ABLE_TO_SIGN->value, true];
	}

	#[DataProvider('provideViewersWhoAreNotTheRequester')]
	public function testToArrayTellsNobodyElseWhetherThePolicySnapshotIsFrozen(?string $viewerUid): void {
		$result = $this->createFileService()
			->setFile($this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value))
			->setMe($viewerUid === null ? null : $this->createUser($viewerUid))
			->toArray();

		$this->assertArrayNotHasKey('policySnapshotFrozen', $result);
	}

	/** @return iterable<string, array{0: ?string}> */
	public static function provideViewersWhoAreNotTheRequester(): iterable {
		yield 'anonymous' => [null];
		yield 'another account' => ['signer-user'];
	}

	public function testToArrayGivesTheRequesterTheStoredObserverProfile(): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::observerProfileSnapshot(false));

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertFalse($result['observerProfileEnabled']);
	}

	public function testToArrayUsesTheFirstObserverProfileTheDocumentsStoreWhenTheEnvelopeStoresNone(): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setNodeType('envelope');
		$withoutProfile = new \OCA\Libresign\Db\File();
		$first = new \OCA\Libresign\Db\File();
		$first->setMetadata(self::observerProfileSnapshot(true));
		$second = new \OCA\Libresign\Db\File();
		$second->setMetadata(self::observerProfileSnapshot(false));
		$this->fileMapper = $this->createMock(\OCA\Libresign\Db\FileMapper::class);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$withoutProfile, $first, $second]);

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertTrue($result['observerProfileEnabled']);
	}

	public function testToArrayGivesTheDocumentTheObserverProfileOfItsEnvelope(): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::observerProfileSnapshot(true));
		$file->setParentFileId(10);
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(10);
		$envelope->setNodeType('envelope');
		$envelope->setMetadata(self::observerProfileSnapshot(false));
		$this->fileMapper = $this->createMock(\OCA\Libresign\Db\FileMapper::class);
		$this->fileMapper->expects($this->atLeastOnce())->method('getById')->with(10)->willReturn($envelope);

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertFalse($result['observerProfileEnabled']);
	}

	public function testToArrayGivesTheDocumentWithoutAProfileTheOneOfItsEnvelope(): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setParentFileId(10);
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(10);
		$envelope->setNodeType('envelope');
		$envelope->setMetadata(self::observerProfileSnapshot(true));
		$this->fileMapper = $this->createMock(\OCA\Libresign\Db\FileMapper::class);
		$this->fileMapper->expects($this->atLeastOnce())->method('getById')->with(10)->willReturn($envelope);

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertTrue($result['observerProfileEnabled']);
	}

	public function testToArrayOmitsTheObserverProfileWhenNeitherTheDocumentNorItsEnvelopeStoreOne(): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setParentFileId(10);
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(10);
		$envelope->setNodeType('envelope');
		$this->fileMapper = $this->createMock(\OCA\Libresign\Db\FileMapper::class);
		$this->fileMapper->expects($this->atLeastOnce())->method('getById')->with(10)->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([]);

		$result = $this->createFileService()->setFile($file)->setMe($this->createUser('creator-user'))->toArray();

		$this->assertArrayNotHasKey('observerProfileEnabled', $result);
	}

	public function testToArrayOmitsTheObserverProfileWhenNothingIsStored(): void {
		$result = $this->createFileService()
			->setFile($this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value))
			->setMe($this->createUser('creator-user'))
			->toArray();

		$this->assertArrayNotHasKey('observerProfileEnabled', $result);
	}

	#[DataProvider('provideViewersWhoAreNotTheRequester')]
	public function testToArrayGivesNobodyElseTheStoredObserverProfile(?string $viewerUid): void {
		$file = $this->createRequestedFile(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::observerProfileSnapshot(false));

		$result = $this->createFileService()
			->setFile($file)
			->setMe($viewerUid === null ? null : $this->createUser($viewerUid))
			->toArray();

		$this->assertArrayNotHasKey('observerProfileEnabled', $result);
	}

	/** @return array<string, mixed> */
	private static function observerProfileSnapshot(bool $effectiveValue): array {
		return ['policy_snapshot' => ['enable_observer_profile' => ['effectiveValue' => $effectiveValue, 'sourceScope' => 'system']]];
	}

	private function createRequestedFile(int $status): \OCA\Libresign\Db\File {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(1);
		$file->setUuid('file-uuid');
		$file->setName('contract.pdf');
		$file->setStatus($status);
		$file->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		$file->setNodeId(100);
		$file->setUserId('creator-user');

		$creator = $this->createMock(\OCP\IUser::class);
		$creator->method('getDisplayName')->willReturn('Creator User');
		$this->userManager->method('get')->willReturn($creator);
		$this->fileMapper->method('getChildrenFiles')->willReturn([]);
		return $file;
	}

	private function createUser(string $uid): \OCP\IUser {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	#[DataProvider('mapSignerDetailsToSummaryProvider')]
	public function testMapSignerDetailsToSummaryFiltersInvalidSigners(array $signers, array $expectedSummaries): void {
		$service = $this->createFileService();
		$reflectionMethod = new \ReflectionMethod(FileService::class, 'mapSignerDetailsToSummary');

		$result = $reflectionMethod->invokeArgs($service, [$signers]);

		// The summary carries the presentation of the entry (#8388): derived
		// from the real status here, where the provider does not say otherwise.
		foreach ($expectedSummaries as &$expected) {
			$expected['displayStatus'] ??= match ($expected['status']) {
				0 => 'draft',
				1 => 'ready_to_sign',
				2 => 'signed',
				3 => 'rejected',
				4 => 'observing',
			};
		}
		unset($expected);

		$this->assertEquals($expectedSummaries, $result);
	}

	/**
	 * The summary keeps the viewer-specific presentation built by SignersLoader:
	 * a visible rejection stays REJECTED (it used to be silently mapped to
	 * DRAFT) and a redacted signer keeps no real status at all.
	 */
	#[DataProvider('mapSignerDetailsToSummaryPresentationProvider')]
	public function testMapSignerDetailsToSummaryKeepsThePresentation(array $signer, array $expectedSummary): void {
		$service = $this->createFileService();
		$reflectionMethod = new \ReflectionMethod(FileService::class, 'mapSignerDetailsToSummary');

		$result = $reflectionMethod->invokeArgs($service, [[$signer]]);

		$this->assertSame([$expectedSummary], $result);
	}

	public static function mapSignerDetailsToSummaryPresentationProvider(): array {
		return [
			'visible rejection keeps REJECTED' => [
				['signRequestId' => 7, 'displayName' => 'Bob', 'email' => 'bob@example.com', 'signed' => null, 'status' => 3, 'statusText' => 'Rejected', 'displayStatus' => 'rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00']],
				['signRequestId' => 7, 'displayName' => 'Bob', 'email' => 'bob@example.com', 'signed' => null, 'displayStatus' => 'rejected', 'statusText' => 'Rejected', 'status' => 3],
			],
			'redacted signer has no real status' => [
				['signRequestId' => 8, 'displayName' => 'Carol', 'email' => null, 'signed' => null, 'statusText' => 'Not signed', 'displayStatus' => 'not_signed'],
				['signRequestId' => 8, 'displayName' => 'Carol', 'email' => null, 'signed' => null, 'displayStatus' => 'not_signed', 'statusText' => 'Not signed'],
			],
			'entry without displayStatus falls back to the real status' => [
				['signRequestId' => 9, 'displayName' => 'Dan', 'email' => null, 'signed' => '2026-09-13T12:00:00+00:00', 'status' => 2, 'statusText' => 'Signed'],
				['signRequestId' => 9, 'displayName' => 'Dan', 'email' => null, 'signed' => '2026-09-13T12:00:00+00:00', 'displayStatus' => 'signed', 'statusText' => 'Signed', 'status' => 2],
			],
			'entry without status nor displayStatus is not signed' => [
				['signRequestId' => 10, 'displayName' => 'Eve', 'email' => null, 'signed' => null, 'statusText' => ''],
				['signRequestId' => 10, 'displayName' => 'Eve', 'email' => null, 'signed' => null, 'displayStatus' => 'not_signed', 'statusText' => ''],
			],
		];
	}

	public static function mapSignerDetailsToSummaryProvider(): array {
		return [
			'valid signer with all required fields' => [
				'signers' => [
					[
						'signRequestId' => 1,
						'displayName' => 'John Doe',
						'email' => 'john@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 1,
						'displayName' => 'John Doe',
						'email' => 'john@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
				],
			],
			'filters signer with null signRequestId' => [
				'signers' => [
					[
						'signRequestId' => null,
						'displayName' => 'John',
						'email' => 'john@example.com',
						'status' => 0,
						'statusText' => 'pending',
					],
				],
				'expectedSummaries' => [],
			],
			'filters signer with missing signRequestId' => [
				'signers' => [
					[
						'displayName' => 'John',
						'email' => 'john@example.com',
						'status' => 0,
						'statusText' => 'pending',
					],
				],
				'expectedSummaries' => [],
			],
			'converts numeric string signRequestId to integer' => [
				'signers' => [
					[
						'signRequestId' => '42',
						'displayName' => 'Jane',
						'email' => 'jane@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 42,
						'displayName' => 'Jane',
						'email' => 'jane@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
				],
			],
			'maps observing status to enum value 4' => [
				'signers' => [
					[
						'signRequestId' => 7,
						'displayName' => 'Witness',
						'email' => 'witness@example.com',
						'signed' => null,
						'status' => 4,
						'statusText' => 'Observing',
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 7,
						'displayName' => 'Witness',
						'email' => 'witness@example.com',
						'signed' => null,
						'status' => 4,
						'statusText' => 'Observing',
					],
				],
			],
			'filters signer with non-numeric string signRequestId' => [
				'signers' => [
					[
						'signRequestId' => 'invalid',
						'displayName' => 'Bob',
						'email' => 'bob@example.com',
						'status' => 0,
						'statusText' => 'pending',
					],
				],
				'expectedSummaries' => [],
			],
			'filters non-array signer entries' => [
				'signers' => [
					'not an array',
					null,
					123,
				],
				'expectedSummaries' => [],
			],
			'mixed valid and invalid signers' => [
				'signers' => [
					[
						'signRequestId' => 1,
						'displayName' => 'Valid',
						'email' => 'valid@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
					[
						'signRequestId' => null,
						'displayName' => 'Invalid',
						'email' => 'invalid@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
					[
						'signRequestId' => '2',
						'displayName' => 'AlsoValid',
						'email' => 'also@example.com',
						'signed' => null,
						'status' => 1,
						'statusText' => 'signed',
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 1,
						'displayName' => 'Valid',
						'email' => 'valid@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
					],
					[
						'signRequestId' => 2,
						'displayName' => 'AlsoValid',
						'email' => 'also@example.com',
						'signed' => null,
						'status' => 1,
						'statusText' => 'signed',
					],
				],
			],
			'preserves identifyMethods when present' => [
				'signers' => [
					[
						'signRequestId' => 1,
						'displayName' => 'John',
						'email' => 'john@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
						'identifyMethods' => [
							[
								'method' => 'email',
								'value' => 'john@example.com',
								'mandatory' => 1,
							],
						],
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 1,
						'displayName' => 'John',
						'email' => 'john@example.com',
						'signed' => null,
						'status' => 0,
						'statusText' => 'pending',
						'identifyMethods' => [
							[
								'method' => 'email',
								'value' => 'john@example.com',
								'requirement' => 'required',
							],
						],
					],
				],
			],
			'filters invalid identifyMethods entries' => [
				'signers' => [
					[
						'signRequestId' => 3,
						'displayName' => 'Jane',
						'email' => 'jane@example.com',
						'signed' => null,
						'status' => 1,
						'statusText' => 'ready',
						'identifyMethods' => ['cpf', 'email'],
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 3,
						'displayName' => 'Jane',
						'email' => 'jane@example.com',
						'signed' => null,
						'status' => 1,
						'statusText' => 'ready',
					],
				],
			],
			'casts supported scalar fields to contract types' => [
				'signers' => [
					[
						'signRequestId' => '5',
						'displayName' => 123,
						'email' => '456.78',
						'signed' => null,
						'status' => '1',
						'statusText' => 890,
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 5,
						'displayName' => '123',
						'email' => '456.78',
						'signed' => null,
						'status' => 1,
						'statusText' => '890',
					],
				],
			],
			'normalizes invalid email and status values' => [
				'signers' => [
					[
						'signRequestId' => 5,
						'displayName' => 123,
						'email' => 456.78,
						'signed' => null,
						'status' => '7',
						'statusText' => 890,
					],
				],
				'expectedSummaries' => [
					[
						'signRequestId' => 5,
						'displayName' => '123',
						'email' => null,
						'signed' => null,
						'displayStatus' => 'not_signed',
						'statusText' => '890',
					],
				],
			],
			'empty signers list' => [
				'signers' => [],
				'expectedSummaries' => [],
			],
		];
	}
}
