<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Events\SendSignNotificationEvent;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\NotificationDeliveryService;
use OCA\Libresign\Service\SequentialSigningService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class SequentialSigningServiceTest extends TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private LoggerInterface&MockObject $logger;
	private SequentialSigningService $service;
	private IDBConnection&MockObject $db;
	private IEventDispatcher&MockObject $eventDispatcher;
	private NotificationDeliveryService&MockObject $notifications;

	public function setUp(): void {
		parent::setUp();
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->notifications = $this->createMock(NotificationDeliveryService::class);

		$this->service = new SequentialSigningService(
			$this->signRequestMapper,
			$this->identifyMethodService,
			$this->logger,
			$this->db,
			$this->eventDispatcher,
			$this->notifications,
		);
	}

	public function testIsOrderedNumericFlowThrowsExceptionWhenFileNotSet(): void {
		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('File must be set before calling getSignatureFlow(). Call setFile() first.');

		$this->service->isOrderedNumericFlow();
	}

	public static function signatureFlowProvider(): array {
		return [
			'parallel flow' => [SignatureFlow::PARALLEL, false],
			'ordered numeric flow' => [SignatureFlow::ORDERED_NUMERIC, true],
		];
	}

	#[DataProvider('signatureFlowProvider')]
	public function testIsOrderedNumericFlow(SignatureFlow $flow, bool $expected): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn($flow);

		$this->service->setFile($file);

		$this->assertSame($expected, $this->service->isOrderedNumericFlow());
	}

	public static function parallelOrderProvider(): array {
		return [
			'always returns 1' => [[null, null, 5], [1, 1, 1]],
		];
	}

	public static function orderedNumericOrderProvider(): array {
		return [
			'auto-increment' => [[null, null, null], [1, 2, 3]],
			'user-provided order jumps' => [[null, 5, null], [1, 5, 6]],
		];
	}

	#[DataProvider('parallelOrderProvider')]
	public function testDetermineSigningOrderParallel(array $inputs, array $expected): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);

		$this->service->setFile($file);
		$this->service->resetOrderCounter();

		foreach ($inputs as $index => $input) {
			$this->assertEquals($expected[$index], $this->service->determineSigningOrder($input));
		}
	}

	#[DataProvider('orderedNumericOrderProvider')]
	public function testDetermineSigningOrderOrderedNumeric(array $inputs, array $expected): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);

		$this->service->setFile($file);
		$this->service->resetOrderCounter();

		foreach ($inputs as $index => $input) {
			$this->assertEquals($expected[$index], $this->service->determineSigningOrder($input));
		}
	}

	public function testResetOrderCounter(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);

		$this->service->setFile($file);

		$this->assertEquals(1, $this->service->determineSigningOrder(null));
		$this->assertEquals(2, $this->service->determineSigningOrder(null));

		$this->service->resetOrderCounter();

		$this->assertEquals(1, $this->service->determineSigningOrder(null));
	}

	public function testReleaseNextOrderSkipsWhenNotOrdered(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);

		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())
			->method('getByFileIdForUpdate');

		$this->service->releaseNextOrder(10, 1);
	}

	public static function releaseNextOrderProvider(): array {
		return [
			'order not completed' => [
				[[1, SignRequestStatus::DRAFT, 1], [2, SignRequestStatus::DRAFT, 2]],
				1,
				0,
			],
			'no next order' => [
				[[1, SignRequestStatus::SIGNED, 1]],
				1,
				0,
			],
			'next order already active' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::ABLE_TO_SIGN, 2]],
				1,
				0,
			],
			'activate next order draft signers' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 2], [3, SignRequestStatus::DRAFT, 2]],
				1,
				2,
			],
			'a rejected signer completes its order' => [
				[[1, SignRequestStatus::REJECTED, 1], [2, SignRequestStatus::DRAFT, 2]],
				1,
				1,
			],
			'an order with one signature and one rejection is completed' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::REJECTED, 1], [3, SignRequestStatus::DRAFT, 2]],
				1,
				1,
			],
			'skip gaps in order sequence' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 5]],
				1,
				1,
			],
			'activate only draft signers of next order' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 2], [3, SignRequestStatus::SIGNED, 2]],
				1,
				1,
			],
		];
	}

	#[DataProvider('releaseNextOrderProvider')]
	public function testReleaseNextOrderOrderedFlow(array $requests, int $completedOrder, int $expectedActivations): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('hasParent')->willReturn(true);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests($requests);
		$this->signRequestMapper->expects($this->once())
			->method('getByFileIdForUpdate')
			->with(99)
			->willReturn($signRequests);

		if ($expectedActivations > 0) {
			$this->signRequestMapper->expects($this->exactly($expectedActivations))
				->method('updateWithoutCache')
				->with($this->callback(fn (SignRequest $request): bool => $request->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN));

			$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
			$identifyMethod->expects($this->never())->method('notify');
			$this->eventDispatcher->expects($this->exactly($expectedActivations))
				->method('dispatchTyped')
				->with($this->callback(fn (SendSignNotificationEvent $event): bool
					=> $event->getSignRequest()->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN
					&& $event->getLibreSignFile() === $file
					&& $event->getIdentifyMethod() === $identifyMethod));

			$this->identifyMethodService->expects($this->exactly($expectedActivations))
				->method('getIdentifyMethodsFromSignRequestId')
				->willReturn([[$identifyMethod]]);
		} else {
			$this->signRequestMapper->expects($this->never())
				->method('updateWithoutCache');
			$this->identifyMethodService->expects($this->never())
				->method('getIdentifyMethodsFromSignRequestId');
		}

		$this->service->releaseNextOrder(99, $completedOrder);
	}

	public function testReleaseNextOrderRollsBackAllActivationsBeforeInvitingAnyone(): void {
		$file = new FileEntity();
		$file->setId(99);
		$file->setParentFileId(1);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);
		$persisted = $this->buildSignRequests([
			[1, SignRequestStatus::SIGNED, 1],
			[2, SignRequestStatus::DRAFT, 2],
			[3, SignRequestStatus::DRAFT, 2],
		]);
		$staged = [];
		$this->db->expects($this->exactly(2))->method('beginTransaction')
			->willReturnCallback(function () use (&$persisted, &$staged): void {
				$staged = array_map(static fn (SignRequest $request): SignRequest => clone $request, $persisted);
			});
		$this->db->expects($this->once())->method('rollBack')
			->willReturnCallback(function () use (&$staged): void {
				$staged = [];
			});
		$this->db->expects($this->once())->method('commit')
			->willReturnCallback(function () use (&$persisted, &$staged): void {
				$persisted = $staged;
				$staged = [];
			});
		$this->signRequestMapper->method('getByFileIdForUpdate')
			->with(99)
			->willReturnCallback(function () use (&$staged): array {
				return array_map(static fn (SignRequest $request): SignRequest => clone $request, $staged);
			});
		$fail = true;
		$this->signRequestMapper->expects($this->exactly(4))->method('updateWithoutCache')
			->willReturnCallback(function (SignRequest $request) use (&$staged, &$fail): SignRequest {
				if ($request->getId() === 3 && $fail) {
					throw new \RuntimeException('second activation failed');
				}
				$staged[$request->getId() - 1] = clone $request;
				return $request;
			});
		$registered = [];
		$invited = [];
		$this->identifyMethodService->expects($this->exactly(2))->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([[$this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class)]]);
		$this->eventDispatcher->expects($this->exactly(2))->method('dispatchTyped')
			->willReturnCallback(function (SendSignNotificationEvent $event) use (&$persisted, &$registered, &$staged): void {
				$id = $event->getSignRequest()->getId();
				$this->assertNotEmpty($staged);
				$this->assertSame(SignRequestStatus::DRAFT, $persisted[$id - 1]->getStatusEnum());
				$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $staged[$id - 1]->getStatusEnum());
				$registered[] = $id;
			});
		$this->notifications->expects($this->once())->method('flushCommitted')
			->willReturnCallback(function () use (&$staged, &$registered, &$invited, &$persisted): void {
				$this->assertSame([], $staged);
				foreach ($registered as $id) {
					$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $persisted[$id - 1]->getStatusEnum());
				}
				$invited = $registered;
			});

		try {
			$this->service->releaseNextOrder(99, 1);
			$this->fail('Expected the second activation to fail');
		} catch (\RuntimeException $e) {
			$this->assertSame('second activation failed', $e->getMessage());
		}
		$this->assertSame(SignRequestStatus::DRAFT, $persisted[1]->getStatusEnum());
		$this->assertSame(SignRequestStatus::DRAFT, $persisted[2]->getStatusEnum());
		$this->assertSame([], $invited);

		$fail = false;
		$this->service->releaseNextOrder(99, 1);
		$this->assertSame([2, 3], $invited);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $persisted[1]->getStatusEnum());
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $persisted[2]->getStatusEnum());
	}

	public function testStandaloneHandoffSurvivesIdentificationLookupFailure(): void {
		$file = new FileEntity();
		$file->setId(99);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);
		$requests = $this->buildSignRequests([
			[1, SignRequestStatus::SIGNED, 1],
			[2, SignRequestStatus::DRAFT, 2],
			[3, SignRequestStatus::DRAFT, 2],
		]);
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(99)->willReturn($requests);
		$this->signRequestMapper->expects($this->exactly(2))->method('updateWithoutCache')->willReturnArgument(0);
		$committed = false;
		$this->db->expects($this->once())->method('commit')->willReturnCallback(function () use (&$committed): void {
			$committed = true;
		});
		$this->db->expects($this->never())->method('rollBack');
		$method = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$method->expects($this->once())->method('notify');
		$this->identifyMethodService->expects($this->exactly(2))->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(function (int $id) use (&$committed, $method): array {
				$this->assertTrue($committed);
				if ($id === 2) {
					throw new \RuntimeException('identification unavailable');
				}
				$this->assertSame(3, $id);
				return [[$method]];
			});
		$this->service->releaseNextOrder(99, 1);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $requests[1]->getStatusEnum());
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $requests[2]->getStatusEnum());
	}

	public function testActivateNextOrderReturnsTheActivatedSignersWithoutNotifyingThem(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests([
			[1, SignRequestStatus::SIGNED, 1],
			[2, SignRequestStatus::DRAFT, 2],
			[3, SignRequestStatus::DRAFT, 2],
		]);
		$this->signRequestMapper->expects($this->once())
			->method('getByFileIdForUpdate')
			->with(99)
			->willReturn($signRequests);

		$this->signRequestMapper->expects($this->exactly(2))
			->method('updateWithoutCache')
			->with($this->callback(fn (SignRequest $request): bool => $request->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN));

		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$activated = $this->service->activateNextOrder(99, 1);

		$this->assertCount(2, $activated);
		$this->assertSame([2, 3], array_map(fn (SignRequest $request): int => $request->getId(), $activated));
	}

	public function testActivateNextOrderReturnsNobodyWhenNotOrdered(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);
		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())->method('getByFileIdForUpdate');
		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->assertSame([], $this->service->activateNextOrder(99, 1));
	}

	public function testNotifyActivatedSignersNotifiesEverySignerItReceives(): void {
		$this->service->setFile($this->createMock(FileEntity::class));

		$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$identifyMethod->expects($this->exactly(2))
			->method('willNotifyUser')
			->with(true);
		$identifyMethod->expects($this->exactly(2))
			->method('notify');

		$this->identifyMethodService->expects($this->exactly(2))
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([[$identifyMethod]]);

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 2],
		]));
	}

	public function testNotifyActivatedSignersNotifiesEveryIdentifyMethodOfEverySigner(): void {
		$signers = $this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 2],
		]);

		$email = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$email->expects($this->exactly(2))->method('willNotifyUser')->with(true);
		$email->expects($this->exactly(2))->method('notify');

		$account = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$account->expects($this->exactly(2))->method('willNotifyUser')->with(true);
		$account->expects($this->exactly(2))->method('notify');

		$requestedIds = [];
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(function (int $signRequestId) use (&$requestedIds, $email, $account): array {
				$requestedIds[] = $signRequestId;
				return ['email' => [$email], 'account' => [$account]];
			});

		$this->service->notifyActivatedSigners($signers);

		$this->assertSame([2, 3], $requestedIds);
	}

	public function testNotifyActivatedSignersIsANoOpWithoutActivatedSigners(): void {
		$this->service->setFile($this->createMock(FileEntity::class));

		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->service->notifyActivatedSigners([]);
	}

	public function testNotifyActivatedSignersKeepsNotifyingTheRemainingSignersWhenADeliveryFails(): void {
		$this->service->setFile($this->createMock(FileEntity::class));

		$failing = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$failing->method('getName')->willReturn('email');
		$failing->expects($this->once())->method('willNotifyUser')->with(true);
		$failing->expects($this->once())->method('notify')
			->willThrowException(new \RuntimeException('the mail server is unreachable'));

		$delivered = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$delivered->expects($this->exactly(2))->method('willNotifyUser')->with(true);
		$delivered->expects($this->exactly(2))->method('notify');

		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(fn (int $signRequestId): array => $signRequestId === 2
				? ['email' => [$failing, $delivered]]
				: ['email' => [$delivered]]);

		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('the mail server is unreachable'),
			$this->callback(fn (array $context): bool => $context['signRequestId'] === 2
				&& $context['identifyMethod'] === 'email'),
		);

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 2],
		]));
	}

	public function testNotifyActivatedSignersContinuesAfterAnIdentificationLookupFails(): void {
		$delivered = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$delivered->expects($this->once())->method('willNotifyUser')->with(true);
		$delivered->expects($this->once())->method('notify');

		$this->identifyMethodService->expects($this->exactly(2))
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(function (int $signRequestId) use ($delivered): array {
				if ($signRequestId === 2) {
					throw new \RuntimeException('identification lookup failed');
				}
				$this->assertSame(3, $signRequestId);
				return [[$delivered]];
			});
		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('identification lookup failed'),
			$this->callback(fn (array $context): bool => $context['signRequestId'] === 2
				&& $context['exception'] instanceof \RuntimeException),
		);

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 2],
		]));
	}

	public function testNotifyActivatedSignersDoesNotSwallowIdentificationLookupProgrammingErrors(): void {
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willThrowException(new \TypeError('invalid identification lookup'));
		$this->logger->expects($this->never())->method('error');
		$this->expectException(\TypeError::class);
		$this->expectExceptionMessage('invalid identification lookup');

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
		]));
	}

	public function testNotifyActivatedSignersDoesNotSwallowProgrammingErrors(): void {
		$this->service->setFile($this->createMock(FileEntity::class));

		$broken = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$broken->expects($this->once())->method('notify')
			->willThrowException(new \TypeError('a listener is calling the wrong method'));

		$invalidated = [];
		$this->signRequestMapper->method('invalidateCachedEntity')->willReturnCallback(function (SignRequest $request) use (&$invalidated): void {
			$invalidated[] = $request->getId();
		});
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(function () use (&$invalidated, $broken): array {
				$this->assertSame([2, 3], $invalidated);
				return [[$broken]];
			});

		$this->logger->expects($this->never())->method('error');

		$this->expectException(\TypeError::class);
		$this->expectExceptionMessage('a listener is calling the wrong method');

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 2],
		]));
	}

	public function testReorderAfterDeletionSkipsWhenNotOrdered(): void {
		$file = new FileEntity();
		$file->setId(10);
		$file->setSignatureFlowEnum(SignatureFlow::PARALLEL);

		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())
			->method('getByFileId');

		$this->service->reorderAfterDeletion(10, 1);
	}

	public function testActivateAfterDeletionDoesNotDependOnPreviouslySelectedFile(): void {
		$file = new FileEntity();
		$file->setId(55);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);

		$requests = $this->buildSignRequests([
			[1, SignRequestStatus::SIGNED, 1],
			[2, SignRequestStatus::DRAFT, 3],
		]);
		$this->signRequestMapper->method('getByFileId')->with(55)->willReturn($requests);
		$this->signRequestMapper->expects($this->once())->method('update');
		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$activated = $this->service->activateAfterDeletion($file, 2);

		$this->assertCount(1, $activated);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $activated[0]->getStatusEnum());
	}

	public static function reorderAfterDeletionProvider(): array {
		return [
			'removing order-zero participant does not activate signers' => [
				[[1, SignRequestStatus::DRAFT, 1]],
				0,
				0,
			],
			'first signer deleted activates next order' => [
				[[2, SignRequestStatus::DRAFT, 2]],
				1,
				1,
			],
			'first signer deleted with others remaining at same order' => [
				[[2, SignRequestStatus::DRAFT, 1], [3, SignRequestStatus::DRAFT, 2]],
				1,
				0,
			],
			'deleted order still exists' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 2]],
				2,
				0,
			],
			'previous order not completed' => [
				[[1, SignRequestStatus::DRAFT, 1], [2, SignRequestStatus::DRAFT, 3]],
				2,
				0,
			],
			'no next order' => [
				[[1, SignRequestStatus::SIGNED, 1]],
				2,
				0,
			],
			'activate next order after deletion' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 3]],
				2,
				1,
			],
		];
	}

	#[DataProvider('reorderAfterDeletionProvider')]
	public function testReorderAfterDeletionOrderedFlow(array $requests, int $deletedOrder, int $expectedActivations): void {
		$file = new FileEntity();
		$file->setId(55);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests($requests);
		$this->signRequestMapper->method('getByFileId')->with(55)->willReturn($signRequests);

		if ($expectedActivations > 0) {
			$this->signRequestMapper->expects($this->exactly($expectedActivations))
				->method('update')
				->with($this->callback(fn (SignRequest $request): bool => $request->getStatusEnum() === SignRequestStatus::ABLE_TO_SIGN));

			$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
			$identifyMethod->expects($this->exactly($expectedActivations))
				->method('willNotifyUser')
				->with(true);
			$identifyMethod->expects($this->exactly($expectedActivations))
				->method('notify');

			$this->identifyMethodService->expects($this->exactly($expectedActivations))
				->method('getIdentifyMethodsFromSignRequestId')
				->willReturn([[$identifyMethod]]);
		} else {
			$this->signRequestMapper->expects($this->never())
				->method('update');
			$this->identifyMethodService->expects($this->never())
				->method('getIdentifyMethodsFromSignRequestId');
		}

		$this->service->reorderAfterDeletion(55, $deletedOrder);
	}

	public static function validateStatusByOrderProvider(): array {
		return [
			'parallel flow does not validate order' => [
				SignatureFlow::PARALLEL,
				SignRequestStatus::ABLE_TO_SIGN,
				2,
				[[1, SignRequestStatus::DRAFT, 1]],
				SignRequestStatus::ABLE_TO_SIGN,
			],
			'ordered flow keeps non-able status' => [
				SignatureFlow::ORDERED_NUMERIC,
				SignRequestStatus::DRAFT,
				2,
				[],
				SignRequestStatus::DRAFT,
			],
			'ordered flow allows first signer' => [
				SignatureFlow::ORDERED_NUMERIC,
				SignRequestStatus::ABLE_TO_SIGN,
				1,
				[],
				SignRequestStatus::ABLE_TO_SIGN,
			],
			'ordered flow blocks when lower pending' => [
				SignatureFlow::ORDERED_NUMERIC,
				SignRequestStatus::ABLE_TO_SIGN,
				2,
				[[1, SignRequestStatus::DRAFT, 1], [2, SignRequestStatus::DRAFT, 2]],
				SignRequestStatus::DRAFT,
			],
			'ordered flow allows when lower signed' => [
				SignatureFlow::ORDERED_NUMERIC,
				SignRequestStatus::ABLE_TO_SIGN,
				2,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 2]],
				SignRequestStatus::ABLE_TO_SIGN,
			],
		];
	}

	#[DataProvider('validateStatusByOrderProvider')]
	public function testValidateStatusByOrder(
		SignatureFlow $flow,
		SignRequestStatus $desiredStatus,
		int $signingOrder,
		array $requests,
		SignRequestStatus $expected,
	): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn($flow);
		$this->service->setFile($file);

		$shouldCheckLower = $flow === SignatureFlow::ORDERED_NUMERIC
			&& $desiredStatus === SignRequestStatus::ABLE_TO_SIGN
			&& $signingOrder > 1;

		if ($shouldCheckLower) {
			$this->signRequestMapper->expects($this->once())
				->method('getByFileId')
				->with(200)
				->willReturn($this->buildSignRequests($requests));
		} else {
			$this->signRequestMapper->expects($this->never())
				->method('getByFileId');
		}

		$result = $this->service->validateStatusByOrder(
			$desiredStatus,
			$signingOrder,
			200
		);

		$this->assertSame($expected, $result);
	}

	public static function hasPendingLowerOrderSignersProvider(): array {
		return [
			'no lower orders' => [
				1,
				[],
				false,
			],
			'no pending lower orders' => [
				3,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::SIGNED, 2]],
				false,
			],
			'has pending lower order draft' => [
				3,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 2]],
				true,
			],
			'has pending lower order able to sign' => [
				3,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::ABLE_TO_SIGN, 2]],
				true,
			],
			'ignores higher orders' => [
				2,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::DRAFT, 3]],
				false,
			],
			'ignores observers with lower pending order' => [
				3,
				[[1, SignRequestStatus::DRAFT, 1, ParticipantRole::OBSERVER], [2, SignRequestStatus::SIGNED, 2]],
				false,
			],
			'a rejected lower order signer does not block the remaining signers' => [
				3,
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::REJECTED, 2]],
				false,
			],
		];
	}

	#[DataProvider('hasPendingLowerOrderSignersProvider')]
	public function testHasPendingLowerOrderSigners(int $currentOrder, array $requests, bool $expected): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);

		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests($requests);
		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with(100)
			->willReturn($signRequests);

		$result = $this->service->hasPendingLowerOrderSigners(100, $currentOrder);

		$this->assertSame($expected, $result);
	}

	public static function isStatusUpgradeProvider(): array {
		return [
			'draft to draft is same level' => [SignRequestStatus::DRAFT, SignRequestStatus::DRAFT, true],
			'draft to able to sign is upgrade' => [SignRequestStatus::DRAFT, SignRequestStatus::ABLE_TO_SIGN, true],
			'draft to signed is upgrade' => [SignRequestStatus::DRAFT, SignRequestStatus::SIGNED, true],
			'able to sign to draft is downgrade' => [SignRequestStatus::ABLE_TO_SIGN, SignRequestStatus::DRAFT, false],
			'able to sign to able to sign is same level' => [SignRequestStatus::ABLE_TO_SIGN, SignRequestStatus::ABLE_TO_SIGN, true],
			'able to sign to signed is upgrade' => [SignRequestStatus::ABLE_TO_SIGN, SignRequestStatus::SIGNED, true],
			'signed to draft is downgrade' => [SignRequestStatus::SIGNED, SignRequestStatus::DRAFT, false],
			'signed to able to sign is downgrade' => [SignRequestStatus::SIGNED, SignRequestStatus::ABLE_TO_SIGN, false],
			'signed to signed is same level' => [SignRequestStatus::SIGNED, SignRequestStatus::SIGNED, true],
		];
	}

	#[DataProvider('isStatusUpgradeProvider')]
	public function testIsStatusUpgrade(SignRequestStatus $current, SignRequestStatus $desired, bool $expected): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);

		$this->service->setFile($file);

		$result = $this->service->isStatusUpgrade($current, $desired);

		$this->assertSame($expected, $result);
	}

	private function buildSignRequests(array $definitions): array {
		return array_map(
			fn (array $definition): SignRequest => $this->makeSignRequest(
				$definition[0],
				$definition[1],
				$definition[2],
				$definition[3] ?? ParticipantRole::SIGNER,
			),
			$definitions,
		);
	}

	private function makeSignRequest(
		int $id,
		SignRequestStatus $status,
		int $order,
		ParticipantRole $participantRole = ParticipantRole::SIGNER,
	): SignRequest {
		$request = new SignRequest();
		$request->setId($id);
		$request->setStatusEnum($status);
		$request->setSigningOrder($order);
		$request->setParticipantRole($participantRole->value);
		return $request;
	}
}
