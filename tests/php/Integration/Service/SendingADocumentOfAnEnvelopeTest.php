<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\Integration\TestCase;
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
final class SendingADocumentOfAnEnvelopeTest extends TestCase {
	private IUser $owner;
	private FileMapper $files;
	private int $nextNodeId = 1000000;

	public function setUp(): void {
		parent::setUp();
		$this->owner = $this->createAccount('envelope-send-owner', 'Owner-Pass-2026!');
		$this->files = Server::get(FileMapper::class);
	}

	public static function documentIdentifiers(): array {
		return [
			'by UUID' => [false],
			'by node ID' => [true],
		];
	}

	#[DataProvider('documentIdentifiers')]
	public function testADocumentOfADraftEnvelopeCannotBeSentOnItsOwn(bool $byNodeId): void {
		$envelope = $this->createFile('envelope', null, FileStatus::DRAFT);
		$first = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);
		$second = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);

		try {
			Server::get(RequestSignatureService::class)->save($this->sendPayload($second, $byNodeId));
			$this->fail('A single document of a draft envelope was sent.');
		} catch (LibresignException $e) {
			$this->assertSame('Send the envelope to request signatures on its documents.', $e->getMessage());
		}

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

	public function testDeletingADraftDocumentByUuidIsNotSendingIt(): void {
		$envelope = $this->createFile('envelope', null, FileStatus::DRAFT);
		$document = $this->createFile('file', $envelope->getId(), FileStatus::DRAFT);

		Server::get(RequestSignatureService::class)->save([...$this->sendPayload($document), 'status' => FileStatus::DELETED->value]);

		$this->assertSame(FileStatus::DELETED->value, $this->storedStatus($document));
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
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('status')->from('libresign_file')->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
