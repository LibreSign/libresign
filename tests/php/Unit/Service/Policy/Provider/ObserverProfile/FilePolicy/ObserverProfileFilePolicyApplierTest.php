<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\ObserverProfile\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\FilePolicy\ObserverProfileFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class ObserverProfileFilePolicyApplierTest extends TestCase {
	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private IL10N&Stub $l10n;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createStub(IL10N::class);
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

	private function getApplier(): ObserverProfileFilePolicyApplier {
		return new ObserverProfileFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
		);
	}
}
