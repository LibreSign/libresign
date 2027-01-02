<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\ObserverProfile\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\FilePolicy\ObserverProfileFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class ObserverProfileFilePolicyApplierTest extends TestCase {
	use FrozenEnvelopeFixture;

	private const string MESSAGE = 'The observer profile cannot be changed after the signing flow has started.';

	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private IL10N&Stub $l10n;
	private FileMapper&MockObject $fileMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('getRequestLifecycle')->willReturn(PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT);
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createStub(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->fileMapper = $this->createMock(FileMapper::class);
	}

	public function testApplyStoresEffectivePolicySnapshot(): void {
		$file = new File();
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(ObserverProfilePolicy::KEY, null, [])
			->willReturn(
				(new ResolvedPolicy())
					->setPolicyKey(ObserverProfilePolicy::KEY)
					->setEffectiveValue(true)
					->setSourceScope('system'),
			);

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => true,
					'sourceScope' => 'system',
				],
			],
		], $file->getMetadata());
	}

	public function testSyncPreservesStoredSnapshotWhenAlreadyEnabled(): void {
		$file = new File();
		$file->setUserId('target-owner');
		$metadata = [
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => true,
					'sourceScope' => 'system',
				],
			],
		];
		$file->setMetadata($metadata);
		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, [
			'signers' => [
				['participantRole' => 'observer'],
			],
		]);

		$this->assertSame($metadata, $file->getMetadata());
	}

	public function testSyncDoesNotChangeSnapshotWhenNoObserverIsPresent(): void {
		$file = new File();
		$file->setUserId('target-owner');
		$metadata = [
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => false,
					'sourceScope' => 'system',
				],
			],
		];
		$file->setMetadata($metadata);
		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, [
			'signers' => [
				['participantRole' => 'signer'],
			],
		]);

		$this->assertSame($metadata, $file->getMetadata());
	}

	public function testSyncUpgradesDisabledSnapshotUsingFileOwnerNotActingManager(): void {
		$file = new File();
		$file->setUserId('target-owner');
		$file->setMetadata([
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => false,
					'sourceScope' => 'system',
				],
			],
		]);
		$actingManager = $this->createMock(IUser::class);
		$actingManager->method('getUID')->willReturn('acting-manager');

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(ObserverProfilePolicy::KEY, 'target-owner', [])
			->willReturn(
				(new ResolvedPolicy())
					->setPolicyKey(ObserverProfilePolicy::KEY)
					->setEffectiveValue(true)
					->setSourceScope('group'),
			);
		$this->fileService->expects($this->once())->method('update')->with($file);

		$this->getApplier()->sync($file, [
			'userManager' => $actingManager,
			'signers' => [
				['participantRole' => 'signer'],
				['participantRole' => 'observer'],
			],
		]);

		$this->assertSame([
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => true,
					'sourceScope' => 'group',
				],
			],
		], $file->getMetadata());
	}

	public function testSyncDoesNotUpgradeWhenFileOwnerLivePolicyIsDisabledEvenIfManagerWouldAllow(): void {
		$file = new File();
		$file->setUserId('target-owner');
		$metadata = [
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => [
					'effectiveValue' => false,
					'sourceScope' => 'system',
				],
			],
		];
		$file->setMetadata($metadata);
		$actingManager = $this->createMock(IUser::class);
		$actingManager->method('getUID')->willReturn('acting-manager');

		$this->policyService
			->method('resolveForUser')
			->willReturn(
				(new ResolvedPolicy())
					->setPolicyKey(ObserverProfilePolicy::KEY)
					->setEffectiveValue(true)
					->setSourceScope('system'),
			);
		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(ObserverProfilePolicy::KEY, 'target-owner', [])
			->willReturn(
				(new ResolvedPolicy())
					->setPolicyKey(ObserverProfilePolicy::KEY)
					->setEffectiveValue(false)
					->setSourceScope('system'),
			);
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, [
			'userManager' => $actingManager,
			'signers' => [
				['participantRole' => 'observer'],
			],
		]);

		$this->assertSame($metadata, $file->getMetadata());
	}

	/**
	 * @param array<string, mixed> $data
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredObserverProfile(bool $stored, array $data): void {
		$file = $this->createStoredRequest(FileStatus::ABLE_TO_SIGN->value, $stored);
		$storedMetadata = $file->getMetadata();

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, $data);

		$this->assertSame($storedMetadata, $file->getMetadata());
	}

	/** @return iterable<string, array{0: bool, 1: array<string, mixed>}> */
	public static function provideFrozenUpdates(): iterable {
		$observer = ['signers' => [['participantRole' => 'observer']]];
		yield 'enabled, observer added' => [true, $observer];
		yield 'enabled, enabled sent again' => [true, ['policyOverrides' => [ObserverProfilePolicy::KEY => true]]];
		yield 'enabled, enabled sent again as a string' => [true, ['policyOverrides' => [ObserverProfilePolicy::KEY => 'true']]];
		yield 'enabled, null submitted' => [true, ['policyOverrides' => [ObserverProfilePolicy::KEY => null]]];
		yield 'disabled, nothing submitted' => [false, []];
		yield 'disabled, only signers' => [false, ['signers' => [['participantRole' => 'signer']]]];
		yield 'disabled, disabled sent again' => [false, ['policyOverrides' => [ObserverProfilePolicy::KEY => false]]];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheObserverProfileOfAFrozenRequestIsRefused(int $status, bool $stored, array $data): void {
		$file = $this->createStoredRequest($status, $stored);
		$storedMetadata = $file->getMetadata();

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		try {
			$this->getApplier()->sync($file, $data);
			$this->fail('The change was not refused.');
		} catch (LibresignException $exception) {
			$this->assertSame(422, $exception->getCode());
			$this->assertSame(self::MESSAGE, $exception->getMessage());
		}

		$this->assertSame($storedMetadata, $file->getMetadata());
	}

	/** @return iterable<string, array{0: int, 1: bool, 2: array<string, mixed>}> */
	public static function provideFrozenChangeAttempts(): iterable {
		$observer = ['signers' => [['participantRole' => 'observer']]];
		yield 'observer added while disabled' => [FileStatus::ABLE_TO_SIGN->value, false, $observer];
		yield 'observer added while disabled, after returning to draft' => [FileStatus::DRAFT->value, false, $observer];
		yield 'enabled while disabled' => [FileStatus::ABLE_TO_SIGN->value, false, ['policyOverrides' => [ObserverProfilePolicy::KEY => true]]];
		yield 'disabled while enabled' => [FileStatus::ABLE_TO_SIGN->value, true, ['policyOverrides' => [ObserverProfilePolicy::KEY => false]]];
		yield 'disabled while enabled, after returning to draft' => [FileStatus::DRAFT->value, true, ['policyOverrides' => [ObserverProfilePolicy::KEY => '0']]];
	}

	public function testAFrozenRequestThatNeverStoredTheObserverProfileStillAdoptsTheLivePolicy(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::frozenMarker());

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(ObserverProfilePolicy::KEY, 'john', [])
			->willReturn((new ResolvedPolicy())->setPolicyKey(ObserverProfilePolicy::KEY)->setEffectiveValue(true)->setSourceScope('system'));
		$this->fileService->expects($this->once())->method('update')->with($file);

		$this->getApplier()->sync($file, ['signers' => [['participantRole' => 'observer']]]);

		$this->assertTrue($file->getMetadata()['policy_snapshot'][ObserverProfilePolicy::KEY]['effectiveValue']);
	}

	public function testAnObserverIsRefusedOnAFrozenEnvelopeWhoseDocumentsStoreTheObserverProfile(): void {
		$envelope = new File();
		$envelope->setId(10);
		$envelope->setUserId('john');
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$envelope->setMetadata(self::frozenMarker());
		$document = new File();
		$document->setId(11);
		$document->setMetadata([
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => ['effectiveValue' => false, 'sourceScope' => 'system'],
			],
		]);
		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		try {
			$this->getApplier()->sync($envelope, ['signers' => [['participantRole' => 'observer']]]);
			$this->fail('The observer was not refused.');
		} catch (LibresignException $exception) {
			$this->assertSame(422, $exception->getCode());
			$this->assertSame(self::MESSAGE, $exception->getMessage());
		}

		$this->assertSame(self::frozenMarker(), $envelope->getMetadata());
	}

	public function testAFrozenEnvelopeWhoseDocumentsNeverStoredTheObserverProfileStillAdoptsTheLivePolicy(): void {
		$envelope = new File();
		$envelope->setId(10);
		$envelope->setUserId('john');
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$envelope->setMetadata(self::frozenMarker());
		$document = new File();
		$document->setId(11);
		$document->setMetadata([]);
		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(ObserverProfilePolicy::KEY, 'john', [])
			->willReturn((new ResolvedPolicy())->setPolicyKey(ObserverProfilePolicy::KEY)->setEffectiveValue(true)->setSourceScope('system'));
		$this->fileService->expects($this->once())->method('update')->with($envelope);

		$this->getApplier()->sync($envelope, ['signers' => [['participantRole' => 'observer']]]);

		$this->assertTrue($envelope->getMetadata()['policy_snapshot'][ObserverProfilePolicy::KEY]['effectiveValue']);
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheObserverProfileOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			ObserverProfilePolicy::KEY => ['effectiveValue' => false, 'sourceScope' => 'system'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => ['effectiveValue' => false, 'sourceScope' => 'system'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherObserverProfile(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			ObserverProfilePolicy::KEY => ['effectiveValue' => false, 'sourceScope' => 'system'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage(self::MESSAGE);

		$this->getApplier()->apply($file, ['policyOverrides' => [ObserverProfilePolicy::KEY => true]]);
	}

	private function createStoredRequest(int $status, bool $stored): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata(self::frozenMarker() + [
			'policy_snapshot' => [
				ObserverProfilePolicy::KEY => ['effectiveValue' => $stored, 'sourceScope' => 'system'],
			],
		]);
		return $file;
	}

	private function getApplier(): ObserverProfileFilePolicyApplier {
		return new ObserverProfileFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}
}
