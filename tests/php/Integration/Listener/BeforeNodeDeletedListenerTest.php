<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Listener;

use DateTimeInterface;
use OC\Files\Filesystem;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Jail;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Listener\BeforeNodeDeletedListener;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\CacheEntryRemovedEvent;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class BeforeNodeDeletedListenerTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const int SIGNED_NODE_ID = 808080802;
	private const string OWNER = 'libresign-move-owner';
	private const string TEAM_FOLDER = 'Team';
	private const string SIGNED_HASH = 'b5bb9d8014a0f9b1d61e21e796d78dccdf1352f23cd32812f4850b878ae4944c';

	private IDBConnection $db;
	private ?int $fileId = null;
	private ?Folder $userFolder = null;

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
	}

	public function tearDown(): void {
		if ($this->userFolder instanceof Folder) {
			self::logout();
			Filesystem::tearDown();
		}
		if ($this->fileId !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('libresign_file')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($this->fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		parent::tearDown();
	}

	public function testDeletingTheSignedFileReturnsTheRequestToDraftWithItsPolicySnapshotFrozen(): void {
		$file = new File();
		$file->setNodeId(808080801);
		$file->setSignedNodeId(self::SIGNED_NODE_ID);
		$file->setUserId('owner-user');
		$file->setUuid('c3333333-3333-4333-8333-333333333333');
		$file->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$file->setName('signed-contract');
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setMetadata(['extension' => 'pdf']);
		$this->fileId = Server::get(FileMapper::class)->insert($file)->getId();

		Server::get(BeforeNodeDeletedListener::class)->handle(
			new CacheEntryRemovedEvent($this->createMock(IStorage::class), 'signed-contract.pdf', self::SIGNED_NODE_ID, 1),
		);

		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('status', 'signed_node_id', 'metadata')
			->from('libresign_file')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->fileId, IQueryBuilder::PARAM_INT)))
			->executeQuery()
			->fetch();

		$this->assertSame(FileStatus::DRAFT->value, (int)$row['status']);
		$this->assertNull($row['signed_node_id']);
		$metadata = json_decode((string)$row['metadata'], true);
		$this->assertSame('pdf', $metadata['extension']);
		$this->assertIsString($metadata['policy_snapshot_frozen_at'] ?? null);
		$this->assertNotFalse(\DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $metadata['policy_snapshot_frozen_at']));
	}

	public function testMovingTheSignedFileToAnotherStorageKeepsTheSigningEvidence(): void {
		$this->mountTeamFolder();
		$signed = $this->userFolder->newFile('contract.signed.pdf', 'signed pdf');
		$request = $this->createSigningRequest(['signed_node_id' => $signed->getId()]);
		$before = $this->readSigningData($request);

		$moved = $this->moveToTeamFolder($signed);

		$this->assertSame($before, $this->readSigningData($request));
		$this->assertInstanceOf(\OCP\Files\File::class, $moved);
		$this->assertSame('signed pdf', $moved->getContent());
	}

	public function testMovingTheOriginalFileToAnotherStorageKeepsTheRequestLinkedToIt(): void {
		$this->mountTeamFolder();
		$original = $this->userFolder->newFile('contract.pdf', 'original pdf');
		$request = $this->createSigningRequest(['node_id' => $original->getId()]);
		$before = $this->readSigningData($request);

		$this->moveToTeamFolder($original);

		$this->assertSame($before, $this->readSigningData($request));
	}

	public function testMovingAFolderToAnotherStorageKeepsTheSigningDataOfItsFiles(): void {
		$this->mountTeamFolder();
		$folder = $this->userFolder->newFolder('Contracts');
		$original = $folder->newFile('contract.pdf', 'original pdf');
		$signed = $folder->newFile('contract.signed.pdf', 'signed pdf');
		$request = $this->createSigningRequest([
			'node_id' => $original->getId(),
			'signed_node_id' => $signed->getId(),
		]);
		$before = $this->readSigningData($request);

		$this->moveToTeamFolder($folder);

		$this->assertSame($before, $this->readSigningData($request));
	}

	public function testMovingTheEnvelopeFolderToAnotherStorageKeepsTheEnvelope(): void {
		$this->mountTeamFolder();
		$folder = $this->userFolder->newFolder('Envelope');
		$child = $folder->newFile('contract.pdf', 'original pdf');
		$envelope = $this->createSigningRequest(['node_id' => $folder->getId(), 'node_type' => 'envelope']);
		$document = $this->createSigningRequest(['node_id' => $child->getId(), 'parent_file_id' => $envelope]);
		$envelopeBefore = $this->readSigningData($envelope);
		$documentBefore = $this->readSigningData($document);

		$this->moveToTeamFolder($folder);

		$this->assertSame($envelopeBefore, $this->readSigningData($envelope));
		$this->assertSame($documentBefore, $this->readSigningData($document));
	}

	public function testMovingTheSignedFileBackFromAnotherStorageKeepsTheSigningEvidence(): void {
		$this->mountTeamFolder();
		$team = $this->userFolder->get(self::TEAM_FOLDER);
		$this->assertInstanceOf(Folder::class, $team);
		$signed = $team->newFile('contract.signed.pdf', 'signed pdf');
		$request = $this->createSigningRequest(['signed_node_id' => $signed->getId()]);
		$before = $this->readSigningData($request);
		$nodeId = $signed->getId();

		$moved = $signed->move($this->userFolder->getPath() . '/contract.signed.pdf');

		$this->assertSame($nodeId, $moved->getId());
		$this->assertSame($before, $this->readSigningData($request));
	}

	public function testCopyingTheSignedFileToAnotherStorageKeepsTheRequestLinkedToTheSource(): void {
		$this->mountTeamFolder();
		$signed = $this->userFolder->newFile('contract.signed.pdf', 'signed pdf');
		$request = $this->createSigningRequest(['signed_node_id' => $signed->getId()]);
		$before = $this->readSigningData($request);

		$copy = $signed->copy($this->teamPath($signed->getName()));

		$this->assertNotSame($signed->getId(), $copy->getId());
		$this->assertSame($before, $this->readSigningData($request));
	}

	public function testPermanentlyRemovingTheSignedFileAfterAMoveStillRemovesTheSigningData(): void {
		$this->mountTeamFolder();
		$signed = $this->userFolder->newFile('contract.signed.pdf', 'signed pdf');
		$request = $this->createSigningRequest(['signed_node_id' => $signed->getId()]);
		$signRequestIds = array_column($this->readSigningData($request)['sign_requests'], 'id');
		$this->assertSame(1, $this->countIdentifyMethods($signRequestIds));
		$moved = $this->moveToTeamFolder($signed);

		// Same call that emptying the trash or a rescan ends up making.
		$moved->getStorage()->getCache()->remove($moved->getInternalPath());

		$after = $this->readSigningData($request);
		$this->assertSame(FileStatus::DRAFT->value, $after['status']);
		$this->assertNull($after['signed_node_id']);
		$this->assertNull($after['signed_hash']);
		$this->assertSame([], $after['sign_requests']);
		$this->assertSame(0, $this->countIdentifyMethods($signRequestIds));
	}

	/**
	 * Team Folders expose a jailed directory of a storage shared by every team, so
	 * moving a node into one crosses storages while preserving its identifier.
	 */
	private function mountTeamFolder(): void {
		$this->createAccount(self::OWNER, 'move-owner-password');
		self::loginAsUser(self::OWNER);

		$teamStorage = new Temporary();
		$teamStorage->mkdir('teams');
		$teamStorage->mkdir('teams/1');
		$teamStorage->getScanner()->scan('');
		Filesystem::mount(
			new Jail(['storage' => $teamStorage, 'root' => 'teams/1']),
			[],
			'/' . self::OWNER . '/files/' . self::TEAM_FOLDER,
		);

		$this->userFolder = Server::get(IRootFolder::class)->getUserFolder(self::OWNER);
	}

	private function teamPath(string $name): string {
		return $this->userFolder->getPath() . '/' . self::TEAM_FOLDER . '/' . $name;
	}

	private function moveToTeamFolder(Node $node): Node {
		$nodeId = $node->getId();
		$sourceStorageId = $node->getStorage()->getCache()->getNumericStorageId();

		$moved = $node->move($this->teamPath($node->getName()));

		$this->assertSame($nodeId, $moved->getId(), 'The move must preserve the file identifier');
		$this->assertNotSame($sourceStorageId, $moved->getStorage()->getCache()->getNumericStorageId());
		return $moved;
	}

	private function createSigningRequest(array $columns): int {
		$file = new File();
		$file->setNodeId($columns['node_id'] ?? null);
		$file->setSignedNodeId($columns['signed_node_id'] ?? null);
		$file->setNodeType($columns['node_type'] ?? 'file');
		$file->setParentFileId($columns['parent_file_id'] ?? null);
		$file->setSignedHash(self::SIGNED_HASH);
		$file->setUserId(self::OWNER);
		$file->setUuid(self::getUniqueID('file-'));
		$file->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$file->setName('contract');
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setMetadata(['extension' => 'pdf']);
		$fileId = Server::get(FileMapper::class)->insert($file)->getId();

		$signRequest = new SignRequest();
		$signRequest->setFileId($fileId);
		$signRequest->setUuid(self::getUniqueID('sign-'));
		$signRequest->setDisplayName('Signer');
		$signRequest->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$signRequest->setSigned(new \DateTime('now', new \DateTimeZone('UTC')));
		$signRequestId = Server::get(SignRequestMapper::class)->insert($signRequest)->getId();

		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setSignRequestId($signRequestId);
		$identifyMethod->setIdentifierKey('email');
		$identifyMethod->setIdentifierValue('signer@example.com');
		$identifyMethod->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($identifyMethod);

		return $fileId;
	}

	private function readSigningData(int $fileId): array {
		$qb = $this->db->getQueryBuilder();
		$file = $qb->select('node_id', 'signed_node_id', 'signed_hash', 'status', 'metadata')
			->from('libresign_file')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeQuery()
			->fetch();
		$this->assertIsArray($file, 'The LibreSign file must still exist');
		$file['status'] = (int)$file['status'];

		$qb = $this->db->getQueryBuilder();
		$file['sign_requests'] = $qb->select('id', 'uuid', 'signed')
			->from('libresign_sign_request')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeQuery()
			->fetchAll();

		$signRequestIds = array_column($file['sign_requests'], 'id');
		$qb = $this->db->getQueryBuilder();
		$file['identify_methods'] = $qb->select('id', 'sign_request_id', 'identifier_key', 'identifier_value', 'mandatory')
			->from('libresign_identify_method')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id')
			->executeQuery()
			->fetchAll();

		return $file;
	}

	private function countIdentifyMethods(array $signRequestIds): int {
		$qb = $this->db->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('*'))
			->from('libresign_identify_method')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()
			->fetchOne();
	}
}
