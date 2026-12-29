<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\DocMdp\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\FilePolicy\DocMdpFilePolicyApplier;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class DocMdpFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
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

	private function getApplier(): DocMdpFilePolicyApplier {
		return new DocMdpFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}

	public function testApplySetsDocMdpLevelAndStoresSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(
				DocMdpPolicy::KEY,
				null,
				[DocMdpPolicy::KEY => 3],
				['type' => 'user', 'id' => 'john'],
			)
			->willReturn($this->createResolvedPolicy(3, sourceScope: 'user'));

		$this->getApplier()->apply($file, [
			'policyOverrides' => [DocMdpPolicy::KEY => 3],
			'policyActiveContext' => ['type' => 'user', 'id' => 'john'],
		]);

		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS, $file->getDocmdpLevelEnum());
		$this->assertSame([
			'policy_snapshot' => [
				'docmdp' => [
					'effectiveValue' => 3,
					'sourceScope' => 'user',
				],
			],
		], $file->getMetadata());
	}

	public function testSyncUpdatesWhenResolvedValueChanges(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('john');
		$file->setDocmdpLevelEnum(DocMdpLevel::NOT_CERTIFIED);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(DocMdpPolicy::KEY, 'john', [])
			->willReturn($this->createResolvedPolicy(2));

		$this->fileService
			->expects($this->once())
			->method('update')
			->with($this->identicalTo($file));

		$this->getApplier()->sync($file, []);
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $file->getDocmdpLevelEnum());
	}

	public function testSyncDoesNotPersistWhenNothingChangedAndSnapshotExists(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('john');
		$file->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_FORM_FILLING);
		$file->setMetadata([
			'policy_snapshot' => [
				'docmdp' => [
					'effectiveValue' => 2,
					'sourceScope' => 'system',
				],
			],
		]);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(DocMdpPolicy::KEY, 'john', [])
			->willReturn($this->createResolvedPolicy(2));

		$this->fileService
			->expects($this->never())
			->method('update');

		$this->getApplier()->sync($file, []);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $policyOverrides
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredLevel(int $status, array $metadata, array $policyOverrides): void {
		$file = $this->createStoredRequest($status, $metadata);
		$storedMetadata = $file->getMetadata();

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => $policyOverrides]);

		$this->assertSame(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, $file->getDocmdpLevelEnum());
		$this->assertSame($storedMetadata, $file->getMetadata());
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}> */
	public static function provideFrozenUpdates(): iterable {
		yield 'nothing submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), []];
		yield 'stored level sent again' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [DocMdpPolicy::KEY => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value]];
		yield 'stored level sent again as a string' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [DocMdpPolicy::KEY => '1']];
		yield 'null submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [DocMdpPolicy::KEY => null]];
		yield 'returned to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), []];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], []];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheLevelOfAFrozenRequestIsRefused(int $status, array $metadata, mixed $submittedLevel): void {
		$file = $this->createStoredRequest($status, $metadata);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The PDF certification cannot be changed after the signing flow has started.');

		$this->getApplier()->sync($file, ['policyOverrides' => [DocMdpPolicy::KEY => $submittedLevel]]);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: mixed}> */
	public static function provideFrozenChangeAttempts(): iterable {
		yield 'another level' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), DocMdpLevel::CERTIFIED_FORM_FILLING->value];
		yield 'not certified' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), DocMdpLevel::NOT_CERTIFIED->value];
		yield 'after returning to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), DocMdpLevel::CERTIFIED_FORM_FILLING->value];
		yield 'not a level' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), 'one'];
	}

	public function testADraftStillResolvesTheSubmittedLevel(): void {
		$file = $this->createStoredRequest(FileStatus::DRAFT->value, []);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(DocMdpPolicy::KEY, 'john', [DocMdpPolicy::KEY => 2])
			->willReturn($this->createResolvedPolicy(2, sourceScope: 'request'));
		$this->fileService->expects($this->once())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => [DocMdpPolicy::KEY => 2]]);

		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $file->getDocmdpLevelEnum());
	}

	public function testResolveLevelOfANewRequestUsesTheSubmittedOverride(): void {
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(DocMdpPolicy::KEY, null, [DocMdpPolicy::KEY => 1], ['type' => 'group', 'id' => 'sales'])
			->willReturn($this->createResolvedPolicy(1, sourceScope: 'request'));

		$level = $this->getApplier()->resolveLevel(null, [
			'policyOverrides' => [DocMdpPolicy::KEY => 1],
			'policyActiveContext' => ['type' => 'group', 'id' => 'sales'],
		]);

		$this->assertSame(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, $level);
	}

	public function testResolveLevelOfADraftUsesTheLevelSyncWouldStore(): void {
		$file = $this->createStoredRequest(FileStatus::DRAFT->value, []);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(DocMdpPolicy::KEY, 'john', [DocMdpPolicy::KEY => 2])
			->willReturn($this->createResolvedPolicy(2, sourceScope: 'request'));

		$level = $this->getApplier()->resolveLevel($file, ['policyOverrides' => [DocMdpPolicy::KEY => 2]]);

		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $level);
	}

	public function testResolveLevelOfAFrozenRequestIsTheStoredOneEvenWhenUncertified(): void {
		$file = $this->createStoredRequest(FileStatus::ABLE_TO_SIGN->value, self::frozenMarker() + [
			'policy_snapshot' => [
				DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::NOT_CERTIFIED->value, 'sourceScope' => 'system'],
			],
		]);
		$file->setDocmdpLevelEnum(DocMdpLevel::NOT_CERTIFIED);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->assertSame(DocMdpLevel::NOT_CERTIFIED, $this->getApplier()->resolveLevel($file, []));
	}

	public function testResolveLevelOfAFrozenRequestWithoutAStoredLevelLeavesItToTheCurrentOne(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setDocmdpLevelEnum(DocMdpLevel::NOT_CERTIFIED);

		$this->policyService->expects($this->never())->method('resolveForUserId');

		$this->assertNull($this->getApplier()->resolveLevel($file, []));
	}

	public function testADocumentAddedToAFrozenEnvelopeIsCertifiedLikeTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'request'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, $file->getDocmdpLevelEnum());
		$this->assertSame([
			'policy_snapshot' => [
				DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'request'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeStaysUncertifiedWhenTheEnvelopeIs(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::NOT_CERTIFIED->value, 'sourceScope' => 'system'],
		]);
		$file->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_FORM_FILLING);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame(DocMdpLevel::NOT_CERTIFIED, $file->getDocmdpLevelEnum());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherLevel(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'request'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The PDF certification cannot be changed after the signing flow has started.');

		$this->getApplier()->apply($file, ['policyOverrides' => [DocMdpPolicy::KEY => DocMdpLevel::CERTIFIED_FORM_FILLING->value]]);
	}

	/** @param array<string, mixed> $metadata */
	private function createStoredRequest(int $status, array $metadata): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'system'],
			],
		]);
		return $file;
	}

	private function createResolvedPolicy(int $effectiveValue, string $sourceScope = 'system'): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(DocMdpPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope)
			->setCanUseAsRequestOverride(true)
			->setBlockedBy(null);
	}
}
