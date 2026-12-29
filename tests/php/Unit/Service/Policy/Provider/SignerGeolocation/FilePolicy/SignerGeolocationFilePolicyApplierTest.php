<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\SignerGeolocation\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\FilePolicy\SignerGeolocationFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SignerGeolocationFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	use FrozenEnvelopeFixture;

	private const array STORED = ['mode' => 'required'];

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

	private function getApplier(bool $withFileMapper = false): SignerGeolocationFilePolicyApplier {
		return new SignerGeolocationFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$withFileMapper ? $this->fileMapper : null,
		);
	}

	public function testApplyStoresSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$policyValue = [
			'mode' => 'optional',
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(
				SignerGeolocationPolicy::KEY,
				null,
				[SignerGeolocationPolicy::KEY => $policyValue],
			)
			->willReturn($this->createResolvedPolicy($policyValue, sourceScope: 'system'));

		$this->getApplier()->apply($file, [
			'policyOverrides' => [SignerGeolocationPolicy::KEY => $policyValue],
		]);

		$this->assertSame([
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => [
					'effectiveValue' => $policyValue,
					'sourceScope' => 'system',
				],
			],
		], $file->getMetadata());
	}

	public function testApplyThrowsWhenRequestOverrideIsBlocked(): void {
		$file = new \OCA\Libresign\Db\File();
		$policyValue = [
			'mode' => 'required',
		];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(SignerGeolocationPolicy::KEY, null, [SignerGeolocationPolicy::KEY => $policyValue])
			->willReturn($this->createResolvedPolicy(
				$policyValue,
				sourceScope: 'system',
				canUseAsRequestOverride: false,
				blockedBy: 'system',
			));

		$this->expectException(\OCA\Libresign\Exception\LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier()->apply($file, [
			'policyOverrides' => [SignerGeolocationPolicy::KEY => $policyValue],
		]);
	}

	public function testSyncDoesNotOverwriteExistingSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('admin');
		$file->setMetadata([
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => [
					'effectiveValue' => ['mode' => 'optional'],
					'sourceScope' => 'system',
				],
			],
		]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);

		$this->assertSame(
			'optional',
			$file->getMetadata()['policy_snapshot'][SignerGeolocationPolicy::KEY]['effectiveValue']['mode'],
		);
	}

	public function testSyncDoesNotWriteCurrentPolicyOnEnvelopeWithoutOwnSnapshot(): void {
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setUserId('admin');
		$envelope->setNodeType('envelope');
		$envelope->setMetadata([
			'policy_snapshot' => [
				'enable_observer_profile' => [
					'effectiveValue' => true,
					'sourceScope' => 'system',
				],
			],
		]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($envelope, []);

		$this->assertArrayNotHasKey(
			SignerGeolocationPolicy::KEY,
			$envelope->getMetadata()['policy_snapshot'],
		);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $policyOverrides
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredGeolocation(int $status, array $metadata, array $policyOverrides): void {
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
		yield 'stored mode sent again' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerGeolocationPolicy::KEY => self::STORED]];
		yield 'stored mode sent again as JSON' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerGeolocationPolicy::KEY => '{"mode":"required"}']];
		yield 'null submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerGeolocationPolicy::KEY => null]];
		yield 'returned to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), []];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], []];
	}

	public function testAFrozenRequestThatStoredNoGeolocationIsNotGivenTheCurrentPolicy(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::frozenMarker());

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);

		$this->assertSame(self::frozenMarker(), $file->getMetadata());
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $submitted
	 */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheGeolocationOfAFrozenRequestIsRefused(int $status, array $metadata, mixed $submitted): void {
		$file = $this->createStoredRequest($status, $metadata);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The device-reported location cannot be changed after the signing flow has started.');

		$this->getApplier()->sync($file, ['policyOverrides' => [SignerGeolocationPolicy::KEY => $submitted]]);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: mixed}> */
	public static function provideFrozenChangeAttempts(): iterable {
		yield 'optional instead of required' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['mode' => 'optional']];
		yield 'disabled' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['mode' => 'disabled']];
		yield 'after returning to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), ['mode' => 'optional']];
		yield 'sent before the value was stored' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot' => []], self::STORED];
	}

	public function testChangingTheGeolocationOfAnEnvelopeFollowsTheValueStoredOnItsDocuments(): void {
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
				SignerGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		$this->fileMapper->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$applier = $this->getApplier(withFileMapper: true);
		$applier->sync($envelope, ['policyOverrides' => [SignerGeolocationPolicy::KEY => self::STORED]]);

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$applier->sync($envelope, ['policyOverrides' => [SignerGeolocationPolicy::KEY => ['mode' => 'optional']]]);
	}

	public function testADraftStillResolvesTheSubmittedGeolocation(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::DRAFT->value);
		$submitted = ['mode' => 'optional'];

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(SignerGeolocationPolicy::KEY, 'john', [SignerGeolocationPolicy::KEY => $submitted])
			->willReturn($this->createResolvedPolicy($submitted, sourceScope: 'request'));
		$this->fileService->expects($this->once())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => [SignerGeolocationPolicy::KEY => $submitted]]);

		$this->assertSame($submitted, $file->getMetadata()['policy_snapshot'][SignerGeolocationPolicy::KEY]['effectiveValue']);
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheValueOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			SignerGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier(withFileMapper: true)->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherValue(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			SignerGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier(withFileMapper: true)->apply($file, ['policyOverrides' => [SignerGeolocationPolicy::KEY => ['mode' => 'disabled']]]);
	}

	/** @param array<string, mixed> $metadata */
	private function createStoredRequest(int $status, array $metadata): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		return $file;
	}

	private function createResolvedPolicy(
		array $effectiveValue,
		string $sourceScope = 'system',
		bool $canUseAsRequestOverride = true,
		?string $blockedBy = null,
	): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(SignerGeolocationPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope)
			->setCanUseAsRequestOverride($canUseAsRequestOverride)
			->setBlockedBy($blockedBy);
	}
}
