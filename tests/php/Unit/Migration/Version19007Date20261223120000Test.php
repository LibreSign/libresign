<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use OC\Migration\NullOutput;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Migration\Version19007Date20261223120000;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
final class Version19007Date20261223120000Test extends \Test\TestCase {
	private const array NOTIFIED = ['notify' => [['method' => 'email', 'date' => 1733000000]]];

	private IDBConnection $db;

	public function setUp(): void {
		parent::setUp();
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

	public function testASignerLeftInDraftOnAPartiallySignedFileCanSignAgain(): void {
		$file = $this->createFile(FileStatus::PARTIAL_SIGNED, SignatureFlow::NUMERIC_NONE);
		$signed = $this->createSignRequest($file, SignRequestStatus::SIGNED, self::NOTIFIED, signed: true);
		$stuck = $this->createSignRequest($file, SignRequestStatus::DRAFT, self::NOTIFIED);
		$canSign = $this->createSignRequest($file, SignRequestStatus::ABLE_TO_SIGN, self::NOTIFIED);

		$this->runMigration();

		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN->value, $this->statusOf($stuck));
		$this->assertSame(SignRequestStatus::SIGNED->value, $this->statusOf($signed));
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN->value, $this->statusOf($canSign));
	}

	public static function draftsThatAreKept(): array {
		$parallel = SignatureFlow::NUMERIC_PARALLEL;
		return [
			'waiting for first signature' => [FileStatus::ABLE_TO_SIGN, $parallel, self::NOTIFIED, false],
			'first notified at cutoff' => [FileStatus::PARTIAL_SIGNED, $parallel, ['notify' => [['date' => 1771286400]]], false],
			'first notified after cutoff' => [FileStatus::PARTIAL_SIGNED, $parallel, ['notify' => [['date' => 1771286401]]], false],
			'no reliable timestamp' => [FileStatus::PARTIAL_SIGNED, $parallel, ['notify' => [[], ['date' => 0], ['date' => 'invalid']]], false],
			'never notified' => [FileStatus::PARTIAL_SIGNED, $parallel, [], false],
			'notification history empty' => [FileStatus::PARTIAL_SIGNED, $parallel, ['notify' => []], false],
			'waiting for its turn in an ordered flow' => [FileStatus::PARTIAL_SIGNED, SignatureFlow::NUMERIC_ORDERED_NUMERIC, self::NOTIFIED, false],
			'already signed' => [FileStatus::PARTIAL_SIGNED, $parallel, self::NOTIFIED, true],
			'the file is a draft again' => [FileStatus::DRAFT, $parallel, self::NOTIFIED, false],
			'the file is signed' => [FileStatus::SIGNED, $parallel, self::NOTIFIED, false],
		];
	}

	#[DataProvider('draftsThatAreKept')]
	public function testADraftWithAReasonToBeOneIsKept(FileStatus $fileStatus, int $flow, array $metadata, bool $signed): void {
		$file = $this->createFile($fileStatus, $flow);
		$draft = $this->createSignRequest($file, SignRequestStatus::DRAFT, $metadata, $signed);

		$this->runMigration();

		$this->assertSame(SignRequestStatus::DRAFT->value, $this->statusOf($draft));
	}

	public function testLegacyNotificationWithALaterReminderIsRepairedOnce(): void {
		$file = $this->createFile(FileStatus::PARTIAL_SIGNED, SignatureFlow::NUMERIC_PARALLEL);
		// History can be out of order. The earliest notification is one second before the cutoff.
		$stuck = $this->createSignRequest($file, SignRequestStatus::DRAFT, ['notify' => [
			['method' => 'email', 'date' => 1771286401],
			['method' => 'email', 'date' => 1771286399],
		]]);

		$this->runMigration();
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN->value, $this->statusOf($stuck));
		$this->runMigration();
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN->value, $this->statusOf($stuck));
	}

	private function runMigration(): void {
		(new Version19007Date20261223120000($this->db))->postSchemaChange(new NullOutput(), static fn (): null => null, []);
	}

	private function createFile(FileStatus $status, int $flow): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('contract.pdf');
		$file->setUserId('admin');
		$file->setNodeType('file');
		$file->setStatusEnum($status);
		$file->setSignatureFlow($flow);
		$file->setCreatedAt(new \DateTime('-1 year'));
		return Server::get(FileMapper::class)->insert($file);
	}

	private function createSignRequest(File $file, SignRequestStatus $status, array $metadata, bool $signed = false): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setUuid(UUIDUtil::getUUID());
		$signRequest->setFileId($file->getId());
		$signRequest->setDisplayName('Signer');
		$signRequest->setStatusEnum($status);
		$signRequest->setMetadata($metadata);
		$signRequest->setCreatedAt(new \DateTime('-1 year'));
		if ($signed) {
			$signRequest->setSigned(new \DateTime('-6 months'));
		}
		return Server::get(SignRequestMapper::class)->insert($signRequest);
	}

	private function statusOf(SignRequest $signRequest): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')->from('libresign_sign_request')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequest->getId())));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
