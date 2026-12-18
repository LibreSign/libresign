<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdDoc\IdDocApprovalNotifier;
use OCA\Libresign\Service\IdDoc\IdDocEventDispatcher;
use OCA\Libresign\Service\IdDoc\IdDocRejectionRecipientResolver;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdDocApprovalNotifierTest extends TestCase {
	private function file(FileStatus $status): File {
		$file = new File();
		$file->setId(31);
		$file->setStatus($status->value);
		return $file;
	}

	private function document(): IdDocs {
		$document = new IdDocs();
		$document->setId(7);
		$document->setSignRequestId(42);
		$document->setUserId('maria');
		return $document;
	}

	public function testCA07TellsTheSignerWhenTheDocumentIsFullyApproved(): void {
		$file = $this->file(FileStatus::SIGNED);
		$document = $this->document();
		$request = new SignRequest();
		$documents = $this->createMock(IdDocsMapper::class);
		$documents->method('getByFileId')->with(31)->willReturn($document);
		$requests = $this->createMock(SignRequestMapper::class);
		$requests->method('getById')->with(42)->willReturn($request);
		$resolver = $this->createMock(IdDocRejectionRecipientResolver::class);
		$resolver->method('resolve')->with('maria', 42)
			->willReturn([['uid' => 'maria', 'email' => 'maria@example.test']]);
		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$calls = [];
		$db = $this->createMock(IDBConnection::class);
		foreach (['beginTransaction', 'commit'] as $method) {
			$db->method($method)->willReturnCallback(static function () use (&$calls, $method): void {
				$calls[] = $method;
			});
		}
		$dispatcher->expects($this->once())->method('dispatch')
			->with(IdDocEvent::Approved, $document, $file, $request, 'maria', 'maria@example.test')
			->willReturnCallback(static function () use (&$calls): void {
				$calls[] = 'dispatch';
			});
		$dispatcher->expects($this->once())->method('flushCommitted')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'flush';
		});

		(new IdDocApprovalNotifier($documents, $requests, $resolver, $dispatcher, $db))->notify($file);

		// A failing transport must not prevent the other channel from being registered.
		$this->assertSame(['beginTransaction', 'dispatch', 'commit', 'flush'], $calls);
	}

	#[DataProvider('silentCases')]
	public function testDoesNotNotify(FileStatus $status, string $case): void {
		$documents = $this->createMock(IdDocsMapper::class);
		if ($case === 'ordinary file') {
			$documents->method('getByFileId')->willThrowException(new DoesNotExistException(''));
		} else {
			$document = $this->document();
			if ($case === 'rejected') {
				$document->setRejectedAt(new \DateTime());
			}
			$documents->method('getByFileId')->willReturn($document);
		}
		$requests = $this->createMock(SignRequestMapper::class);
		if ($case === 'approver rejected') {
			$rejecting = new SignRequest();
			$rejecting->setStatusEnum(SignRequestStatus::REJECTED);
			$requests->method('getByFileId')->with(31)->willReturn([new SignRequest(), $rejecting]);
		}
		$resolver = $this->createMock(IdDocRejectionRecipientResolver::class);
		$resolver->method('resolve')->willReturn([['uid' => 'maria', 'email' => 'maria@example.test']]);
		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatch');

		(new IdDocApprovalNotifier(
			$documents, $requests,
			$resolver, $dispatcher,
			$this->createMock(IDBConnection::class),
		))->notify($this->file($status));
	}

	public static function silentCases(): array {
		return [
			'CA08: partial approval' => [FileStatus::PARTIAL_SIGNED, 'partial'],
			'CA10: rejected document' => [FileStatus::SIGNED, 'rejected'],
			'approver rejected while the workflow continued' => [FileStatus::SIGNED, 'approver rejected'],
			'ordinary file' => [FileStatus::SIGNED, 'ordinary file'],
		];
	}
}
