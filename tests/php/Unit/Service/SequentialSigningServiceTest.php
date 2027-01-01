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
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SequentialSigningService;
use OCA\Libresign\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class SequentialSigningServiceTest extends TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private LoggerInterface&MockObject $logger;
	private SequentialSigningService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->service = new SequentialSigningService(
			$this->signRequestMapper,
			$this->identifyMethodService,
			$this->logger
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

		$this->assertSame(1, $this->service->determineSigningOrder(null));
		$this->assertSame(2, $this->service->determineSigningOrder(null));

		$this->service->resetOrderCounter();

		$this->assertSame(1, $this->service->determineSigningOrder(null));
	}

	public function testReleaseNextOrderSkipsWhenNotOrdered(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);

		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())
			->method('getByFileId');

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
			'an earlier order that can already sign holds the next one back' => [
				[[1, SignRequestStatus::ABLE_TO_SIGN, 0], [2, SignRequestStatus::SIGNED, 2], [3, SignRequestStatus::DRAFT, 4]],
				2,
				0,
			],
			'an earlier order still waiting is released before the next one' => [
				[[1, SignRequestStatus::DRAFT, 0], [2, SignRequestStatus::SIGNED, 2], [3, SignRequestStatus::DRAFT, 4], [4, SignRequestStatus::DRAFT, 4]],
				2,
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
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests($requests);
		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with(99)
			->willReturn($signRequests);

		if ($expectedActivations > 0) {
			$this->signRequestMapper->expects($this->exactly($expectedActivations))
				->method('update')
				->with($this->callback(function (SignRequest $request): bool {
					$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $request->getStatusEnum());
					return true;
				}));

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

		$this->service->releaseNextOrder(99, $completedOrder);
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
			->method('getByFileId')
			->with(99)
			->willReturn($signRequests);

		$this->signRequestMapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(function (SignRequest $request): bool {
				$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $request->getStatusEnum());
				return true;
			}));

		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$activated = $this->service->activateNextOrder(99, 1);

		$this->assertCount(2, $activated);
		$this->assertSame([2, 3], array_map(fn (SignRequest $request): int => $request->getId(), $activated));
	}

	public static function earlierOrders(): array {
		return [
			'order zero' => [0, false],
			'earlier order listed first' => [1, false],
			'earlier order listed last' => [1, true],
		];
	}

	#[DataProvider('earlierOrders')]
	public function testLaterSignerWaitsAndIsNotifiedOnceAfterEarlierOrderSigns(int $order, bool $earlierLast): void {
		$file = new FileEntity();
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);
		$alex = $this->makeSignRequest(1, SignRequestStatus::DRAFT, $order);
		$riley = $this->makeSignRequest(2, SignRequestStatus::ABLE_TO_SIGN, 2);
		$cara = $this->makeSignRequest(3, SignRequestStatus::DRAFT, 3);
		$this->signRequestMapper->method('getByFileId')->willReturn(
			$earlierLast ? [$riley, $cara, $alex] : [$alex, $riley, $cara],
		);
		$this->signRequestMapper->method('update')->willReturnArgument(0);
		$method = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$method->expects($this->once())->method('notify');
		$this->identifyMethodService->expects($this->once())->method('getIdentifyMethodsFromSignRequestId')
			->with(2)->willReturn(['email' => [$method]]);

		$this->assertSame([$alex], $this->service->activateCurrentOrder(99));
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $alex->getStatusEnum());
		$this->assertSame(SignRequestStatus::DRAFT, $riley->getStatusEnum());
		$alex->setStatusEnum(SignRequestStatus::SIGNED);
		$this->service->releaseNextOrder(99, $order);
		$this->service->releaseNextOrder(99, $order);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $riley->getStatusEnum());
		$this->assertSame(SignRequestStatus::DRAFT, $cara->getStatusEnum());
	}

	public function testALaterSignerIsReleasedWhenTheOrderInBetweenAlreadySigned(): void {
		$file = new FileEntity();
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);
		[$added, $second, $third] = $requests = $this->buildSignRequests([
			[4, SignRequestStatus::DRAFT, 1],
			[2, SignRequestStatus::SIGNED, 2],
			[3, SignRequestStatus::ABLE_TO_SIGN, 3],
		]);
		$this->signRequestMapper->method('getByFileId')->willReturn($requests);

		$this->assertSame([$added], $this->service->activateCurrentOrder(99));
		$this->assertSame(SignRequestStatus::DRAFT, $third->getStatusEnum());

		$added->setStatusEnum(SignRequestStatus::SIGNED);
		$this->assertSame([$third], $this->service->activateNextOrder(99, 1));
		$this->assertSame(SignRequestStatus::SIGNED, $second->getStatusEnum());
	}

	public static function activateCurrentOrderProvider(): array {
		return [
			'orders that do not start at 1' => [
				[[1, SignRequestStatus::DRAFT, 2], [2, SignRequestStatus::DRAFT, 3]],
				[1],
			],
			'a signer added to an order already reached' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::ABLE_TO_SIGN, 2], [3, SignRequestStatus::DRAFT, 2]],
				[3],
			],
			'a signer added when the signers of its order already signed' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::SIGNED, 2], [3, SignRequestStatus::DRAFT, 2], [4, SignRequestStatus::DRAFT, 3]],
				[3],
			],
			'a rejected signer does not hold the order back' => [
				[[1, SignRequestStatus::REJECTED, 1], [2, SignRequestStatus::DRAFT, 2]],
				[2],
			],
			'a later order waits for an unsigned earlier order' => [
				[[1, SignRequestStatus::ABLE_TO_SIGN, 1], [2, SignRequestStatus::DRAFT, 2], [3, SignRequestStatus::DRAFT, 3]],
				[],
			],
			'an observer neither counts as pending nor is activated' => [
				[[1, SignRequestStatus::OBSERVING, 0, ParticipantRole::OBSERVER], [2, SignRequestStatus::DRAFT, 1, ParticipantRole::OBSERVER], [3, SignRequestStatus::DRAFT, 2]],
				[3],
			],
			'everybody signed' => [
				[[1, SignRequestStatus::SIGNED, 1], [2, SignRequestStatus::SIGNED, 2]],
				[],
			],
		];
	}

	#[DataProvider('activateCurrentOrderProvider')]
	public function testActivateCurrentOrderReleasesTheLowestOrderStillToSign(array $requests, array $expectedActivatedIds): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with(99)
			->willReturn($this->buildSignRequests($requests));
		$this->signRequestMapper->expects($this->exactly(count($expectedActivatedIds)))
			->method('update')
			->with($this->callback(function (SignRequest $request): bool {
				$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $request->getStatusEnum());
				return true;
			}));
		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$activated = $this->service->activateCurrentOrder(99);

		$this->assertSame($expectedActivatedIds, array_map(fn (SignRequest $request): int => $request->getId(), $activated));
	}

	public function testActivateCurrentOrderDoesNothingInAParallelFlow(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);
		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())->method('getByFileId');

		$this->assertSame([], $this->service->activateCurrentOrder(99));
	}

	public function testActivateNextOrderReturnsNobodyWhenNotOrdered(): void {
		$file = $this->createMock(FileEntity::class);
		$file->method('getSignatureFlowEnum')
			->willReturn(SignatureFlow::PARALLEL);
		$this->service->setFile($file);

		$this->signRequestMapper->expects($this->never())->method('getByFileId');
		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->assertSame([], $this->service->activateNextOrder(99, 1));
	}

	public function testNotifyActivatedSignersNotifiesEverySignerItReceives(): void {
		$this->service->setFile($this->createStub(FileEntity::class));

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
		$this->service->setFile($this->createStub(FileEntity::class));

		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->service->notifyActivatedSigners([]);
	}

	public function testNotifyActivatedSignersKeepsNotifyingTheRemainingSignersWhenADeliveryFails(): void {
		$this->service->setFile($this->createStub(FileEntity::class));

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
				? [[$failing, $delivered]]
				: [[$delivered]]);

		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('the mail server is unreachable'),
			$this->callback(function (array $context): bool {
				$this->assertSame(2, $context['signRequestId']);
				$this->assertSame('email', $context['identifyMethod']);
				return true;
			}),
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
			$this->callback(function (array $context): bool {
				$this->assertSame(2, $context['signRequestId']);
				$this->assertInstanceOf(\RuntimeException::class, $context['exception']);
				return true;
			}),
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
		$this->service->setFile($this->createStub(FileEntity::class));

		$broken = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$broken->expects($this->once())->method('notify')
			->willThrowException(new \TypeError('a listener is calling the wrong method'));

		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([[$broken]]);

		$this->logger->expects($this->never())->method('error');

		$this->expectException(\TypeError::class);
		$this->expectExceptionMessage('a listener is calling the wrong method');

		$this->service->notifyActivatedSigners($this->buildSignRequests([
			[2, SignRequestStatus::ABLE_TO_SIGN, 2],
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
		$file->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$file->setId(55);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);

		$requests = $this->buildSignRequests([
			[1, SignRequestStatus::SIGNED, 1],
			[2, SignRequestStatus::DRAFT, 3],
		]);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getByFileId')->with(55)->willReturn($requests);
		$this->signRequestMapper->expects($this->once())->method('update');
		$this->identifyMethodService->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$activated = $this->service->activateAfterDeletion($file, 2);

		$this->assertCount(1, $activated);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $activated[0]->getStatusEnum());
	}

	public static function reorderAfterDeletionProvider(): array {
		return [
			'removing the order-zero signer releases order 1' => [
				[[1, SignRequestStatus::DRAFT, 1], [2, SignRequestStatus::DRAFT, 2]],
				0,
				1,
			],
			'removing a later order while an order before the gap is pending' => [
				[[1, SignRequestStatus::ABLE_TO_SIGN, 2], [2, SignRequestStatus::DRAFT, 7]],
				5,
				0,
			],
			'removing a signer from a request not sent yet' => [
				[[2, SignRequestStatus::DRAFT, 2]],
				1,
				0,
				FileStatus::DRAFT,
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
	public function testReorderAfterDeletionOrderedFlow(array $requests, int $deletedOrder, int $expectedActivations, FileStatus $fileStatus = FileStatus::ABLE_TO_SIGN): void {
		$file = new FileEntity();
		$file->setStatusEnum($fileStatus);
		$file->setId(55);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->service->setFile($file);

		$signRequests = $this->buildSignRequests($requests);
		$this->signRequestMapper->method('getByFileId')->with(55)->willReturn($signRequests);

		if ($expectedActivations > 0) {
			$this->signRequestMapper->expects($this->exactly($expectedActivations))
				->method('update')
				->with($this->callback(function (SignRequest $request): bool {
					$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $request->getStatusEnum());
					return true;
				}));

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

	/**
	 * @param list<array{0: int, 1: SignRequestStatus, 2: int, 3?: ParticipantRole}> $definitions
	 */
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
