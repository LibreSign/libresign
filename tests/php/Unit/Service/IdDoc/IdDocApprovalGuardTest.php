<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class IdDocApprovalGuardTest extends TestCase {
	private function guard(IdDocsMapper $docs, FileMapper $files, FileStatusService $statuses, IDBConnection $db, ?SignRequestMapper $requests = null): IdDocApprovalGuard {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new IdDocApprovalGuard($docs, $files, $statuses, $db, $l10n, $this->createStub(LoggerInterface::class), $requests ?? $this->createStub(SignRequestMapper::class));
	}

	private function file(int $status): File {
		$file = new File();
		$file->setId(12);
		$file->setStatus($status);
		return $file;
	}

	#[DataProvider('blockedApprovalStates')]
	public function testApprovalRechecksPersistedStateBeforeReserving(int $status, bool $rejected, bool $queued, string $message): void {
		$doc = new IdDocs();
		if ($rejected) {
			$doc->setRejectedAt(new \DateTime('2026-11-30T12:00:00Z'));
		}
		$docs = $this->createMock(IdDocsMapper::class);
		$docs->expects($this->atLeastOnce())->method('getByFileId')->with(12)->willReturnOnConsecutiveCalls(new IdDocs(), $doc);
		$files = $this->createMock(FileMapper::class);
		$files->expects($this->atLeastOnce())->method('lockForIdDocDecision')->with(12)->willReturn($this->file($status));
		$statuses = $this->createMock(FileStatusService::class);
		$statuses->expects($this->never())->method('updateForQueuedJob');
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('rollBack');
		$db->expects($this->never())->method('commit');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage($message);
		$this->guard($docs, $files, $statuses, $db)->beginSigning($this->file(FileStatus::ABLE_TO_SIGN->value), $queued);
	}

	public static function blockedApprovalStates(): array {
		return [
			'rejected after synchronous lookup' => [1, true, false, 'Rejected identification documents cannot be signed.'],
			'rejected before queued execution' => [5, true, true, 'Rejected identification documents cannot be signed.'],
			'another approval already reserved' => [5, false, false, 'This document is no longer awaiting approval.'],
			'already fully approved' => [3, false, true, 'This document is no longer awaiting approval.'],
		];
	}

	public function testOrdinarySigningDoesNotAcquireIdentificationDocumentLock(): void {
		$docs = $this->createMock(IdDocsMapper::class);
		$docs->method('getByFileId')->willThrowException(new DoesNotExistException('Ordinary file'));
		$files = $this->createMock(FileMapper::class);
		$files->expects($this->never())->method('lockForIdDocDecision');
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('beginTransaction');
		$this->assertNull($this->guard($docs, $files, $this->createStub(FileStatusService::class), $db)->beginSigning($this->file(1), false));
	}

	public function testPendingApprovalReservationAndReleaseUsePersistedStatus(): void {
		$docs = $this->createMock(IdDocsMapper::class);
		$docs->method('getByFileId')->willReturn(new IdDocs());
		$stored = $this->file(FileStatus::PARTIAL_SIGNED->value);
		$files = $this->createMock(FileMapper::class);
		$files->expects($this->atLeastOnce())->method('lockForIdDocDecision')->with(12)->willReturn($stored);
		$statuses = $this->createMock(FileStatusService::class);
		$observed = [];
		$statuses->expects($this->exactly(2))->method('updateForQueuedJob')->willReturnCallback(static function (File $file) use (&$observed): File {
			$observed[] = $file->getStatus();
			return $file;
		});
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(2))->method('commit');
		$guard = $this->guard($docs, $files, $statuses, $db);
		$stale = $this->file(FileStatus::ABLE_TO_SIGN->value);
		$previous = $guard->beginSigning($stale, false);
		$this->assertSame(FileStatus::PARTIAL_SIGNED->value, $previous);
		$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $stale->getStatus());
		$guard->releaseFailedSigning($stale, $previous);
		$this->assertSame([FileStatus::SIGNING_IN_PROGRESS->value, FileStatus::PARTIAL_SIGNED->value], $observed);
		$this->assertSame(FileStatus::PARTIAL_SIGNED->value, $stale->getStatus());
	}

	#[DataProvider('queuedFailureCases')]
	public function testQueuedFailureRestoresOnlyItsOwnReservation(bool $beforeSigning, bool $ownsAttempt): void {
		$docs = $this->createMock(IdDocsMapper::class);
		$docs->method('getByFileId')->willReturn(new IdDocs());
		$stored = $this->file(FileStatus::PARTIAL_SIGNED->value);
		$files = $this->createMock(FileMapper::class);
		$files->method('lockForIdDocDecision')->willReturn($stored);
		$statuses = $this->createMock(FileStatusService::class);
		$statuses->expects($ownsAttempt ? $this->once() : $this->never())->method('updateForQueuedJob');
		$requests = $this->createMock(SignRequestMapper::class);
		$receipt = new SignRequest();
		$receipt->setId(20);
		$receipt->setFileId(12);
		$receipt->setMetadata(['async_signing_attempt' => ['jobId' => 'job-1', 'phase' => 'running']]);
		$current = clone $receipt;
		if (!$ownsAttempt) {
			$current->setMetadata(['async_signing_attempt' => ['jobId' => 'job-2', 'phase' => 'running']]);
		}
		$requests->expects($this->atLeastOnce())->method('getByIdUncached')->with(20)->willReturn($current);
		$requests->expects($ownsAttempt ? $this->once() : $this->never())->method('updateWithoutCache');
		$guard = $this->guard($docs, $files, $statuses, $this->createStub(IDBConnection::class), $requests);
		$stale = $this->file(FileStatus::ABLE_TO_SIGN->value);
		$guard->assertCanQueue($stale);
		$stored->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
		$stored->setMetadata($stale->getMetadata());
		if ($beforeSigning) {
			$guard->releaseQueuedBeforeSigning($stale, $receipt);
		} else {
			$previous = $guard->beginSigning($stale, true);
			$this->assertSame(FileStatus::PARTIAL_SIGNED->value, $previous);
			$guard->releaseFailedSigning($stale, $previous, $receipt);
		}
		$this->assertSame($ownsAttempt ? FileStatus::PARTIAL_SIGNED->value : FileStatus::SIGNING_IN_PROGRESS->value, $stored->getStatus());
		$this->assertSame($ownsAttempt ? 'failed' : 'running', $current->getMetadata()['async_signing_attempt']['phase']);
		$this->assertSame(!$ownsAttempt, isset($stored->getMetadata()['id_doc_approval_previous_status']));
	}

	public static function queuedFailureCases(): array {
		return [
			'pre-engine failure' => [true, true],
			'engine failure' => [false, true],
			'stale worker before engine' => [true, false],
			'stale worker after engine failure' => [false, false],
		];
	}

}
