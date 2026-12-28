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
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\NotificationDelivery\NotificationDeliveryModePolicy;
use OCA\Libresign\Service\Policy\Provider\Reminder\ReminderPolicy;
use OCA\Libresign\Service\Policy\Provider\Reminder\ReminderPolicyValue;
use OCA\Libresign\Service\ReminderService;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
final class SignRequestMapperTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private FileMapper $fileMapper;
	private SignRequestMapper $signRequestMapper;
	private IdentifyMethodMapper $identifyMethodMapper;
	private IUser $user;
	private string $userId;

	/** @var list<File> */
	private array $insertedFiles = [];

	/** @var list<SignRequest> */
	private array $insertedSignRequests = [];

	public function setUp(): void {
		parent::setUp();
		$this->fileMapper = Server::get(FileMapper::class);
		$this->signRequestMapper = Server::get(SignRequestMapper::class);
		$this->identifyMethodMapper = Server::get(IdentifyMethodMapper::class);

		$this->userId = 'search-pagination-' . uniqid();
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn($this->userId);
		$this->user->method('getEMailAddress')->willReturn($this->userId . '@example.com');
	}

	public function tearDown(): void {
		foreach ($this->insertedSignRequests as $signRequest) {
			$this->deleteNotificationDeliveries($signRequest->getId());
			$this->identifyMethodMapper->deleteBySignRequestId($signRequest->getId());
			$this->signRequestMapper->delete($signRequest);
		}
		$this->insertedSignRequests = [];
		foreach ($this->insertedFiles as $file) {
			$this->fileMapper->delete($file);
		}
		$this->insertedFiles = [];
		parent::tearDown();
	}

	/**
	 * Newest first, and files created at the same instant are ordered by
	 * descending id, so the order never changes between two queries.
	 */
	public function testOrderingIsDeterministicWhenCreationTimesAreEqual(): void {
		$expectedIds = $this->insertFilesWithTwoCreationTimes();

		$actualIds = $this->ids($this->signRequestMapper->getFilesToSearchProvider($this->user, '', 100, 0));

		$this->assertSame($expectedIds, $actualIds);
	}

	/**
	 * Reading consecutive pages must return every file exactly once:
	 * no duplicate and no skipped file.
	 */
	public function testConsecutivePagesDoNotDuplicateNorSkipFiles(): void {
		$expectedIds = $this->insertFilesWithTwoCreationTimes();
		$limit = 3;

		$collected = [];
		for ($offset = 0; $offset < count($expectedIds); $offset += $limit) {
			$page = $this->signRequestMapper->getFilesToSearchProvider($this->user, '', $limit, $offset);
			$this->assertLessThanOrEqual($limit, count($page));
			$collected = array_merge($collected, $this->ids($page));
		}

		$this->assertSame($expectedIds, $collected);
		$this->assertSame($collected, array_values(array_unique($collected)));
	}

	/**
	 * The offset is applied as is, even when it is not a multiple of the limit
	 * (the old page-based computation shifted such offsets).
	 */
	public function testOffsetNotMultipleOfLimitIsAppliedDirectly(): void {
		$expectedIds = $this->insertFilesWithTwoCreationTimes();

		$page = $this->signRequestMapper->getFilesToSearchProvider($this->user, '', 3, 2);

		$this->assertSame(array_slice($expectedIds, 2, 3), $this->ids($page));
	}

	public function testLimitIsRespected(): void {
		$this->insertFilesWithTwoCreationTimes();

		$page = $this->signRequestMapper->getFilesToSearchProvider($this->user, '', 4, 0);

		$this->assertCount(4, $page);
	}

	public function testOffsetBeyondTheLastFileReturnsNothing(): void {
		$expectedIds = $this->insertFilesWithTwoCreationTimes();

		$page = $this->signRequestMapper->getFilesToSearchProvider($this->user, '', 3, count($expectedIds));

		$this->assertSame([], $page);
	}

	/**
	 * Files created at the same instant keep a stable order in the document
	 * list, in both directions.
	 */
	public function testListOrderingByCreationTimeIsDeterministicWhenTimesAreEqual(): void {
		$older = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
		$newer = new \DateTime('2026-01-02 10:00:00', new \DateTimeZone('UTC'));

		$olderIds = [];
		for ($i = 1; $i <= 3; $i++) {
			$olderIds[] = $this->insertFile('list-older-' . $i, $older)->getId();
		}
		$newerIds = [];
		for ($i = 1; $i <= 3; $i++) {
			$newerIds[] = $this->insertFile('list-newer-' . $i, $newer)->getId();
		}

		$ascendingOlder = $olderIds;
		sort($ascendingOlder);
		$ascendingNewer = $newerIds;
		sort($ascendingNewer);

		$this->assertSame(
			array_merge($ascendingOlder, $ascendingNewer),
			$this->listIds('created_at', 'asc')
		);
		$this->assertSame(
			array_merge(array_reverse($ascendingNewer), array_reverse($ascendingOlder)),
			$this->listIds('created_at', 'desc')
		);
	}

	/**
	 * Files with the same name keep a stable order in the document list.
	 */
	public function testListOrderingByNameIsDeterministicWhenNamesAreEqual(): void {
		$now = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));

		$betaIds = [];
		$alphaIds = [];
		$betaIds[] = $this->insertFile('list-beta-1', $now, 'beta.pdf')->getId();
		$alphaIds[] = $this->insertFile('list-alpha-1', $now, 'alpha.pdf')->getId();
		$betaIds[] = $this->insertFile('list-beta-2', $now, 'beta.pdf')->getId();
		$alphaIds[] = $this->insertFile('list-alpha-2', $now, 'alpha.pdf')->getId();
		$alphaIds[] = $this->insertFile('list-alpha-3', $now, 'alpha.pdf')->getId();

		sort($betaIds);
		sort($alphaIds);

		$this->assertSame(
			array_merge($alphaIds, $betaIds),
			$this->listIds('name', 'asc')
		);
		$this->assertSame(
			array_merge(array_reverse($betaIds), array_reverse($alphaIds)),
			$this->listIds('name', 'desc')
		);
	}

	/**
	 * Files with the same status keep a stable order in the document list.
	 */
	public function testListOrderingByStatusIsDeterministicWhenStatusesAreEqual(): void {
		$now = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));

		$ableToSignIds = [];
		$partiallySignedIds = [];
		$partiallySignedIds[] = $this->insertFile('list-partial-1', $now, null, FileStatus::PARTIAL_SIGNED->value)->getId();
		$ableToSignIds[] = $this->insertFile('list-able-1', $now, null, FileStatus::ABLE_TO_SIGN->value)->getId();
		$ableToSignIds[] = $this->insertFile('list-able-2', $now, null, FileStatus::ABLE_TO_SIGN->value)->getId();
		$partiallySignedIds[] = $this->insertFile('list-partial-2', $now, null, FileStatus::PARTIAL_SIGNED->value)->getId();
		$ableToSignIds[] = $this->insertFile('list-able-3', $now, null, FileStatus::ABLE_TO_SIGN->value)->getId();

		sort($ableToSignIds);
		sort($partiallySignedIds);

		$this->assertSame(
			array_merge($ableToSignIds, $partiallySignedIds),
			$this->listIds('status', 'asc')
		);
		$this->assertSame(
			array_merge(array_reverse($partiallySignedIds), array_reverse($ableToSignIds)),
			$this->listIds('status', 'desc')
		);
	}

	/**
	 * Files with the same signer count keep a stable order in the document list.
	 */
	public function testListOrderingBySignersIsDeterministicWhenCountsAreEqual(): void {
		$now = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));

		$ids = [];
		for ($i = 1; $i <= 4; $i++) {
			$ids[] = $this->insertFile('list-signers-' . $i, $now)->getId();
		}
		sort($ids);

		$this->assertSame($ids, $this->listIds('signers', 'asc'));
		$this->assertSame(array_reverse($ids), $this->listIds('signers', 'desc'));
	}

	/**
	 * Reading consecutive list pages must return every file exactly once,
	 * even when equal sort values straddle a page boundary.
	 */
	public function testListConsecutivePagesDoNotDuplicateNorSkipFiles(): void {
		$expectedIds = $this->insertFilesWithTwoCreationTimes();
		$length = 3;
		$pageCount = (int)ceil(count($expectedIds) / $length);

		$collected = [];
		for ($page = 1; $page <= $pageCount; $page++) {
			$pageIds = $this->listIds('created_at', 'desc', $page, $length);
			$this->assertLessThanOrEqual($length, count($pageIds));
			$collected = array_merge($collected, $pageIds);
		}

		$this->assertSame($expectedIds, $collected);
		$this->assertSame($collected, array_values(array_unique($collected)));
	}

	/**
	 * @return list<int>
	 */
	private function listIds(string $sortBy, string $direction, ?int $page = 1, ?int $length = 100): array {
		$result = $this->signRequestMapper->getFilesAssociatedFilesWithMe(
			$this->user,
			[],
			$page,
			$length,
			[
				'sortBy' => $sortBy,
				'sortDirection' => $direction,
			]
		);

		return $this->ids($result['data']);
	}

	/**
	 * A document with two signers and three identification methods per
	 * signer joins to six rows, but pagination must count it once, so
	 * no nonexistent additional pages are advertised.
	 */
	public function testPaginationTotalCountsEachDocumentOnce(): void {
		$file = $this->insertFile('count-target', new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')));
		$this->insertSignersWithIdentifyMethods($file, 2, 3);

		$result = $this->signRequestMapper->getFilesAssociatedFilesWithMe($this->user, [], 1, 10);

		$this->assertSame([$file->getId()], $this->ids($result['data']));
		$this->assertSame(1, $result['pagination']->count());
		$this->assertSame(1, $result['pagination']->getNbResults());
		$this->assertSame(1, $result['pagination']->getNbPages());
		$this->assertSame(1, $result['pagination']->getPagination(1, 10)['total']);
	}

	/**
	 * The count query must apply the same filters as the list query:
	 * a filtered-out document with several signers must not inflate
	 * the total of the documents that do match.
	 */
	public function testPaginationTotalUsesSameFiltersAsList(): void {
		$now = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
		$target = $this->insertFile('count-target', $now);
		$this->insertSignersWithIdentifyMethods($target, 2, 3);
		$other = $this->insertFile('count-other', $now);
		$this->insertSignersWithIdentifyMethods($other, 2, 3);

		$result = $this->signRequestMapper->getFilesAssociatedFilesWithMe(
			$this->user,
			['fileName' => 'count-target'],
			1,
			10
		);

		$this->assertSame([$target->getId()], $this->ids($result['data']));
		$this->assertSame(1, $result['pagination']->getPagination(1, 10)['total']);
	}

	/**
	 * Reminders say "you have a document to sign". Only people who can sign
	 * the document now may receive them.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testRemindersOnlyGoToSignersWhoCanSignNow(): void {
		$file = $this->insertFile('reminders', new \DateTime('2026-01-01 10:00:00'), status: FileStatus::ABLE_TO_SIGN->value);
		$this->insertParticipantWithEmail($file, 'can sign now', SignRequestStatus::ABLE_TO_SIGN);
		$this->insertParticipantWithEmail($file, 'waiting for their turn', SignRequestStatus::DRAFT);
		$this->insertParticipantWithEmail($file, 'observer', SignRequestStatus::OBSERVING);
		$this->insertParticipantWithEmail($file, 'rejected', SignRequestStatus::REJECTED);
		$this->insertParticipantWithEmail($file, 'signed', SignRequestStatus::SIGNED, signed: true);

		$policyService = Server::get(PolicyService::class);
		$policyService->saveSystem(NotificationDeliveryModePolicy::KEY, NotificationDeliveryModePolicy::MODE_SYNC, false);
		$policyService->saveSystem(ReminderPolicy::KEY, ReminderPolicyValue::encode([
			'days_before' => 1,
			'days_between' => 1,
			'max' => 5,
			'send_timer' => '10:00',
		]), false);

		Server::get(ReminderService::class)->sendReminders();

		$reminded = [];
		foreach ($this->insertedSignRequests as $signRequest) {
			$metadata = $this->signRequestMapper->getByIdUncached($signRequest->getId())->getMetadata();
			if (count($metadata['notify']) > 1) {
				$reminded[] = $signRequest->getDisplayName();
			}
		}
		$this->assertSame(['can sign now'], $reminded);
	}

	private function deleteNotificationDeliveries(int $signRequestId): void {
		$delete = Server::get(IDBConnection::class)->getQueryBuilder();
		$delete->delete('libresign_notification_delivery')
			->where($delete->expr()->eq('sign_request_id', $delete->createNamedParameter($signRequestId)))
			->executeStatement();
	}

	private function insertParticipantWithEmail(File $file, string $name, SignRequestStatus $status, bool $signed = false): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setUuid(bin2hex(random_bytes(16)));
		$signRequest->setFileId($file->getId());
		$signRequest->setStatusEnum($status);
		$signRequest->setCreatedAt(new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')));
		$signRequest->setDisplayName($name);
		$signRequest->setMetadata(['notify' => [['method' => 'mail', 'date' => strtotime('-2 days')]]]);
		if ($signed) {
			$signRequest->setSigned(new \DateTime('2026-01-02 10:00:00', new \DateTimeZone('UTC')));
		}
		$inserted = $this->signRequestMapper->insert($signRequest);
		$this->insertedSignRequests[] = $inserted;

		$method = new IdentifyMethod();
		$method->setSignRequestId($inserted->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue(str_replace(' ', '-', $name) . '-' . uniqid() . '@example.com');
		$method->setMandatory(1);
		$this->identifyMethodMapper->insert($method);
		return $inserted;
	}

	/**
	 * Inserts 3 recent files and 4 older ones. Inside each group all files
	 * share the exact same creation time.
	 *
	 * @return list<int> ids in the order the search must return them
	 */
	private function insertFilesWithTwoCreationTimes(): array {
		$older = new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
		$newer = new \DateTime('2026-01-02 10:00:00', new \DateTimeZone('UTC'));

		$olderIds = [];
		for ($i = 1; $i <= 4; $i++) {
			$olderIds[] = $this->insertFile('older-' . $i, $older)->getId();
		}
		$newerIds = [];
		for ($i = 1; $i <= 3; $i++) {
			$newerIds[] = $this->insertFile('newer-' . $i, $newer)->getId();
		}

		rsort($newerIds);
		rsort($olderIds);
		return array_merge($newerIds, $olderIds);
	}

	private function insertFile(string $label, \DateTime $createdAt, ?string $name = null, ?int $status = null): File {
		$file = new File();
		$file->setNodeId(random_int(100000, 999999999));
		$file->setUserId($this->userId);
		$file->setUuid(UUIDUtil::getUUID());
		$file->setCreatedAt(clone $createdAt);
		$file->setName($name ?? ('search-pagination-' . $label . '.pdf'));
		$file->setStatus($status ?? FileStatus::DRAFT->value);

		$inserted = $this->fileMapper->insert($file);
		$this->insertedFiles[] = $inserted;
		return $inserted;
	}

	private function insertSignersWithIdentifyMethods(File $file, int $signerCount, int $methodCountPerSigner): void {
		$keys = ['account', 'email', 'signal'];
		for ($s = 0; $s < $signerCount; $s++) {
			$signRequest = new SignRequest();
			$signRequest->setUuid(bin2hex(random_bytes(16)));
			$signRequest->setFileId($file->getId());
			$signRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
			$signRequest->setCreatedAt(new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')));
			$signRequest->setDisplayName('Signer ' . ($s + 1));
			$inserted = $this->signRequestMapper->insert($signRequest);
			$this->insertedSignRequests[] = $inserted;

			for ($m = 0; $m < $methodCountPerSigner; $m++) {
				$method = new IdentifyMethod();
				$method->setSignRequestId($inserted->getId());
				$method->setIdentifierKey($keys[$m]);
				$method->setIdentifierValue('signer' . $s . '-' . $keys[$m] . '@example.com');
				$method->setMandatory(1);
				$this->identifyMethodMapper->insert($method);
			}
		}
	}

	/**
	 * @param list<File> $files
	 * @return list<int>
	 */
	private function ids(array $files): array {
		return array_map(static fn (File $file): int => $file->getId(), $files);
	}
}
