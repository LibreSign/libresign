<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Notification;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\Notification\IdDocStaleNoticeGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdDocStaleNoticeGuardTest extends TestCase {
	#[DataProvider('cases')]
	public function testCancelsOnlyStaleIdentificationDocumentNotices(string $eventType, string $case, bool $stale): void {
		$delivery = new NotificationDelivery();
		$delivery->setId(31);
		$delivery->setFileId(12);
		$delivery->setSignRequestId(23);
		$delivery->setEventType($eventType);

		$request = new SignRequest();
		$request->setStatusEnum($case === 'request rejected' ? SignRequestStatus::REJECTED : SignRequestStatus::SIGNED);
		$requests = $this->createMock(SignRequestMapper::class);
		$case === 'request removed'
			? $requests->method('getByIdUncached')->willThrowException(new DoesNotExistException(''))
			: $requests->method('getByIdUncached')->with(23)->willReturn($request);

		$document = new IdDocs();
		if ($case === 'document rejected') {
			$document->setRejectedAt(new \DateTime());
		}
		$documents = $this->createMock(IdDocsMapper::class);
		$case === 'document removed'
			? $documents->method('getByFileId')->willThrowException(new DoesNotExistException(''))
			: $documents->method('getByFileId')->with(12)->willReturn($document);

		$file = new File();
		$file->setStatus(($case === 'file approved' ? FileStatus::SIGNED : FileStatus::ABLE_TO_SIGN)->value);
		$files = $this->createMock(FileMapper::class);
		$files->method('getByIdForUpdate')->with(12)->willReturn($file);

		$deliveries = $this->createMock(NotificationDeliveryMapper::class);
		$deliveries->expects($this->exactly($stale ? 1 : 0))->method('cancelPending')->with(31)->willReturn(true);

		$guard = new IdDocStaleNoticeGuard($requests, $documents, $files, $deliveries);

		$this->assertSame($stale, $guard->cancelIfStale($delivery));
	}

	public static function cases(): array {
		$cases = [];
		foreach (['id_doc_submitted', 'id_doc_approved'] as $event) {
			foreach (['request removed', 'request rejected', 'document removed', 'document rejected'] as $case) {
				$cases["$event: $case"] = [$event, $case, true];
			}
			// A signature alone does not make the notice stale.
			$cases["$event: signed but live"] = [$event, 'live', false];
		}
		// Nothing is left to review, but the signer still has to hear about it.
		$cases['id_doc_submitted: file approved'] = ['id_doc_submitted', 'file approved', true];
		$cases['id_doc_approved: file approved'] = ['id_doc_approved', 'file approved', false];
		$cases['other events are left alone'] = ['id_doc_rejected', 'document rejected', false];
		return $cases;
	}

	#[DataProvider('targetWorkflowCases')]
	public function testCA08CancelsApprovedNoticeOnlyWhenTargetSigningWorkflowIsCanceled(
		?FileStatus $targetStatus,
		bool $expectedStale,
	): void {
		$delivery = new NotificationDelivery();
		$delivery->setId(31);
		$delivery->setFileId(12);
		$delivery->setSignRequestId(23);
		$delivery->setEventType(IdDocEvent::Approved->value);

		$request = new SignRequest();
		$request->setId(23);
		$request->setFileId(99);
		$request->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$requests = $this->createStub(SignRequestMapper::class);
		$requests->method('getByIdUncached')->willReturn($request);

		$documents = $this->createStub(IdDocsMapper::class);
		$documents->method('getByFileId')->willReturn(new IdDocs());

		$files = $this->createMock(FileMapper::class);
		if (!$targetStatus instanceof FileStatus) {
			$files->expects($this->once())->method('getByIdForUpdate')->with(99)
				->willThrowException(new DoesNotExistException(''));
		} else {
			$targetFile = new File();
			$targetFile->setId(99);
			$targetFile->setStatus($targetStatus->value);
			$files->expects($this->once())->method('getByIdForUpdate')->with(99)
				->willReturn($targetFile);
		}

		$deliveries = $this->createMock(NotificationDeliveryMapper::class);
		$deliveries->expects($this->exactly($expectedStale ? 1 : 0))
			->method('cancelPending')->with(31)->willReturn(true);

		$guard = new IdDocStaleNoticeGuard($requests, $documents, $files, $deliveries);

		$this->assertSame($expectedStale, $guard->cancelIfStale($delivery));
	}

	public static function targetWorkflowCases(): array {
		return [
			'CA08: target workflow canceled' => [FileStatus::CANCELED, true],
			'CA08: target workflow removed' => [null, true],
			'CA08: target workflow ready to sign' => [FileStatus::ABLE_TO_SIGN, false],
			'CA08: target workflow partially signed' => [FileStatus::PARTIAL_SIGNED, false],
		];
	}
}
