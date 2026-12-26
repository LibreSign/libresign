<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\ExpirationRules\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\FilePolicy\ExpirationRulesFilePolicyApplier;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class ExpirationRulesFilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private const string KEY = ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY;

	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private FileMapper&MockObject $fileMapper;
	private IL10N&MockObject $l10n;

	public function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('getRequestLifecycle')->willReturn(PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT);
		$this->fileService = $this->createMock(FileService::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->fileMapper->method('findEnvelope')->willReturn(null);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
	}

	private function getApplier(): ExpirationRulesFilePolicyApplier {
		return new ExpirationRulesFilePolicyApplier($this->policyService, $this->fileService, $this->l10n, $this->fileMapper);
	}

	public function testItIsTheApplierOfTheExpirationRulesPolicies(): void {
		$applier = new FilePolicyApplier($this->policyService, $this->fileService, $this->l10n, $this->fileMapper);
		$appliers = self::invokePrivate($applier, 'appliers');

		$found = array_filter($appliers, static fn (object $applier): bool => $applier instanceof ExpirationRulesFilePolicyApplier);
		$this->assertCount(1, $found);
	}

	public function testApplyStoresTheMaximumValidityResolvedForTheRequester(): void {
		$requester = $this->createMock(IUser::class);
		$file = new File();
		$this->policyService->expects($this->once())
			->method('resolveForUser')
			->with(self::KEY, $requester, [], ['type' => 'group', 'id' => 'finance'])
			->willReturn($this->resolved('7200', 'group'));

		$this->getApplier()->apply($file, [
			'userManager' => $requester,
			'policyActiveContext' => ['type' => 'group', 'id' => 'finance'],
		]);

		$this->assertSame(['policy_snapshot' => [self::KEY => [
			'effectiveValue' => 7200,
			'sourceScope' => 'group',
		]]], $file->getMetadata());
	}

	public function testARequestCannotChooseItsOwnMaximumValidity(): void {
		$file = new File();
		$this->policyService->method('resolveForUser')
			->with(self::KEY, null, [self::KEY => 999999])
			->willReturn($this->resolved(3600, 'system', canUseAsRequestOverride: false));

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);
		try {
			$this->getApplier()->apply($file, ['policyOverrides' => [self::KEY => '999999']]);
		} finally {
			$this->assertNull($file->getMetadata());
		}
	}

	public function testADraftTakesTheRequestersCurrentMaximumValidity(): void {
		$file = $this->file(FileStatus::DRAFT, stored: 3600);
		$this->policyService->expects($this->once())
			->method('resolveForUserId')
			->with(self::KEY, 'requester', [])
			->willReturn($this->resolved(86400, 'user'));
		$this->fileService->expects($this->once())->method('update')->with($file);

		$this->getApplier()->sync($file, []);

		$this->assertSame(86400, $file->getMetadata()['policy_snapshot'][self::KEY]['effectiveValue']);
	}

	public function testADraftWhoseValueDidNotChangeIsNotWritten(): void {
		$file = $this->file(FileStatus::DRAFT, stored: 3600);
		$this->policyService->method('resolveForUserId')->willReturn($this->resolved(3600, 'group'));
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, []);
	}

	#[DataProvider('frozenRequests')]
	public function testASentRequestKeepsItsMaximumValidity(FileStatus $status, array $data): void {
		$file = $this->file($status, stored: 3600);
		$before = $file->getMetadata();
		$this->policyService->expects($this->never())->method('resolveForUserId');
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->sync($file, $data);

		$this->assertSame($before, $file->getMetadata());
	}

	public static function frozenRequests(): array {
		return [
			'sent' => [FileStatus::ABLE_TO_SIGN, []],
			'partially signed' => [FileStatus::PARTIAL_SIGNED, []],
			'sent, the same value sent again' => [FileStatus::ABLE_TO_SIGN, ['policyOverrides' => [self::KEY => 3600]]],
		];
	}

	public function testChangingTheMaximumValidityOfASentRequestIsRefused(): void {
		$file = $this->file(FileStatus::ABLE_TO_SIGN, stored: 3600);
		$this->fileService->expects($this->never())->method('update');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('The maximum validity cannot be changed after the signing flow has started.');
		$this->getApplier()->sync($file, ['policyOverrides' => [self::KEY => 86400]]);
	}

	#[DataProvider('valuesSentAgainForALegacyRequest')]
	public function testLegacyRequestAcceptsOnlyTheRequestersCurrentSettingWithoutStoringIt(int $sentAgain, bool $refused): void {
		$file = $this->file(FileStatus::ABLE_TO_SIGN, stored: 0);
		$file->setMetadata([]);
		$this->policyService->method('resolveForUserId')
			->with(self::KEY, 'requester')
			->willReturn($this->resolved(3600, 'group'));
		$this->fileService->expects($this->never())->method('update');

		if ($refused) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('The maximum validity cannot be changed after the signing flow has started.');
		}
		$this->getApplier()->sync($file, ['policyOverrides' => [self::KEY => $sentAgain]]);
		$this->assertSame([], $file->getMetadata());
	}

	public static function valuesSentAgainForALegacyRequest(): array {
		return [
			'the current requester setting' => [3600, false],
			'another value' => [86400, true],
		];
	}

	#[DataProvider('waysADocumentGetsItsValue')]
	public function testADocumentOfADraftEnvelopeStoresItsValueOnTheEnvelopeToo(string $way): void {
		$envelope = $this->envelope(FileStatus::DRAFT);
		$document = $this->file(FileStatus::DRAFT, stored: 3600);
		$document->setParentFileId(1);
		$this->fileMapper->method('getById')->with(1)->willReturn($envelope);
		$this->policyService->method('resolveForUserId')->willReturn($this->resolved(86400, 'user'));
		$this->policyService->method('resolveForUser')->willReturn($this->resolved(86400, 'user'));
		$updated = [];
		$this->fileService->method('update')->willReturnCallback(static function (File $file) use (&$updated): File {
			$updated[] = $file->getId();
			return $file;
		});

		$way === 'sync' ? $this->getApplier()->sync($document, []) : $this->getApplier()->apply($document, []);

		$this->assertSame(['effectiveValue' => 86400, 'sourceScope' => 'user'], $envelope->getMetadata()['policy_snapshot'][self::KEY]);
		$this->assertSame(1, $envelope->getMetadata()['filesCount'], 'the rest of the envelope metadata');
		$this->assertContains(1, $updated, 'the envelope is saved');
	}

	public static function waysADocumentGetsItsValue(): array {
		return ['added to the envelope' => ['apply'], 'synced when sent' => ['sync']];
	}

	public function testASentEnvelopeIsNotChangedByItsDocuments(): void {
		$envelope = $this->envelope(FileStatus::ABLE_TO_SIGN);
		$envelope->setMetadata(['filesCount' => 1, 'policy_snapshot' => [self::KEY => ['effectiveValue' => 3600, 'sourceScope' => 'group']]]);
		$before = $envelope->getMetadata();
		$document = new File();
		$document->setParentFileId(1);
		$this->fileMapper->method('getById')->with(1)->willReturn($envelope);
		$this->policyService->method('resolveForUser')->willReturn($this->resolved(86400, 'user'));
		$this->fileService->expects($this->never())->method('update');

		$this->getApplier()->apply($document, []);

		$this->assertSame($before, $envelope->getMetadata());
	}

	private function envelope(FileStatus $status): File {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setUserId('requester');
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum($status);
		$envelope->setMetadata(['filesCount' => 1]);
		return $envelope;
	}

	private function file(FileStatus $status, int $stored): File {
		$file = new File();
		$file->setId(10);
		$file->setUserId('requester');
		$file->setNodeType('file');
		$file->setStatusEnum($status);
		$file->setMetadata(['policy_snapshot' => [self::KEY => ['effectiveValue' => $stored, 'sourceScope' => 'group']]]);
		return $file;
	}

	private function resolved(mixed $value, string $sourceScope, bool $canUseAsRequestOverride = true): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey(self::KEY)
			->setEffectiveValue($value)
			->setSourceScope($sourceScope)
			->setCanUseAsRequestOverride($canUseAsRequestOverride);
	}
}
