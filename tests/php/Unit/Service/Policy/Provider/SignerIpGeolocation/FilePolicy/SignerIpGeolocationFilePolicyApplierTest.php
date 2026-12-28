<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\SignerIpGeolocation\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignerIpGeolocation\FilePolicy\SignerIpGeolocationFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\SignerIpGeolocation\SignerIpGeolocationPolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SignerIpGeolocationFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	use FrozenEnvelopeFixture;

	private const array STORED = ['mode' => 'enabled'];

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

	private function getApplier(bool $withFileMapper = false): SignerIpGeolocationFilePolicyApplier {
		return new SignerIpGeolocationFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$withFileMapper ? $this->fileMapper : null,
		);
	}

	public function testApplyStoresSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$policyValue = ['mode' => 'enabled'];

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->willReturn($this->createResolvedPolicy($policyValue));

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				SignerIpGeolocationPolicy::KEY => [
					'effectiveValue' => $policyValue,
					'sourceScope' => 'system',
				],
			],
		], $file->getMetadata());
	}

	public function testSyncDoesNotOverwriteExistingSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('admin');
		$file->setMetadata([
			'policy_snapshot' => [
				SignerIpGeolocationPolicy::KEY => [
					'effectiveValue' => ['mode' => 'enabled'],
					'sourceScope' => 'system',
				],
			],
		]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);

		$this->assertSame('enabled', $file->getMetadata()['policy_snapshot'][SignerIpGeolocationPolicy::KEY]['effectiveValue']['mode']);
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
			SignerIpGeolocationPolicy::KEY,
			$envelope->getMetadata()['policy_snapshot'],
		);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $policyOverrides
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredIpGeolocation(int $status, array $metadata, array $policyOverrides): void {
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
		yield 'stored mode sent again' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerIpGeolocationPolicy::KEY => self::STORED]];
		yield 'stored mode sent again as JSON' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerIpGeolocationPolicy::KEY => '{"mode":"enabled"}']];
		yield 'null submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [SignerIpGeolocationPolicy::KEY => null]];
		yield 'returned to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), []];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], []];
	}

	public function testAFrozenRequestThatStoredNoIpGeolocationIsNotGivenTheCurrentPolicy(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setMetadata(self::frozenMarker());

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);

		$this->assertSame(self::frozenMarker(), $file->getMetadata());
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheIpGeolocationOfAFrozenRequestIsRefused(int $status, array $metadata, mixed $submitted): void {
		$file = $this->createStoredRequest($status, $metadata);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The IP-based approximate location cannot be changed after the signing flow has started.');

		$this->getApplier()->sync($file, ['policyOverrides' => [SignerIpGeolocationPolicy::KEY => $submitted]]);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: mixed}> */
	public static function provideFrozenChangeAttempts(): iterable {
		yield 'disabled' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['mode' => 'disabled']];
		yield 'after returning to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), ['mode' => 'disabled']];
		yield 'sent before the value was stored' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot' => []], self::STORED];
	}

	public function testChangingTheIpGeolocationOfAnEnvelopeFollowsTheValueStoredOnItsDocuments(): void {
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
				SignerIpGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		$this->fileMapper->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$applier = $this->getApplier(withFileMapper: true);
		$applier->sync($envelope, ['policyOverrides' => [SignerIpGeolocationPolicy::KEY => self::STORED]]);

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$applier->sync($envelope, ['policyOverrides' => [SignerIpGeolocationPolicy::KEY => ['mode' => 'disabled']]]);
	}

	public function testADraftStillResolvesTheSubmittedIpGeolocation(): void {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus(FileStatus::DRAFT->value);
		$submitted = ['mode' => 'disabled'];

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(SignerIpGeolocationPolicy::KEY, 'john', [SignerIpGeolocationPolicy::KEY => $submitted])
			->willReturn($this->createResolvedPolicy($submitted));
		$this->fileService->expects($this->once())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => [SignerIpGeolocationPolicy::KEY => $submitted]]);

		$this->assertSame($submitted, $file->getMetadata()['policy_snapshot'][SignerIpGeolocationPolicy::KEY]['effectiveValue']);
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheValueOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			SignerIpGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier(withFileMapper: true)->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				SignerIpGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherValue(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			SignerIpGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier(withFileMapper: true)->apply($file, ['policyOverrides' => [SignerIpGeolocationPolicy::KEY => ['mode' => 'disabled']]]);
	}

	/** @param array<string, mixed> $metadata */
	private function createStoredRequest(int $status, array $metadata): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				SignerIpGeolocationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		return $file;
	}

	private function createResolvedPolicy(array $effectiveValue): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(SignerIpGeolocationPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope('system')
			->setCanUseAsRequestOverride(true);
	}
}
