<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\UUIDUtil;

/**
 * Deleting an envelope while a worker may still be signing one of its documents.
 *
 * @group DB
 */
final class DeletingADocumentBeingSignedTest extends \Test\TestCase {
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

		try {
			Server::get(FileService::class)->delete($envelope->getId(), $deleteFile);
			$this->fail('The envelope was deleted while one of its documents was being signed.');
		} catch (LibresignException $e) {
			$this->assertSame('This document is being signed.', $e->getMessage());
		}

		foreach ([$envelope, $signing, $other] as $file) {
			$this->assertTrue($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
			$this->assertCount(1, $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
		}
	}

	#[DataProvider('deletionRoutes')]
	public function testAnEnvelopeWhoseSigningJobWasInterruptedCanBeDeleted(bool $deleteFile): void {
		$files = $this->createEnvelopeWithADocumentBeingSigned('-' . (FileMapper::SIGNING_STALE_AFTER_MINUTES + 5) . ' minutes');

		Server::get(FileService::class)->delete($files[0]->getId(), $deleteFile);

		foreach ($files as $file) {
			$this->assertFalse($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
			$this->assertSame([], $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
		}
	}

	/** @return array{File, File, File} the envelope, the document being signed and another document */
	private function createEnvelopeWithADocumentBeingSigned(string $signingStarted): array {
		$envelope = $this->createFile('envelope', null, FileStatus::PARTIAL_SIGNED);
		$envelope->setMetadata(['filesCount' => 2]);
		$this->files->update($envelope);
		$signing = $this->createFile('file', $envelope->getId(), FileStatus::SIGNING_IN_PROGRESS);
		$signing->setMetadata(['status_changed_at' => (new \DateTime($signingStarted))->format(\DateTimeInterface::ATOM)]);
		$this->files->update($signing);
		$other = $this->createFile('file', $envelope->getId(), FileStatus::ABLE_TO_SIGN);
		foreach ([$envelope, $signing, $other] as $file) {
			$signer = new SignRequest();
			$signer->setUuid(UUIDUtil::getUUID());
			$signer->setFileId($file->getId());
			$signer->setDisplayName('Signer');
			$signer->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
			$signer->setCreatedAt(new \DateTime('-1 day'));
			$this->requests->insert($signer);
		}
		return [$envelope, $signing, $other];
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
