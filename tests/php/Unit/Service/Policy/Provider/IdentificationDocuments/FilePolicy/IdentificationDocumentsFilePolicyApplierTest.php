<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\IdentificationDocuments\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\FilePolicy\IdentificationDocumentsFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class IdentificationDocumentsFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	use FrozenEnvelopeFixture;

	private const array STORED = ['enabled' => true, 'approvers' => ['legal']];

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

	private function getApplier(): IdentificationDocumentsFilePolicyApplier {
		return new IdentificationDocumentsFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $policyOverrides
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredIdentificationDocuments(int $status, array $metadata, array $policyOverrides): void {
		$file = $this->createStoredRequest($status, $metadata);
		$storedMetadata = $file->getMetadata();

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => $policyOverrides]);

		$this->assertSame($storedMetadata, $file->getMetadata());
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}> */
	public static function provideFrozenUpdates(): iterable {
		yield 'nothing submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), []];
		yield 'stored value sent again' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [IdentificationDocumentsPolicy::KEY => self::STORED]];
		yield 'stored value sent again in another shape' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [IdentificationDocumentsPolicy::KEY => ['enabled' => 1, 'approvers' => ['legal']]]];
		yield 'stored value sent again as JSON' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [IdentificationDocumentsPolicy::KEY => '{"enabled":true,"approvers":["legal"]}']];
		yield 'null submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [IdentificationDocumentsPolicy::KEY => null]];
		yield 'returned to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), []];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], []];
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $submitted
	 */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheIdentificationDocumentsOfAFrozenRequestIsRefused(int $status, array $metadata, mixed $submitted): void {
		$file = $this->createStoredRequest($status, $metadata);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The identification documents flow cannot be changed after the signing flow has started.');

		$this->getApplier()->sync($file, ['policyOverrides' => [IdentificationDocumentsPolicy::KEY => $submitted]]);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: mixed}> */
	public static function provideFrozenChangeAttempts(): iterable {
		yield 'disabled' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['enabled' => false, 'approvers' => ['legal']]];
		yield 'another approver' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['enabled' => true, 'approvers' => ['admin']]];
		yield 'disabled as a scalar' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), false];
		yield 'after returning to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), ['enabled' => false, 'approvers' => ['legal']]];
		yield 'sent before the value was stored' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot' => []], self::STORED];
	}

	/** @param array<string, mixed> $submitted */
	#[DataProvider('provideEnvelopeSubmissions')]
	public function testAnEnvelopeAnswersWithTheValueStoredOnItsDocuments(array $submitted, bool $accepted): void {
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
				IdentificationDocumentsPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		if (!$accepted) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionCode(422);
		}

		$this->getApplier()->sync($envelope, ['policyOverrides' => [IdentificationDocumentsPolicy::KEY => $submitted]]);

		$this->assertTrue($accepted);
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: bool}> */
	public static function provideEnvelopeSubmissions(): iterable {
		yield 'stored value sent again' => [self::STORED, true];
		yield 'stored value sent again in another shape' => [['enabled' => 1, 'approvers' => ['legal']], true];
		yield 'another value' => [['enabled' => false, 'approvers' => ['legal']], false];
	}

	public function testADraftStillResolvesTheSubmittedIdentificationDocuments(): void {
		$file = $this->createStoredRequest(FileStatus::DRAFT->value, []);
		$submitted = ['enabled' => false, 'approvers' => ['admin']];

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(IdentificationDocumentsPolicy::KEY, 'john', [IdentificationDocumentsPolicy::KEY => $submitted])
			->willReturn($this->createResolvedPolicy($submitted, sourceScope: 'request'));
		$this->fileService->expects($this->once())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => [IdentificationDocumentsPolicy::KEY => $submitted]]);

		$this->assertSame($submitted, $file->getMetadata()['policy_snapshot'][IdentificationDocumentsPolicy::KEY]['effectiveValue']);
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheValueOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			IdentificationDocumentsPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherValue(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			IdentificationDocumentsPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier()->apply($file, ['policyOverrides' => [IdentificationDocumentsPolicy::KEY => ['enabled' => false]]]);
	}

	/** @param array<string, mixed> $metadata */
	private function createStoredRequest(int $status, array $metadata): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		return $file;
	}

	public function testApplyStoresSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$policyValue = [
			'enabled' => true,
			'approvers' => ['legal', 'admin'],
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(
				IdentificationDocumentsPolicy::KEY,
				null,
				[IdentificationDocumentsPolicy::KEY => $policyValue],
				['type' => 'group', 'id' => 'g1'],
			)
			->willReturn($this->createResolvedPolicy($policyValue, sourceScope: 'group'));

		$this->getApplier()->apply($file, [
			'policyOverrides' => [IdentificationDocumentsPolicy::KEY => $policyValue],
			'policyActiveContext' => ['type' => 'group', 'id' => 'g1'],
		]);

		$this->assertSame([
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => $policyValue,
					'sourceScope' => 'group',
				],
			],
		], $file->getMetadata());
	}

	public function testApplyThrowsWhenRequestOverrideIsBlocked(): void {
		$file = new \OCA\Libresign\Db\File();
		$policyValue = [
			'enabled' => true,
			'approvers' => ['legal'],
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(IdentificationDocumentsPolicy::KEY, null, [IdentificationDocumentsPolicy::KEY => $policyValue])
			->willReturn($this->createResolvedPolicy(
				$policyValue,
				sourceScope: 'group',
				canUseAsRequestOverride: false,
				blockedBy: 'group',
			));

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier()->apply($file, [
			'policyOverrides' => [IdentificationDocumentsPolicy::KEY => $policyValue],
		]);
	}

	public function testSyncUpdatesFileWhenSnapshotChanges(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('john');
		$policyValue = [
			'enabled' => false,
			'approvers' => ['admin'],
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(IdentificationDocumentsPolicy::KEY, 'john', [])
			->willReturn($this->createResolvedPolicy($policyValue, sourceScope: 'request'));

		$this->fileService
			->expects($this->once())
			->method('update')
			->with($this->identicalTo($file));

		$this->getApplier()->sync($file, []);
	}

	private function createResolvedPolicy(
		array $effectiveValue,
		string $sourceScope = 'system',
		bool $canUseAsRequestOverride = true,
		?string $blockedBy = null,
	): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(IdentificationDocumentsPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope)
			->setCanUseAsRequestOverride($canUseAsRequestOverride)
			->setBlockedBy($blockedBy);
	}
}
