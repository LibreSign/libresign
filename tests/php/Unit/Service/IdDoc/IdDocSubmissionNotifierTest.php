<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Service\IdDoc\IdDocApproverRecipientResolver;
use OCA\Libresign\Service\IdDoc\IdDocEventDispatcher;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionNotifier;
use OCA\Libresign\Tests\Unit\TestCase;

final class IdDocSubmissionNotifierTest extends TestCase {
	public function testCA01CA03QueuesOneNoticePerApproverExcludingTheUploader(): void {
		$document = new IdDocs();
		$document->setId(7);
		$file = new File();
		$request = new SignRequest();
		$resolver = $this->createMock(IdDocApproverRecipientResolver::class);
		$resolver->expects($this->once())->method('resolve')->with('maria')->willReturn([
			['uid' => 'aprov1', 'email' => 'aprov1@example.test'],
			['uid' => 'aprov2', 'email' => null],
		]);
		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$sent = [];
		$dispatcher->method('dispatch')->willReturnCallback(function (...$args) use (&$sent): void {
			$sent[] = $args;
		});

		(new IdDocSubmissionNotifier($resolver, $dispatcher))->queue($document, $file, $request, 'maria');

		$this->assertSame([
			[IdDocEvent::Submitted, $document, $file, $request, 'aprov1', 'aprov1@example.test'],
			[IdDocEvent::Submitted, $document, $file, $request, 'aprov2', null],
		], $sent);
	}

	public function testFlushCommittedDelegates(): void {
		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$dispatcher->expects($this->once())->method('flushCommitted');
		(new IdDocSubmissionNotifier($this->createMock(IdDocApproverRecipientResolver::class), $dispatcher))->flushCommitted();
	}
}
