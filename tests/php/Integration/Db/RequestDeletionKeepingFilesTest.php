<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\RequestSignatureService;
use OCP\IDBConnection;
use OCP\Server;
use Sabre\DAV\UUIDUtil;

/**
 * Deleting a request while keeping its files (DELETE /sign/file_id/{fileId}).
 *
 * @group DB
 */
final class RequestDeletionKeepingFilesTest extends \Test\TestCase {
	private IDBConnection $db;
	private FileMapper $files;
	private SignRequestMapper $requests;
	private IdentifyMethodMapper $identifications;

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->db->beginTransaction();
		$this->files = Server::get(FileMapper::class);
		$this->requests = Server::get(SignRequestMapper::class);
		$this->identifications = Server::get(IdentifyMethodMapper::class);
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

	public function testDeletingAnEnvelopeRequestAlsoRemovesItsDocuments(): void {
		$envelope = $this->createFile('envelope', null);
		$documents = [
			$this->createFile('file', $envelope->getId()),
			$this->createFile('file', $envelope->getId()),
		];
		foreach ([$envelope, ...$documents] as $file) {
			$this->createSigner($file);
		}

		Server::get(RequestSignatureService::class)->deleteRequestSignature(['file' => ['fileId' => $envelope->getId()]]);

		$this->assertSame([], $this->files->getChildrenFiles($envelope->getId()));
		foreach ([$envelope, ...$documents] as $file) {
			$this->assertSame([], $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
			$this->assertFalse($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
		}
	}

	public function testAnEnvelopeIsNotDeletedWhileOneOfItsDocumentsIsBeingSigned(): void {
		$envelope = $this->createFile('envelope', null);
		$signing = $this->createFile('file', $envelope->getId(), FileStatus::SIGNING_IN_PROGRESS);
		$other = $this->createFile('file', $envelope->getId());
		foreach ([$envelope, $signing, $other] as $file) {
			$this->createSigner($file);
		}

		try {
			Server::get(RequestSignatureService::class)->deleteRequestSignature(['file' => ['fileId' => $envelope->getId()]]);
			$this->fail('The envelope was deleted while one of its documents was being signed.');
		} catch (LibresignException $e) {
			$this->assertSame('This document is being signed.', $e->getMessage());
		}

		foreach ([$envelope, $signing, $other] as $file) {
			$this->assertTrue($this->hasFileRecord($file->getId()), 'record of file ' . $file->getId());
			$this->assertCount(1, $this->requests->getByFileId($file->getId()), 'sign requests of file ' . $file->getId());
		}
	}

	public function testDeletingAStandaloneRequestRemovesItsRecords(): void {
		$file = $this->createFile('file', null);
		$signer = $this->createSigner($file);

		Server::get(RequestSignatureService::class)->deleteRequestSignature(['file' => ['fileId' => $file->getId()]]);

		$this->assertFalse($this->hasFileRecord($file->getId()));
		$this->assertSame([], $this->requests->getByFileId($file->getId()));
		$this->assertSame([], $this->identifications->getIdentifyMethodsFromSignRequestId($signer->getId()));
	}

	private function createFile(string $nodeType, ?int $parentId, FileStatus $status = FileStatus::ABLE_TO_SIGN): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType . '.pdf');
		$file->setUserId('admin');
		$file->setNodeType($nodeType);
		$file->setStatus($status->value);
		$file->setParentFileId($parentId);
		$file->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		$this->files->insert($file);
		return $file;
	}

	private function createSigner(File $file): SignRequest {
		$signer = new SignRequest();
		$signer->setUuid(UUIDUtil::getUUID());
		$signer->setFileId($file->getId());
		$signer->setDisplayName('Signer');
		$signer->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$signer->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		$this->requests->insert($signer);

		$method = new IdentifyMethod();
		$method->setSignRequestId($signer->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue('signer@example.test');
		$method->setMandatory(1);
		$this->identifications->insert($method);
		return $signer;
	}

	private function hasFileRecord(int $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('libresign_file')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		return $qb->executeQuery()->fetchOne() !== false;
	}
}
