<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\RequestSignatureService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

/**
 * Deleting a request while keeping its files (DELETE /sign/file_id/{fileId}).
 */
#[Group('DB')]
final class RequestDeletionKeepingFilesDbTest extends \OCA\Libresign\Tests\Unit\TestCase {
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

	public function testDeletingAStandaloneRequestRemovesItsRecords(): void {
		$file = $this->createFile('file', null);
		$signer = $this->createSigner($file);

		Server::get(RequestSignatureService::class)->deleteRequestSignature(['file' => ['fileId' => $file->getId()]]);

		$this->assertFalse($this->hasFileRecord($file->getId()));
		$this->assertSame([], $this->requests->getByFileId($file->getId()));
		$this->assertSame([], $this->identifications->getIdentifyMethodsFromSignRequestId($signer->getId()));
	}

	public static function deletionModes(): array {
		return ['keep file' => [false], 'delete file' => [true]];
	}

	#[DataProvider('deletionModes')]
	public function testDeletingAnOrphanRemovesItsRequests(bool $deleteFile): void {
		$envelope = $this->createFile('envelope', null);
		$document = $this->createFile('file', $envelope->getId());
		$this->createSigner($document);
		$this->files->delete($envelope);

		Server::get(FileService::class)->delete($document->getId(), $deleteFile);

		$this->assertFalse($this->hasFileRecord($document->getId()));
		$this->assertSame([], $this->requests->getByFileId($document->getId()));
	}

	public function testDeletingOneDocumentDecrementsTheEnvelopeCount(): void {
		$envelope = $this->createFile('envelope', null);
		$envelope->setMetadata(['filesCount' => 2]);
		$this->files->update($envelope);
		$document = $this->createFile('file', $envelope->getId());
		$this->createFile('file', $envelope->getId());

		Server::get(FileService::class)->delete($document->getId(), false);

		$this->assertFalse($this->hasFileRecord($document->getId()));
		$this->assertSame(1, $this->files->getById($envelope->getId())->getMetadata()['filesCount']);
	}

	private function createFile(string $nodeType, ?int $parentId): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType . '.pdf');
		$file->setUserId('admin');
		$file->setNodeType($nodeType);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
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
