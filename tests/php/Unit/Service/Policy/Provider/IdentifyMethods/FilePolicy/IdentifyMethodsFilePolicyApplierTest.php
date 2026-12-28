<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\IdentifyMethods\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\FilePolicy\IdentifyMethodsFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class IdentifyMethodsFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	use FrozenEnvelopeFixture;

	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private IL10N&MockObject $l10n;
	private FileMapper&MockObject $fileMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('getRequestLifecycle')->willReturn(PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT);
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->fileMapper = $this->createMock(FileMapper::class);
	}

	private function getApplier(): IdentifyMethodsFilePolicyApplier {
		return new IdentifyMethodsFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}

	/** @return list<array<string, mixed>> */
	private static function storedFactors(): array {
		return [['name' => 'email', 'enabled' => true, 'signatureMethods' => [], 'requirement' => 'required']];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideFrozenRequests')]
	public function testAFrozenRequestKeepsItsStoredFactorsWhenThePolicyChanges(int $status, array $metadata): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				IdentifyMethodsPolicy::KEY => ['effectiveValue' => self::storedFactors(), 'sourceScope' => 'system'],
			],
		]);
		$storedMetadata = $file->getMetadata();

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);

		$this->assertSame($storedMetadata, $file->getMetadata());
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>}> */
	public static function provideFrozenRequests(): iterable {
		yield 'sent' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']];
		yield 'returned to draft' => [FileStatus::DRAFT->value, ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, []];
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheFactorsOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			IdentifyMethodsPolicy::KEY => ['effectiveValue' => self::storedFactors(), 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				IdentifyMethodsPolicy::KEY => ['effectiveValue' => self::storedFactors(), 'sourceScope' => 'group'],
			],
		], $file->getMetadata());
	}

	public function testApplyStoresIdentifyMethodsSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$effectiveValue = [
			[
				'name' => 'email',
				'enabled' => true,
				'requirement' => 'required',
				'minimumTotalVerifiedFactors' => 2,
			],
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(IdentifyMethodsPolicy::KEY, null, [])
			->willReturn($this->createResolvedPolicy($effectiveValue, 'group'));

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				IdentifyMethodsPolicy::KEY => [
					'effectiveValue' => [
						[
							'name' => 'email',
							'enabled' => true,
							'signatureMethods' => [],
							'minimumTotalVerifiedFactors' => 2,
							'requirement' => 'required',
						],
					],
					'sourceScope' => 'group',
				],
			],
		], $file->getMetadata());
	}

	public function testSyncPersistsWhenSnapshotChanges(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('john');

		$effectiveValue = [
			[
				'name' => 'sms',
				'enabled' => true,
				'requirement' => 'optional',
				'minimumTotalVerifiedFactors' => 2,
			],
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(IdentifyMethodsPolicy::KEY, 'john', [])
			->willReturn($this->createResolvedPolicy($effectiveValue, 'system'));

		$this->fileService
			->expects($this->once())
			->method('update')
			->with($this->identicalTo($file));

		$this->getApplier()->sync($file, []);
	}

	private function createResolvedPolicy(array $effectiveValue, string $sourceScope): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(IdentifyMethodsPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope);
	}
}
