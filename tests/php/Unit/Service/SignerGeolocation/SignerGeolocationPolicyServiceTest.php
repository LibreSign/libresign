<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\SignerGeolocation;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SignerGeolocationPolicyServiceTest extends TestCase {
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private IL10N&MockObject $l10n;

	protected function setUp(): void {
		parent::setUp();
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
	}

	private function getService(): SignerGeolocationPolicyService {
		return new SignerGeolocationPolicyService(
			$this->fileMapper,
			$this->signRequestMapper,
			$this->l10n,
		);
	}

	#[DataProvider('provideEffectiveRequirementMatrix')]
	public function testResolveEffectiveRequirement(
		string $policyMode,
		bool $requesterRequiresGeolocation,
		SignerGeolocationMode $expected,
	): void {
		$file = $this->createFileWithSnapshot(['mode' => $policyMode]);

		$this->assertSame(
			$expected,
			$this->getService()->resolveEffectiveRequirement($file, $requesterRequiresGeolocation),
		);
	}

	/** @return iterable<string, array{0: string, 1: bool, 2: SignerGeolocationMode}> */
	public static function provideEffectiveRequirementMatrix(): iterable {
		yield 'disabled policy ignores requester choice' => ['disabled', false, SignerGeolocationMode::DISABLED];
		yield 'disabled policy rejects requester requirement' => ['disabled', true, SignerGeolocationMode::DISABLED];
		yield 'optional policy without requester requirement' => ['optional', false, SignerGeolocationMode::DISABLED];
		yield 'optional policy with requester requirement' => ['optional', true, SignerGeolocationMode::REQUIRED];
		yield 'required policy without requester requirement' => ['required', false, SignerGeolocationMode::REQUIRED];
		yield 'required policy with requester requirement' => ['required', true, SignerGeolocationMode::REQUIRED];
	}

	public function testValidateRequesterConfigurationRejectsWhenDisabled(): void {
		$file = $this->createFileWithSnapshot(['mode' => 'disabled']);

		$this->expectException(LibresignException::class);
		$this->getService()->validateRequesterConfiguration($file, true);
	}

	public function testValidateRequesterConfigurationAllowsOptionalMode(): void {
		$file = $this->createFileWithSnapshot(['mode' => 'optional']);

		$this->getService()->validateRequesterConfiguration($file, true);
		$this->addToAssertionCount(1);
	}

	public function testValidateRequesterConfigurationAllowsRequiredMode(): void {
		$file = $this->createFileWithSnapshot(['mode' => 'required']);

		$this->getService()->validateRequesterConfiguration($file, true);
		$this->addToAssertionCount(1);
	}

	public function testGetPolicyValueDefaultsDisabledWhenSnapshotAbsent(): void {
		$file = new File();

		$this->assertSame([
			'mode' => 'disabled',
		], $this->getService()->getPolicyValue($file));
	}

	public function testGetFrozenRequirementIgnoresInvalidOptionalSignerRequirement(): void {
		$signRequest = new SignRequest();
		$signRequest->setMetadata([
			SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY => SignerGeolocationMode::OPTIONAL->value,
		]);

		$this->assertNull($this->getService()->getFrozenRequirement($signRequest));
	}

	public function testGetFrozenRequirementReadsDeviceRequirementKey(): void {
		$signRequest = new SignRequest();
		$signRequest->setMetadata([
			'deviceGeolocationRequirement' => SignerGeolocationMode::REQUIRED->value,
		]);

		$this->assertSame(
			SignerGeolocationMode::REQUIRED,
			$this->getService()->getFrozenRequirement($signRequest),
		);
	}

	public function testPersistEffectiveRequirementStoresPerSignerRequirement(): void {
		$file = $this->createFileWithSnapshot(['mode' => 'optional']);
		$service = $this->getService();

		$requiredSigner = new SignRequest();
		$requiredSigner->setId(10);
		$optionalSigner = new SignRequest();
		$optionalSigner->setId(11);

		$persisted = [];
		$this->signRequestMapper
			->expects($this->never())
			->method('update');
		$this->signRequestMapper
			->method('mutateMetadata')
			->willReturnCallback(static function (SignRequest $target, callable $mutator) use (&$persisted): SignRequest {
				$updated = new SignRequest();
				$updated->setId($target->getId());
				$updated->setMetadata($mutator($target->getMetadata() ?? []));
				$persisted[$target->getId()] = $updated->getMetadata();
				return $updated;
			});

		$service->persistEffectiveRequirement($requiredSigner, $file, true);
		$service->persistEffectiveRequirement($optionalSigner, $file, false);

		$this->assertSame(
			SignerGeolocationMode::REQUIRED->value,
			$persisted[10][SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY] ?? null,
		);
		$this->assertSame(
			SignerGeolocationMode::DISABLED->value,
			$persisted[11][SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY] ?? null,
		);
	}

	public function testPersistEffectiveRequirementPreservesConcurrentDatabaseMetadata(): void {
		$file = $this->createFileWithSnapshot(['mode' => 'optional']);
		$signRequest = new SignRequest();
		$signRequest->setId(42);
		$signRequest->setMetadata(['stale' => true]);

		$liveDbMetadata = [
			'notify' => [['method' => 'mail', 'date' => 1_700_000_000]],
			'signed_copy' => ['secret_hash' => 'concurrent-grant'],
			'sendSignedCopy' => true,
		];
		$captured = null;
		$this->signRequestMapper
			->expects($this->never())
			->method('getById');
		$this->signRequestMapper
			->expects($this->never())
			->method('update');
		$this->signRequestMapper
			->method('mutateMetadata')
			->willReturnCallback(static function (SignRequest $target, callable $mutator) use ($liveDbMetadata, &$captured): SignRequest {
				$updated = new SignRequest();
				$updated->setId($target->getId());
				$updated->setMetadata($mutator($liveDbMetadata));
				$captured = $updated->getMetadata();
				return $updated;
			});

		$this->getService()->persistEffectiveRequirement($signRequest, $file, false);

		$expected = [
			...$liveDbMetadata,
			SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY => SignerGeolocationMode::DISABLED->value,
		];
		$this->assertSame($expected, $captured);
		$this->assertSame($expected, $signRequest->getMetadata());
	}

	public function testGetPolicyValueReadsSnapshotFromEnvelopeChild(): void {
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setMetadata([]);

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setMetadata([
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => [
					'effectiveValue' => ['mode' => 'required'],
					'sourceScope' => 'system',
				],
			],
		]);

		$this->fileMapper
			->expects($this->once())
			->method('getById')
			->with(1)
			->willReturn($envelope);

		$this->assertSame(
			['mode' => 'required'],
			$this->getService()->getPolicyValue($child),
		);
	}

	/** @param array{mode: string} $policyValue */
	private function createFileWithSnapshot(array $policyValue): File {
		$file = new File();
		$file->setMetadata([
			'policy_snapshot' => [
				SignerGeolocationPolicy::KEY => [
					'effectiveValue' => $policyValue,
					'sourceScope' => 'system',
				],
			],
		]);

		return $file;
	}
}
