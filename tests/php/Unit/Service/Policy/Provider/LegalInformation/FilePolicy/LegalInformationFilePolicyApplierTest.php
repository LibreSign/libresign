<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\LegalInformation\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\FilePolicy\LegalInformationFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Tests\Unit\Service\Policy\FrozenEnvelopeFixture;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class LegalInformationFilePolicyApplierTest extends TestCase {
	use FrozenEnvelopeFixture;

	private const string STORED = 'Stored legal copy';

	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private IL10N&MockObject $l10n;
	private FileMapper&MockObject $fileMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('getRequestLifecycle')->willReturn(PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
	}

	private function getApplier(): LegalInformationFilePolicyApplier {
		return new LegalInformationFilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}

	public function testApplyStoresSnapshot(): void {
		$file = new \OCA\Libresign\Db\File();
		$legalInformationValue = 'Snapshot legal copy';

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(LegalInformationPolicy::KEY, null, [LegalInformationPolicy::KEY => $legalInformationValue])
			->willReturn($this->createResolvedPolicy($legalInformationValue, sourceScope: 'group'));

		$this->getApplier()->apply($file, [
			'policyOverrides' => [LegalInformationPolicy::KEY => $legalInformationValue],
		]);

		$this->assertSame([
			'policy_snapshot' => [
				LegalInformationPolicy::KEY => [
					'effectiveValue' => $legalInformationValue,
					'sourceScope' => 'group',
				],
			],
		], $file->getMetadata());
	}

	public function testApplyThrowsWhenRequestOverrideIsBlocked(): void {
		$file = new \OCA\Libresign\Db\File();
		$legalInformationValue = 'Blocked legal copy';

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(LegalInformationPolicy::KEY, null, [LegalInformationPolicy::KEY => $legalInformationValue])
			->willReturn($this->createResolvedPolicy(
				$legalInformationValue,
				sourceScope: 'group',
				canUseAsRequestOverride: false,
				blockedBy: 'group',
			));

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier()->apply($file, [
			'policyOverrides' => [LegalInformationPolicy::KEY => $legalInformationValue],
		]);
	}

	public function testSyncPersistsWhenSnapshotChanges(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('john');
		$legalInformationValue = 'Request legal copy';

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(LegalInformationPolicy::KEY, 'john', [LegalInformationPolicy::KEY => $legalInformationValue])
			->willReturn($this->createResolvedPolicy($legalInformationValue, sourceScope: 'request'));

		$this->fileService
			->expects($this->once())
			->method('update')
			->with($this->identicalTo($file));

		$this->getApplier()->sync($file, [
			'policyOverrides' => [LegalInformationPolicy::KEY => $legalInformationValue],
		]);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $policyOverrides
	 */
	#[DataProvider('provideFrozenUpdates')]
	public function testAFrozenRequestKeepsItsStoredLegalInformation(int $status, array $metadata, array $policyOverrides): void {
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
		yield 'stored text sent again' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [LegalInformationPolicy::KEY => self::STORED]];
		yield 'null submitted' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), [LegalInformationPolicy::KEY => null]];
		yield 'returned to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), []];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], []];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideFrozenChangeAttempts')]
	public function testChangingTheLegalInformationOfAFrozenRequestIsRefused(int $status, array $metadata, mixed $submitted): void {
		$file = $this->createStoredRequest($status, $metadata);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		$this->expectExceptionMessage('The legal information cannot be changed after the signing flow has started.');

		$this->getApplier()->sync($file, ['policyOverrides' => [LegalInformationPolicy::KEY => $submitted]]);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: string}> */
	public static function provideFrozenChangeAttempts(): iterable {
		yield 'another text' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), 'Another legal copy'];
		yield 'a list instead of a text' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ['Stored legal copy']];
		yield 'cleared' => [FileStatus::ABLE_TO_SIGN->value, self::frozenMarker(), ''];
		yield 'after returning to draft' => [FileStatus::DRAFT->value, self::frozenMarker(), 'Another legal copy'];
		yield 'sent before the text was stored' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot' => []], self::STORED];
	}

	#[DataProvider('provideEnvelopeSubmissions')]
	public function testAnEnvelopeAnswersWithTheTextStoredOnItsDocuments(string $submitted, bool $accepted): void {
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
				LegalInformationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		$this->fileMapper->expects($this->atLeastOnce())->method('getChildrenFiles')->with(10)->willReturn([$document]);

		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');
		if (!$accepted) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionCode(422);
		}

		$this->getApplier()->sync($envelope, ['policyOverrides' => [LegalInformationPolicy::KEY => $submitted]]);

		$this->assertTrue($accepted);
	}

	/** @return iterable<string, array{0: string, 1: bool}> */
	public static function provideEnvelopeSubmissions(): iterable {
		yield 'stored text sent again' => [self::STORED, true];
		yield 'another text' => ['Another legal copy', false];
	}

	public function testADraftStillResolvesTheSubmittedLegalInformation(): void {
		$file = $this->createStoredRequest(FileStatus::DRAFT->value, []);

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(LegalInformationPolicy::KEY, 'john', [LegalInformationPolicy::KEY => 'Draft legal copy'])
			->willReturn($this->createResolvedPolicy('Draft legal copy', sourceScope: 'request'));
		$this->fileService->expects($this->once())->method('update');

		$this->getApplier()->sync($file, ['policyOverrides' => [LegalInformationPolicy::KEY => 'Draft legal copy']]);

		$this->assertSame('Draft legal copy', $file->getMetadata()['policy_snapshot'][LegalInformationPolicy::KEY]['effectiveValue']);
	}

	public function testADocumentAddedToAFrozenEnvelopeKeepsTheTextOfTheEnvelope(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			LegalInformationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->getApplier()->apply($file, []);

		$this->assertSame([
			'policy_snapshot' => [
				LegalInformationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
			],
		], $file->getMetadata());
	}

	public function testADocumentAddedToAFrozenEnvelopeRefusesAnotherText(): void {
		$file = new File();
		$this->addToEnvelope($this->fileMapper, $file, [
			LegalInformationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'group'],
		]);

		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getApplier()->apply($file, ['policyOverrides' => [LegalInformationPolicy::KEY => 'Another legal copy']]);
	}

	/** @param array<string, mixed> $metadata */
	private function createStoredRequest(int $status, array $metadata): File {
		$file = new File();
		$file->setUserId('john');
		$file->setStatus($status);
		$file->setMetadata($metadata + [
			'policy_snapshot' => [
				LegalInformationPolicy::KEY => ['effectiveValue' => self::STORED, 'sourceScope' => 'request'],
			],
		]);
		return $file;
	}

	private function createResolvedPolicy(
		string $effectiveValue,
		string $sourceScope = 'system',
		bool $canUseAsRequestOverride = true,
		?string $blockedBy = null,
	): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(LegalInformationPolicy::KEY)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope)
			->setCanUseAsRequestOverride($canUseAsRequestOverride)
			->setBlockedBy($blockedBy);
	}
}
