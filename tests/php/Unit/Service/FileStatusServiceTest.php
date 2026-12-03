<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use DateTimeInterface;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\SignRequest\StatusCacheService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FileStatusServiceTest extends TestCase {
	private FileMapper|MockObject $fileMapper;
	private StatusCacheService|MockObject $statusCacheService;
	private FileStatusService $service;
	private SignRequestMapper&MockObject $signRequestMapper;

	protected function setUp(): void {
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->statusCacheService = $this->createMock(StatusCacheService::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->service = new FileStatusService($this->fileMapper, $this->statusCacheService, $this->signRequestMapper, $this->createMock(\OCP\IDBConnection::class));
	}

	public function testQueuedSigningStatusIsNotPublishedBeforeCommit(): void {
		$file = new FileEntity();
		$file->setUuid('file-uuid');
		$file->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
		$this->fileMapper->expects($this->once())->method('updateWithoutCache')->with($file)->willReturn($file);
		$this->statusCacheService->expects($this->never())->method('setStatus');
		$this->service->updateForQueuedJob($file);
	}

	public function testCommittedEnqueueDoesNotOverwriteNewerSigningProgress(): void {
		$file = new FileEntity();
		$file->setUuid('file-uuid');
		$file->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
		$this->fileMapper->expects($this->never())->method('update');
		$this->fileMapper->expects($this->once())->method('invalidateEntityCache')->with($file);
		$this->statusCacheService->expects($this->once())->method('invalidateStatus')->with('file-uuid');
		$this->statusCacheService->expects($this->never())->method('setStatus');
		$this->service->onQueuedJobCommitted($file);
	}

	public function testStatusPersistenceDoesNotDispatchEvents(): void {
		$file = new FileEntity();
		$file->setId(11);
		$file->setUuid('ready-uuid');
		$file->setStatus(FileStatus::DRAFT->value);

		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);

		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
	}

	public function testRepeatedReadyTransitionsReceiveUniquePersistedIdentifiers(): void {
		$file = new FileEntity();
		$file->setId(11);
		$file->setUuid('repeat-ready');
		$file->setStatus(FileStatus::DRAFT->value);
		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);
		$first = $file->getMetadata()['ready_event_id'] ?? null;
		$this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);

		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);
		$this->assertSame($first, $file->getMetadata()['ready_event_id']);

		$file->setStatus(FileStatus::DRAFT->value);
		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);
		$this->assertNotSame($first, $file->getMetadata()['ready_event_id']);
	}

	public function testChildUpgradeMarksTheEnvelopeReadyTransitionOnly(): void {
		$envelope = new FileEntity();
		$envelope->setId(45);
		$envelope->setUuid('envelope-ready');
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::DRAFT->value);
		$child = new FileEntity();
		$child->setId(46);
		$child->setUuid('child-ready');
		$child->setParentFileId(45);
		$child->setStatus(FileStatus::DRAFT->value);
		$this->fileMapper->method('getByIdForUpdate')->with(45)->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->with(45)->willReturn([$child]);

		$this->service->updateFileStatusIfUpgrade($child, FileStatus::ABLE_TO_SIGN->value);

		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $envelope->getStatus());
		$this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $envelope->getMetadata()['ready_event_id']);
		$this->assertArrayNotHasKey('ready_event_id', $child->getMetadata() ?? []);
	}

	#[DataProvider('dataFileStatusUpgrade')]
	public function testUpdateFileStatusIfUpgrade(int $currentStatus, int $newStatus, bool $shouldUpdate): void {
		$file = new FileEntity();
		$file->setStatus($currentStatus);

		if ($shouldUpdate) {
			$this->fileMapper->expects($this->once())
				->method('update')
				->with($file)
				->willReturn($file);
		} else {
			$this->fileMapper->expects($this->never())->method('update');
		}

		$result = $this->service->updateFileStatusIfUpgrade($file, $newStatus);

		$expectedStatus = $shouldUpdate ? $newStatus : $currentStatus;
		$this->assertEquals($expectedStatus, $result->getStatus());
	}

	public static function dataFileStatusUpgrade(): array {
		$draft = FileStatus::DRAFT->value;
		$able = FileStatus::ABLE_TO_SIGN->value;
		$partial = FileStatus::PARTIAL_SIGNED->value;
		$signed = FileStatus::SIGNED->value;
		$deleted = FileStatus::DELETED->value;

		return [
			[$draft, $able, true],
			[$draft, $partial, true],
			[$draft, $signed, true],
			[$draft, $deleted, true],
			[$able, $partial, true],
			[$able, $signed, true],
			[$able, $deleted, true],
			[$partial, $signed, true],
			[$partial, $deleted, true],
			[$signed, $deleted, true],
			[$able, $draft, false],
			[$partial, $draft, false],
			[$partial, $able, false],
			[$signed, $draft, false],
			[$signed, $able, false],
			[$signed, $partial, false],
			[$deleted, $draft, false],
		];
	}

	#[DataProvider('dataCanNotifySigners')]
	public function testCanNotifySigners(?int $fileStatus, bool $expected): void {
		$result = $this->service->canNotifySigners($fileStatus);
		$this->assertEquals($expected, $result);
	}

	public function testUpdateFileStatusIfUpgradeSetsStatusChangedAt(): void {
		$file = new FileEntity();
		$file->setStatus(FileStatus::DRAFT->value);

		$this->fileMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (FileEntity $updated) {
				$this->assertStatusChangedAtSet($updated);
				return true;
			}));

		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);
	}

	public function testChildUpdateCanDeferParentPropagation(): void {
		$child = new FileEntity();
		$child->setId(2);
		$child->setUuid('child-uuid');
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::SIGNED);
		$this->fileMapper->expects($this->once())->method('update')->with($child)->willReturn($child);
		$parent = new FileEntity();
		$parent->setId(1);
		$parent->setUuid('parent-uuid');
		$parent->setNodeType('envelope');
		$parent->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$this->fileMapper->method('getById')->with(1)->willReturn($parent);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$child]);
		$this->statusCacheService->expects($this->once())->method('setStatus')->with('child-uuid', FileStatus::SIGNED->value);
		$this->assertSame($child, $this->service->update($child, propagateToParent: false));
		$this->assertSame(FileStatus::ABLE_TO_SIGN, $parent->getStatusEnum());
	}

	public function testUpdateSetsStatusChangedAt(): void {
		$file = new FileEntity();
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$this->fileMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (FileEntity $updated) {
				$this->assertStatusChangedAtSet($updated);
				return true;
			}));

		$this->service->update($file);
	}

	public static function dataCanNotifySigners(): array {
		return [
			[FileStatus::DRAFT->value, false],
			[FileStatus::ABLE_TO_SIGN->value, true],
			[FileStatus::PARTIAL_SIGNED->value, false],
			[FileStatus::SIGNED->value, false],
			[FileStatus::DELETED->value, false],
			[null, false],
		];
	}

	#[DataProvider('dataPropagateStatusToParent')]
	public function testPropagateStatusToParent(array $childrenStatuses, int $expectedEnvelopeStatus, int $currentEnvelopeStatus): void {
		$parentId = 1;
		$envelope = new FileEntity();
		$envelope->setId($parentId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus($currentEnvelopeStatus);

		$children = [];
		foreach ($childrenStatuses as $index => $status) {
			$child = new FileEntity();
			$child->setId($index + 10);
			$child->setStatus($status);
			$children[] = $child;
		}

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($parentId)
			->willReturn($children);

		if ($currentEnvelopeStatus !== $expectedEnvelopeStatus) {
			$this->fileMapper->expects($this->once())
				->method('updateWithoutCache')
				->with($this->callback(fn (FileEntity $file) => $file->getStatus() === $expectedEnvelopeStatus));
		} else {
			$this->fileMapper->expects($this->never())->method('updateWithoutCache');
		}

		$this->service->propagateStatusToParent($parentId);
	}

	public function testPropagateStatusToParentSetsStatusChangedAt(): void {
		$parentId = 99;
		$envelope = new FileEntity();
		$envelope->setId($parentId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::DRAFT->value);

		$child = new FileEntity();
		$child->setStatus(FileStatus::PARTIAL_SIGNED->value);

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($parentId)
			->willReturn([$child]);

		$this->fileMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (FileEntity $updated) {
				$this->assertStatusChangedAtSet($updated);
				$this->assertEquals(FileStatus::PARTIAL_SIGNED->value, $updated->getStatus());
				return true;
			}));

		$this->service->propagateStatusToParent($parentId);
	}

	public static function dataPropagateStatusToParent(): array {
		$draft = FileStatus::DRAFT->value;
		$able = FileStatus::ABLE_TO_SIGN->value;
		$partial = FileStatus::PARTIAL_SIGNED->value;
		$signed = FileStatus::SIGNED->value;
		$canceled = FileStatus::CANCELED->value;

		return [
			'all draft' => [[$draft, $draft, $draft], $draft, $draft],
			'all able to sign' => [[$able, $able, $able], $able, $draft],
			'all partial signed' => [[$partial, $partial, $partial], $partial, $draft],
			'all signed' => [[$signed, $signed, $signed], $signed, $draft],
			'mixed draft and able' => [[$draft, $able, $draft], $able, $draft],
			'mixed able and partial' => [[$able, $partial, $able], $partial, $draft],
			'mixed partial and signed' => [[$partial, $signed, $partial], $partial, $draft],
			'mixed draft, able and partial' => [[$draft, $able, $partial], $partial, $draft],
			'mixed all statuses' => [[$draft, $able, $partial, $signed], $partial, $draft],
			'one signed, rest draft' => [[$draft, $draft, $signed], $partial, $draft],
			'signed and canceled documents complete the envelope' => [[$signed, $canceled], $signed, $partial],
			'canceled document beside one still able to sign' => [[$canceled, $able], $able, $able],
			'canceled document beside one partially signed' => [[$canceled, $partial], $partial, $able],
			'all documents canceled' => [[$canceled, $canceled], $canceled, $able],
		];
	}

	public function testPropagateStatusToParentWhenParentNotFound(): void {
		$parentId = 999;

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$this->fileMapper->expects($this->never())->method('getChildrenFiles');
		$this->fileMapper->expects($this->never())->method('updateWithoutCache');

		$this->service->propagateStatusToParent($parentId);
	}

	public function testPropagateStatusToParentWhenParentIsNotEnvelope(): void {
		$parentId = 1;
		$file = new FileEntity();
		$file->setId($parentId);
		$file->setNodeType('file');

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willReturn($file);

		$this->fileMapper->expects($this->never())->method('getChildrenFiles');
		$this->fileMapper->expects($this->never())->method('updateWithoutCache');

		$this->service->propagateStatusToParent($parentId);
	}

	public function testPropagateStatusToParentWhenNoChildren(): void {
		$parentId = 1;
		$envelope = new FileEntity();
		$envelope->setId($parentId);
		$envelope->setNodeType('envelope');

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($parentId)
			->willReturn([]);

		$this->fileMapper->expects($this->never())->method('updateWithoutCache');

		$this->service->propagateStatusToParent($parentId);
	}

	public function testPropagateStatusToParentDoesNotUpdateIfStatusUnchanged(): void {
		$parentId = 1;
		$envelope = new FileEntity();
		$envelope->setId($parentId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::SIGNED->value);

		$child1 = new FileEntity();
		$child1->setStatus(FileStatus::SIGNED->value);
		$child2 = new FileEntity();
		$child2->setStatus(FileStatus::SIGNED->value);

		$this->fileMapper->expects($this->once())
			->method('getByIdForUpdate')
			->with($parentId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($parentId)
			->willReturn([$child1, $child2]);

		$this->fileMapper->expects($this->never())->method('updateWithoutCache');

		$this->service->propagateStatusToParent($parentId);
	}

	public function testPropagateStatusToChildrenUpdatesAllChildren(): void {
		$envelopeId = 1;
		$newStatus = FileStatus::ABLE_TO_SIGN->value;

		$envelope = new FileEntity();
		$envelope->setId($envelopeId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus($newStatus);

		$child1 = new FileEntity();
		$child1->setId(10);
		$child1->setStatus(FileStatus::DRAFT->value);

		$child2 = new FileEntity();
		$child2->setId(11);
		$child2->setStatus(FileStatus::DRAFT->value);

		$children = [$child1, $child2];

		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($envelopeId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($envelopeId)
			->willReturn($children);

		$this->fileMapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(fn (FileEntity $file) => $file->getStatus() === $newStatus));

		$this->service->propagateStatusToChildren($envelopeId, $newStatus);
	}

	public function testPropagateStatusToChildrenSetsStatusChangedAt(): void {
		$envelopeId = 50;
		$newStatus = FileStatus::ABLE_TO_SIGN->value;

		$envelope = new FileEntity();
		$envelope->setId($envelopeId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus($newStatus);

		$child1 = new FileEntity();
		$child1->setId(500);
		$child1->setStatus(FileStatus::DRAFT->value);

		$child2 = new FileEntity();
		$child2->setId(501);
		$child2->setStatus(FileStatus::PARTIAL_SIGNED->value);

		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($envelopeId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($envelopeId)
			->willReturn([$child1, $child2]);

		$updatedIds = [];
		$this->fileMapper->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(function (FileEntity $file) use (&$updatedIds) {
				$this->assertStatusChangedAtSet($file);
				$updatedIds[] = $file->getId();
				return $file;
			});

		$this->service->propagateStatusToChildren($envelopeId, $newStatus);

		$this->assertEqualsCanonicalizing([500, 501], $updatedIds);
	}

	public function testPropagateStatusToChildrenWhenEnvelopeNotFound(): void {
		$envelopeId = 999;
		$newStatus = FileStatus::ABLE_TO_SIGN->value;

		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($envelopeId)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$this->fileMapper->expects($this->never())->method('getChildrenFiles');
		$this->fileMapper->expects($this->never())->method('update');

		$this->service->propagateStatusToChildren($envelopeId, $newStatus);
	}

	public function testPropagateStatusToChildrenWhenNotEnvelope(): void {
		$fileId = 1;
		$newStatus = FileStatus::ABLE_TO_SIGN->value;

		$file = new FileEntity();
		$file->setId($fileId);
		$file->setNodeType('file');

		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($fileId)
			->willReturn($file);

		$this->fileMapper->expects($this->never())->method('getChildrenFiles');
		$this->fileMapper->expects($this->never())->method('update');

		$this->service->propagateStatusToChildren($fileId, $newStatus);
	}

	public function testPropagateStatusToChildrenSkipsChildrenWithSameStatus(): void {
		$envelopeId = 1;
		$newStatus = FileStatus::ABLE_TO_SIGN->value;

		$envelope = new FileEntity();
		$envelope->setId($envelopeId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus($newStatus);

		$child1 = new FileEntity();
		$child1->setId(10);
		$child1->setStatus(FileStatus::ABLE_TO_SIGN->value); // Already has the new status

		$child2 = new FileEntity();
		$child2->setId(11);
		$child2->setStatus(FileStatus::DRAFT->value); // Needs update

		$children = [$child1, $child2];

		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($envelopeId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($envelopeId)
			->willReturn($children);

		// Should only update child2, not child1
		$this->fileMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (FileEntity $file) => $file->getId() === 11 && $file->getStatus() === $newStatus));

		$this->service->propagateStatusToChildren($envelopeId, $newStatus);
	}

	/**
	 * Test to ensure envelope status is properly propagated to children files
	 * This addresses the bug where envelope status changes but children remain in DRAFT
	 */
	public function testPropagateStatusFromEnvelopeToChildrenWhenSignersAdded(): void {
		// Setup: Envelope with ABLE_TO_SIGN status
		$envelopeId = 1;
		$envelope = new FileEntity();
		$envelope->setId($envelopeId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);

		// Setup: Children files with DRAFT status (the bug scenario)
		$child1 = new FileEntity();
		$child1->setId(10);
		$child1->setStatus(FileStatus::DRAFT->value);

		$child2 = new FileEntity();
		$child2->setId(11);
		$child2->setStatus(FileStatus::DRAFT->value);

		$children = [$child1, $child2];

		// Mock expectations
		$this->fileMapper->expects($this->once())
			->method('getById')
			->with($envelopeId)
			->willReturn($envelope);

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($envelopeId)
			->willReturn($children);

		// Both children should be updated to ABLE_TO_SIGN
		$updateCount = 0;
		$this->fileMapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(function (FileEntity $file) use (&$updateCount) {
				$updateCount++;
				// Verify status is updated correctly
				$this->assertEquals(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
				// Verify it's one of our children
				$this->assertContains($file->getId(), [10, 11]);
				return true;
			}));

		// Execute: Propagate status from envelope to children
		$this->service->propagateStatusToChildren($envelopeId, FileStatus::ABLE_TO_SIGN->value);

		// Assert: Both children were updated
		$this->assertEquals(2, $updateCount, 'Both children should have been updated');
	}

	public function testEnvelopeStatusTransitionFromDraftToAbleToSign(): void {
		// This test simulates the complete workflow:
		// 1. Envelope is created (STATUS_DRAFT)
		// 2. Files are added to envelope (all STATUS_DRAFT)
		// 3. Signers are added to envelope (envelope changes to STATUS_ABLE_TO_SIGN)
		// 4. Children should also change to STATUS_ABLE_TO_SIGN

		$envelopeId = 1;
		$envelope = new FileEntity();
		$envelope->setId($envelopeId);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$child1 = new FileEntity();
		$child1->setId(10);
		$child1->setStatus(FileStatus::DRAFT->value);

		$child2 = new FileEntity();
		$child2->setId(11);
		$child2->setStatus(FileStatus::DRAFT->value);

		$this->fileMapper->method('getById')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$child1, $child2]);

		$updatedFiles = [];
		$this->fileMapper->method('update')
			->willReturnCallback(function (FileEntity $file) use (&$updatedFiles) {
				$updatedFiles[] = [
					'id' => $file->getId(),
					'status' => $file->getStatus(),
				];
				return $file;
			});

		$this->service->propagateStatusToChildren($envelopeId, FileStatus::ABLE_TO_SIGN->value);

		// Verify both children were updated
		$this->assertCount(2, $updatedFiles);

		foreach ($updatedFiles as $updated) {
			$this->assertEquals(FileStatus::ABLE_TO_SIGN->value, $updated['status']);
			$this->assertContains($updated['id'], [10, 11]);
		}
	}

	public function testARequestFreezesItsPolicySnapshotTheFirstTimeItEntersTheSigningFlow(): void {
		$file = new FileEntity();
		$file->setStatus(FileStatus::DRAFT->value);

		$this->fileMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (FileEntity $updated): bool {
				$this->assertPolicySnapshotFrozenAtSet($updated);
				return true;
			}));

		$this->service->updateFileStatusIfUpgrade($file, FileStatus::ABLE_TO_SIGN->value);
	}

	public function testLaterTransitionsKeepTheMomentThePolicySnapshotFroze(): void {
		$file = new FileEntity();
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']);

		$this->service->updateFileStatusIfUpgrade($file, FileStatus::PARTIAL_SIGNED->value);

		$this->assertSame('2026-01-01T00:00:00+00:00', $file->getMetadata()['policy_snapshot_frozen_at']);
	}

	#[DataProvider('dataMarkPolicySnapshotFrozen')]
	public function testMarkPolicySnapshotFrozen(int $currentStatus, int $newStatus, bool $expectedFrozen): void {
		$file = new FileEntity();
		$file->setStatus($currentStatus);

		$this->service->markPolicySnapshotFrozen($file, $newStatus);

		$this->assertSame($expectedFrozen, isset(($file->getMetadata() ?? [])['policy_snapshot_frozen_at']));
	}

	public static function dataMarkPolicySnapshotFrozen(): array {
		return [
			'draft that stays a draft' => [FileStatus::DRAFT->value, FileStatus::DRAFT->value, false],
			'draft sent for signing' => [FileStatus::DRAFT->value, FileStatus::ABLE_TO_SIGN->value, true],
			'sent request returning to draft' => [FileStatus::ABLE_TO_SIGN->value, FileStatus::DRAFT->value, true],
		];
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array{0: int, 1: array<string, mixed>}|null $envelopeState
	 */
	#[DataProvider('dataIsPolicySnapshotFrozen')]
	public function testIsPolicySnapshotFrozen(int $status, array $metadata, ?array $envelopeState, bool $expected): void {
		$file = new FileEntity();
		$file->setStatus($status);
		$file->setMetadata($metadata);
		$envelope = null;
		if ($envelopeState !== null) {
			$envelope = new FileEntity();
			$envelope->setStatus($envelopeState[0]);
			$envelope->setMetadata($envelopeState[1]);
		}

		$this->assertSame($expected, FileStatusService::isPolicySnapshotFrozen($file, $envelope));
	}

	public static function dataIsPolicySnapshotFrozen(): array {
		$frozen = ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'];
		return [
			'draft never sent' => [FileStatus::DRAFT->value, [], null, false],
			'sent request' => [FileStatus::ABLE_TO_SIGN->value, $frozen, null, true],
			'sent request that returned to draft' => [FileStatus::DRAFT->value, $frozen, null, true],
			'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], null, true],
			'document of a draft envelope' => [FileStatus::DRAFT->value, [], [FileStatus::DRAFT->value, []], false],
			'document of a sent envelope' => [FileStatus::DRAFT->value, [], [FileStatus::DRAFT->value, $frozen], true],
			'document of an envelope sent before the freeze was recorded' => [FileStatus::DRAFT->value, [], [FileStatus::ABLE_TO_SIGN->value, []], true],
		];
	}

	public function testEveryDocumentFreezesWhenItsEnvelopeEntersTheSigningFlow(): void {
		$envelope = new FileEntity();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$child = new FileEntity();
		$child->setId(10);
		$child->setStatus(FileStatus::DRAFT->value);

		$this->fileMapper->method('getById')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$child]);

		$this->service->propagateStatusToChildren(1, FileStatus::ABLE_TO_SIGN->value);

		$this->assertPolicySnapshotFrozenAtSet($child);
	}

	public function testAnEnvelopeFreezesWhenItsDocumentsEnterTheSigningFlow(): void {
		$envelope = new FileEntity();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::DRAFT->value);

		$child = new FileEntity();
		$child->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$this->fileMapper->method('getByIdForUpdate')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$child]);

		$this->service->propagateStatusToParent(1);

		$this->assertPolicySnapshotFrozenAtSet($envelope);
	}

	public function testASentEnvelopeReturningToDraftStaysFrozen(): void {
		$envelope = new FileEntity();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$child = new FileEntity();
		$child->setStatus(FileStatus::DRAFT->value);

		$this->fileMapper->method('getByIdForUpdate')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$child]);

		$this->service->propagateStatusToParent(1);

		$this->assertSame(FileStatus::DRAFT->value, $envelope->getStatus());
		$this->assertPolicySnapshotFrozenAtSet($envelope);
	}

	private function assertPolicySnapshotFrozenAtSet(FileEntity $file): void {
		$timestamp = ($file->getMetadata() ?? [])['policy_snapshot_frozen_at'] ?? null;
		$this->assertIsString($timestamp);
		$this->assertNotFalse(\DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $timestamp));
	}

	private function assertStatusChangedAtSet(FileEntity $file): void {
		$metadata = $file->getMetadata();
		$this->assertIsArray($metadata);
		$this->assertArrayHasKey('status_changed_at', $metadata);
		$timestamp = $metadata['status_changed_at'];
		$this->assertNotEmpty($timestamp);
		$this->assertNotFalse(
			\DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $timestamp)
		);
	}
	#[DataProvider('provideEnvelopeCompletionStates')]
	public function testParentPropagationKeepsUnfinishedPublicationEligible(string $state, FileStatus $expected): void {
		$parent = new FileEntity();
		$parent->setId(1);
		$parent->setNodeType('envelope');
		$parent->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$child = new FileEntity();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::SIGNED);
		$rootRequest = new SignRequest();
		$rootRequest->setFileId(1);
		$childRequest = new SignRequest();
		$childRequest->setFileId(2);
		$childRequest->setSigned(new \DateTime('2026-01-01T10:00:00Z'));
		$childRequest->setStatusEnum(SignRequestStatus::SIGNED);
		if ($state !== 'root-pending') {
			$rootRequest->setSigned(new \DateTime('2026-01-01T10:00:00Z'));
			$rootRequest->setStatusEnum(SignRequestStatus::SIGNED);
		}
		if ($state === 'child-pending') {
			$childRequest->setMetadata([SignRequest::PENDING_SIGNATURE_PUBLICATION => ['node_id' => 102]]);
		} elseif (in_array($state, ['child-published', 'events-pending'], true)) {
			$child->setSignedNodeId(102);
			$hash = hash('sha256', 'published');
			$child->setSignedHash($hash);
			$childRequest->setSignedHash($hash);
			$key = $state === 'child-published' ? SignRequest::PENDING_SIGNATURE_PUBLICATION : SignRequest::PENDING_SIGNATURE_EVENTS;
			$childRequest->setMetadata([$key => ['node_id' => 102, 'previous_hash' => null, 'signed_without_password' => true]]);
		}
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturn($parent);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$child]);
		$this->signRequestMapper->method('getByMultipleFileId')->with([1])->willReturn([$rootRequest, $childRequest]);

		$this->service->propagateStatusToParent(1);

		$this->assertSame($expected, $parent->getStatusEnum());
	}

	public static function provideEnvelopeCompletionStates(): array {
		return [
			'completed envelope' => ['complete', FileStatus::SIGNED],
			'child publication unfinished' => ['child-pending', FileStatus::PARTIAL_SIGNED],
			'child publication committed' => ['child-published', FileStatus::SIGNED],
			'event delivery pending' => ['events-pending', FileStatus::SIGNED],
			'root finalization unfinished' => ['root-pending', FileStatus::PARTIAL_SIGNED],
		];
	}

}
