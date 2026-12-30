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
use OCA\Libresign\Service\IdDoc\IdDocsPolicyService;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionNotifier;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionThrottle;
use OCA\Libresign\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdDocSubmissionNotifierTest extends TestCase {
	/**
	 * @return array<string, array{?string}>
	 */
	public static function signerContexts(): array {
		return [
			'account signer' => ['maria'],
			'external signer' => [null],
		];
	}

	#[DataProvider('signerContexts')]
	public function testCA01SkipsThrottleRecipientsAndDispatchWhenPolicyIsDisabled(?string $uploaderUserId): void {
		$document = new IdDocs();
		$document->setId(7);
		$file = new File();
		$request = new SignRequest();

		$policy = $this->createMock(IdDocsPolicyService::class);
		$policy->expects($this->once())
			->method('isIdentificationDocumentsEnabled')
			->with(null, $request)
			->willReturn(false);

		$throttle = $this->createMock(IdDocSubmissionThrottle::class);
		$throttle->expects($this->never())->method('shouldSuppress');

		$resolver = $this->createMock(IdDocApproverRecipientResolver::class);
		$resolver->expects($this->never())->method('resolve');

		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatch');

		(new IdDocSubmissionNotifier($resolver, $dispatcher, $policy, $throttle))
			->queue($document, $file, $request, $uploaderUserId);
	}

	#[DataProvider('signerContexts')]
	public function testCA02QueuesOneNoticePerApproverExcludingTheUploaderWhenPolicyIsEnabledAndNotThrottled(
		?string $uploaderUserId,
	): void {
		$document = new IdDocs();
		$document->setId(7);
		$file = new File();
		$request = new SignRequest();

		$policy = $this->createMock(IdDocsPolicyService::class);
		$policy->expects($this->once())
			->method('isIdentificationDocumentsEnabled')
			->with(null, $request)
			->willReturn(true);

		$throttle = $this->createMock(IdDocSubmissionThrottle::class);
		$throttle->expects($this->once())
			->method('shouldSuppress')
			->with($request, $uploaderUserId)
			->willReturn(false);

		$resolver = $this->createMock(IdDocApproverRecipientResolver::class);
		$resolver->expects($this->once())
			->method('resolve')
			->with($uploaderUserId)
			->willReturn([
				['uid' => 'aprov1', 'email' => 'aprov1@example.test'],
				['uid' => 'aprov2', 'email' => null],
			]);

		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$sent = [];
		$dispatcher->expects($this->exactly(2))
			->method('dispatch')
			->willReturnCallback(static function (...$args) use (&$sent): void {
				$sent[] = $args;
			});

		(new IdDocSubmissionNotifier($resolver, $dispatcher, $policy, $throttle))
			->queue($document, $file, $request, $uploaderUserId);

		$this->assertSame([
			[IdDocEvent::Submitted, $document, $file, $request, 'aprov1', 'aprov1@example.test'],
			[IdDocEvent::Submitted, $document, $file, $request, 'aprov2', null],
		], $sent);
	}

	#[DataProvider('signerContexts')]
	public function testCA03SkipsRecipientsAndDispatchWhenThrottleSuppressesRepeatedSubmission(?string $uploaderUserId): void {
		$document = new IdDocs();
		$document->setId(7);
		$file = new File();
		$request = new SignRequest();

		$policy = $this->createMock(IdDocsPolicyService::class);
		$policy->expects($this->once())
			->method('isIdentificationDocumentsEnabled')
			->with(null, $request)
			->willReturn(true);

		$throttle = $this->createMock(IdDocSubmissionThrottle::class);
		$throttle->expects($this->once())
			->method('shouldSuppress')
			->with($request, $uploaderUserId)
			->willReturn(true);

		$resolver = $this->createMock(IdDocApproverRecipientResolver::class);
		$resolver->expects($this->never())->method('resolve');

		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatch');

		(new IdDocSubmissionNotifier($resolver, $dispatcher, $policy, $throttle))
			->queue($document, $file, $request, $uploaderUserId);
	}

	public function testFlushCommittedDelegates(): void {
		$dispatcher = $this->createMock(IdDocEventDispatcher::class);
		$dispatcher->expects($this->once())->method('flushCommitted');
		$notifier = new IdDocSubmissionNotifier(
			$this->createStub(IdDocApproverRecipientResolver::class),
			$dispatcher,
			$this->createStub(IdDocsPolicyService::class),
			$this->createStub(IdDocSubmissionThrottle::class),
		);
		$notifier->flushCommitted();
	}
}
