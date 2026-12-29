<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

/**
 * An envelope is sent as a whole, not one document at a time.
 */
#[Group('DB')]
final class SendingADocumentOfAnEnvelopeDbTest extends TestCase {
	private IDBConnection $db;
	private IUser $owner;
	private FileMapper $files;
	private int $nextNodeId = 1000000;

	public function setUp(): void {
		parent::setUp();
		$this->owner = $this->createAccount('envelope-send-owner', 'Owner-Pass-2026!');
		$this->files = Server::get(FileMapper::class);
		$this->db = Server::get(IDBConnection::class);
		$this->db->beginTransaction();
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

	public static function documentIdentifiers(): array {
		return [
			'by UUID' => [false],
			'by node ID' => [true],
		];
	}

	public static function refusedStatusChanges(): array {
		return [
			'sent by UUID' => [FileStatus::ABLE_TO_SIGN, false],
			'sent by node ID' => [FileStatus::ABLE_TO_SIGN, true],
			'marked as deleted by UUID' => [FileStatus::DELETED, false],
			'marked as deleted by node ID' => [FileStatus::DELETED, true],
		];
	}

	#[DataProvider('refusedStatusChanges')]
	public function testADocumentCannotTakeADraftEnvelopeOutOfDraft(FileStatus $status, bool $byNodeId): void {
		$envelope = $this->createFile('envelope', null, FileStatus::DRAFT);
		$first = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);
		$second = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);

		$refused = false;
		try {
			Server::get(RequestSignatureService::class)->save([...$this->sendPayload($second, $byNodeId), 'status' => $status->value]);
		} catch (LibresignException) {
			$refused = true;
		}

		$this->assertTrue($refused, 'The status of a single document of a draft envelope was changed.');
		foreach ([$envelope, $first, $second] as $file) {
			$this->assertSame(FileStatus::DRAFT->value, $this->storedStatus($file), 'status of file ' . $file->getId());
		}
	}

	#[DataProvider('documentIdentifiers')]
	public function testADocumentOfADeletedEnvelopeCanStillBeSent(bool $byNodeId): void {
		$envelope = $this->createFile('envelope', null, FileStatus::DRAFT);
		$document = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);
		$this->files->delete($envelope);

		Server::get(RequestSignatureService::class)->save($this->sendPayload($document, $byNodeId));

		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $this->storedStatus($document));
	}

	public function testADocumentOfASentEnvelopeIsStillUpdated(): void {
		$envelope = $this->createFile('envelope', null, FileStatus::ABLE_TO_SIGN);
		$document = $this->createFile('file', $envelope->getId(), FileStatus::ABLE_TO_SIGN);

		Server::get(RequestSignatureService::class)->save($this->sendPayload($document));

		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $this->storedStatus($document));
	}

	#[DataProvider('documentIdentifiers')]
	public function testSavingADocumentOfADraftEnvelopeAsADraftIsAllowed(bool $byNodeId): void {
		$envelope = $this->createFile('envelope', null, FileStatus::DRAFT);
		$document = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);

		$saved = Server::get(RequestSignatureService::class)->save([...$this->sendPayload($document, $byNodeId), 'status' => FileStatus::DRAFT->value]);

		$this->assertSame($document->getId(), $saved->getId());
		$this->assertSame(FileStatus::DRAFT->value, $this->storedStatus($envelope));
		$this->assertSame(FileStatus::DRAFT->value, $this->storedStatus($document));
	}

	private function sendPayload(File $file, bool $byNodeId = false): array {
		$identifier = $byNodeId ? ['file' => ['nodeId' => $file->getNodeId()]] : ['uuid' => $file->getUuid()];
		return [
			...$identifier,
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'userManager' => $this->owner,
			'signers' => [],
		];
	}

	private function createFile(string $nodeType, ?int $envelopeId, FileStatus $status): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType);
		$file->setNodeId($this->nextNodeId++);
		$file->setUserId($this->owner->getUID());
		$file->setNodeType($nodeType);
		$file->setParentFileId($envelopeId);
		$file->setStatusEnum($status);
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata($nodeType === 'envelope' ? ['filesCount' => 2] : []);
		return $this->files->insert($file);
	}

	private function storedStatus(File $file): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')->from('libresign_file')->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())));
		$status = $qb->executeQuery()->fetchOne();
		$this->assertNotFalse($status, 'File ' . $file->getId() . ' is no longer stored.');
		return (int)$status;
	}
}
