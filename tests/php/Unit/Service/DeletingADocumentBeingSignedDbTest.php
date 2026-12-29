<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\SignJobCoordinator;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

/**
 * Deleting an envelope while a worker may still be signing one of its documents.
 */
#[Group('DB')]
final class DeletingADocumentBeingSignedDbTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IDBConnection $db;
	private FileMapper $files;
	private SignRequestMapper $requests;

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->db->beginTransaction();
		$this->files = Server::get(FileMapper::class);
		$this->requests = Server::get(SignRequestMapper::class);
	}

	public function tearDown(): void {
		try {
			if (isset($this->db) && $this->db->inTransaction()) {
				$this->db->rollBack();
			}
		} finally {
			parent::tearDown();
		}
	}

	public static function deletionRoutes(): array {
		return [
			'deleting the files' => [true],
			'keeping the files' => [false],
		];
	}

	#[DataProvider('deletionRoutes')]
	public function testAnEnvelopeIsKeptWhileOneOfItsDocumentsIsBeingSigned(bool $deleteFile): void {
		[$envelope, $signing, $other] = $this->createEnvelopeWithADocumentBeingSigned('-1 minute');

		$this->assertDeletionIsRefused($envelope, $deleteFile);

		foreach ([$envelope, $signing, $other] as $file) {
			$this->assertTrue($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
			$this->assertCount(1, $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
		}
	}

	#[DataProvider('deletionRoutes')]
	public function testAnEnvelopeWhoseSigningJobWasInterruptedCanBeDeleted(bool $deleteFile): void {
		$files = $this->createEnvelopeWithADocumentBeingSigned('-' . (FileMapper::SIGNING_STALE_AFTER_MINUTES + 5) . ' minutes');

		$this->delete($files[0], $deleteFile);

		foreach ($files as $file) {
			$this->assertFalse($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
			$this->assertSame([], $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
		}
	}

	#[DataProvider('deletionRoutes')]
	public function testADocumentIsKeptWhileTheJobOfItsEnvelopeIsRunning(bool $deleteFile): void {
		$envelope = $this->createSigningFile(null, '-1 minute', 'envelope');
		$document = $this->createFile('file', $envelope->getId(), FileStatus::ABLE_TO_SIGN);
		$this->addSigner($document);

		$this->assertDeletionIsRefused($document, $deleteFile);
		$this->assertTrue($this->hasFileRecord($document->getId()));
		$this->assertCount(1, $this->requests->getByFileId($document->getId()));

		$this->setSigningStart($envelope, '-15 minutes');
		$this->delete($document, $deleteFile);
		$this->assertFalse($this->hasFileRecord($document->getId()));
	}

	public function testTheSigningTimeStartsWhenTheWorkerStarts(): void {
		$envelope = $this->createSigningFile(null, '-30 minutes', 'envelope');
		$document = $this->createFile('file', $envelope->getId(), FileStatus::ABLE_TO_SIGN);
		$this->addSigner($envelope);
		$request = $this->requests->getByFileId($envelope->getId())[0];
		$signing = $this->createMock(SignFileService::class);
		$signing->method($this->logicalNot($this->equalTo('sign')))->willReturnSelf();
		// The job catches what is thrown while signing, so assert after it.
		$refused = [];
		$signing->expects($this->once())->method('sign')->willReturnCallback(function () use ($envelope, $document, &$refused): void {
			$refused = [
				'document' => $this->isDeletionRefused($document, true),
				'envelope' => $this->isDeletionRefused($envelope, true),
			];
		});

		$this->runSignFile($signing, $envelope, $request);

		$this->assertSame(['document' => true, 'envelope' => true], $refused);
	}

	public function testAFileDeletedWhileTheJobWaitedIsNotSigned(): void {
		$file = $this->createSigningFile(null, '-30 minutes');
		$this->addSigner($file);
		$request = $this->requests->getByFileId($file->getId())[0];
		$signing = $this->createMock(SignFileService::class);
		$signing->method($this->logicalNot($this->equalTo('sign')))->willReturnSelf();
		$signing->method('setLibreSignFile')->willReturnCallback(function () use ($signing, $file): SignFileService {
			$this->delete($file, false);
			return $signing;
		});
		$signing->expects($this->never())->method('sign');

		$this->runSignFile($signing, $file, $request);

		$this->assertFalse($this->hasFileRecord($file->getId()));
	}

	private function runSignFile(SignFileService $signing, File $file, SignRequest $request): void {
		$coordinator = clone Server::get(SignJobCoordinator::class);
		(new \ReflectionProperty(SignJobCoordinator::class, 'signFileService'))->setValue($coordinator, $signing);
		$coordinator->runSignFile([
			'fileId' => $file->getId(),
			'signRequestId' => $request->getId(),
			'userId' => '',
			'isExternalSigner' => true,
		]);
	}

	private function assertDeletionIsRefused(File $file, bool $deleteFile): void {
		$this->assertTrue($this->isDeletionRefused($file, $deleteFile), 'The deletion was accepted while a signing job may be running.');
	}

	private function isDeletionRefused(File $file, bool $deleteFile): bool {
		try {
			$this->delete($file, $deleteFile);
		} catch (LibresignException) {
			return true;
		}
		return false;
	}

	private function delete(File $file, bool $deleteFile): void {
		if ($deleteFile) {
			Server::get(FileService::class)->delete($file->getId(), true);
		} else {
			Server::get(RequestSignatureService::class)->deleteRequestSignature(['file' => ['fileId' => $file->getId()]]);
		}
	}

	public function testKeepingTheFileOnlyRemovesAStandaloneRequestAfterSigningIsStale(): void {
		$file = $this->createSigningFile(null, '-1 minute');
		$this->addSigner($file);
		$this->assertDeletionIsRefused($file, false);
		$this->assertTrue($this->hasFileRecord($file->getId()));
		$this->assertCount(1, $this->requests->getByFileId($file->getId()));
		$this->setSigningStart($file, '-15 minutes');
		$this->delete($file, false);
		$this->assertFalse($this->hasFileRecord($file->getId()));
		$this->assertSame([], $this->requests->getByFileId($file->getId()));
	}

	/** @return array{File, File, File} the envelope, the document being signed and another document */
	private function createEnvelopeWithADocumentBeingSigned(string $signingStarted): array {
		$envelope = $this->createFile('envelope', null, FileStatus::PARTIAL_SIGNED);
		$envelope->setMetadata(['filesCount' => 2]);
		$this->files->update($envelope);
		$signing = $this->createSigningFile($envelope->getId(), $signingStarted);
		$other = $this->createFile('file', $envelope->getId(), FileStatus::ABLE_TO_SIGN);
		foreach ([$envelope, $signing, $other] as $file) {
			$this->addSigner($file);
		}
		return [$envelope, $signing, $other];
	}

	private function createSigningFile(?int $parentId, string $signingStarted, string $nodeType = 'file'): File {
		$signing = $this->createFile($nodeType, $parentId, FileStatus::SIGNING_IN_PROGRESS);
		$this->setSigningStart($signing, $signingStarted);
		return $signing;
	}

	private function setSigningStart(File $file, string $when): void {
		$file->setMetadata(['status_changed_at' => (new \DateTime($when))->format(\DateTimeInterface::ATOM)]);
		$this->files->update($file);
	}

	private function addSigner(File $file): void {
		$signer = new SignRequest();
		$signer->setUuid(UUIDUtil::getUUID());
		$signer->setFileId($file->getId());
		$signer->setDisplayName('Signer');
		$signer->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$signer->setCreatedAt(new \DateTime('-1 day'));
		$this->requests->insert($signer);
	}

	private function createFile(string $nodeType, ?int $parentId, FileStatus $status): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType . '.pdf');
		$file->setUserId('admin');
		$file->setNodeType($nodeType);
		$file->setStatus($status->value);
		$file->setParentFileId($parentId);
		$file->setCreatedAt(new \DateTime('-1 day'));
		$this->files->insert($file);
		return $file;
	}

	private function hasFileRecord(int $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('libresign_file')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		return $qb->executeQuery()->fetchOne() !== false;
	}
}
