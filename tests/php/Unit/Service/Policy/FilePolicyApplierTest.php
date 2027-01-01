<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\FilePolicy\SignatureRejectionFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\SignatureRejectionPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\SignatureRejectionPolicyConfig;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerIpGeolocation\SignerIpGeolocationPolicy;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

final class FilePolicyApplierTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private PolicyService&MockObject $policyService;
	private FileService&MockObject $fileService;
	private IL10N&MockObject $l10n;
	private FileMapper&Stub $fileMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('getRequestLifecycle')->willReturn(PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT);
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->fileMapper = $this->createStub(FileMapper::class);
	}

	private function getApplier(): FilePolicyApplier {
		return new FilePolicyApplier(
			$this->policyService,
			$this->fileService,
			$this->l10n,
			$this->fileMapper,
		);
	}

	public function testAProviderThatOwnsSeveralPolicyKeysIsAppliedOnce(): void {
		// The rejection policy answers for five keys; building its applier once per
		// key would run the same file policy five times on every request.
		$appliers = (new \ReflectionProperty(FilePolicyApplier::class, 'appliers'))
			->getValue($this->getApplier());
		$applierClasses = array_map(static fn (object $applier): string => $applier::class, $appliers);

		$this->assertContains(SignatureRejectionFilePolicyApplier::class, $applierClasses);
		$this->assertSame(array_values(array_unique($applierClasses)), $applierClasses);
	}

	public function testApplyAllAppliesAllRegisteredFilePolicies(): void {
		$file = new FileEntity();
		$identificationDocumentsValue = [
			'enabled' => true,
			'approvers' => ['legal'],
		];
		$identifyMethodsPolicyValue = [
			[
				'name' => 'email',
				'enabled' => true,
				'signatureMethods' => [],
				'minimumTotalVerifiedFactors' => 2,
				'requirement' => 'required',
			],
		];

		$this->policyService
			->method('resolveForUser')
			->willReturnCallback(fn (string $policyKey): ResolvedPolicy => match ($policyKey) {
				SignatureFlowPolicy::KEY => $this->createResolvedPolicy(
					SignatureFlowPolicy::KEY,
					SignatureFlow::PARALLEL->value,
					'system',
				),
				DocMdpPolicy::KEY => $this->createResolvedPolicy(
					DocMdpPolicy::KEY,
					DocMdpLevel::CERTIFIED_FORM_FILLING->value,
					'group',
				),
				FooterPolicy::KEY => $this->createResolvedPolicy(
					FooterPolicy::KEY,
					'{"enabled":true}',
					'system',
				),
				IdentificationDocumentsPolicy::KEY => $this->createResolvedPolicy(
					IdentificationDocumentsPolicy::KEY,
					$identificationDocumentsValue,
					'request',
				),
				LegalInformationPolicy::KEY => $this->createResolvedPolicy(
					LegalInformationPolicy::KEY,
					'Legal snapshot copy',
					'group',
				),
				IdentifyMethodsPolicy::KEY => $this->createResolvedPolicy(
					IdentifyMethodsPolicy::KEY,
					$identifyMethodsPolicyValue,
					'group',
				),
				ObserverProfilePolicy::KEY => $this->createResolvedPolicy(
					ObserverProfilePolicy::KEY,
					true,
					'system',
				),
				SignerGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				SignerIpGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerIpGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => $this->createResolvedPolicy(
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY,
					3600,
					'group',
				),
				SignatureRejectionPolicy::KEY_ENABLED,
				SignatureRejectionPolicy::KEY_BEHAVIOR,
				SignatureRejectionPolicy::KEY_COMMENT_MODE,
				SignatureRejectionPolicy::KEY_VISIBILITY,
				SignatureRejectionPolicy::KEY_COMMENT_VISIBILITY => $this->createResolvedPolicy(
					$policyKey,
					SignatureRejectionPolicyConfig::defaults()->toKeyedValues()[$policyKey],
					'system',
				),
				default => throw new \RuntimeException('Unexpected policy key: ' . $policyKey),
			});

		$this->getApplier()->applyAll($file, []);

		$this->assertSame(SignatureFlow::PARALLEL, $file->getSignatureFlowEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $file->getDocmdpLevelEnum());
		$metadata = $file->getMetadata() ?? [];
		$this->assertArrayHasKey('policy_snapshot', $metadata);
		$this->assertSame([
			'effectiveValue' => SignatureFlow::PARALLEL->value,
			'sourceScope' => 'system',
		], $metadata['policy_snapshot'][SignatureFlowPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => DocMdpLevel::CERTIFIED_FORM_FILLING->value,
			'sourceScope' => 'group',
		], $metadata['policy_snapshot'][DocMdpPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => '{"enabled":true}',
			'sourceScope' => 'system',
		], $metadata['policy_snapshot'][FooterPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => $identificationDocumentsValue,
			'sourceScope' => 'request',
		], $metadata['policy_snapshot'][IdentificationDocumentsPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => $identifyMethodsPolicyValue,
			'sourceScope' => 'group',
		], $metadata['policy_snapshot'][IdentifyMethodsPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => 'Legal snapshot copy',
			'sourceScope' => 'group',
		], $metadata['policy_snapshot'][LegalInformationPolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => true,
			'sourceScope' => 'system',
		], $metadata['policy_snapshot'][ObserverProfilePolicy::KEY] ?? null);
		$this->assertSame([
			'effectiveValue' => 3600,
			'sourceScope' => 'group',
		], $metadata['policy_snapshot'][ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY] ?? null);
		// Every rejection setting is frozen on its own, one snapshot entry per key.
		foreach (SignatureRejectionPolicyConfig::defaults()->toKeyedValues() as $policyKey => $effectiveValue) {
			$this->assertSame([
				'effectiveValue' => $effectiveValue,
				'sourceScope' => 'system',
			], $metadata['policy_snapshot'][$policyKey] ?? null);
		}
	}

	public function testSyncCoreFlowPoliciesPersistsFooterSnapshot(): void {
		$file = new FileEntity();
		$file->setUserId('john');
		$file->setSignatureFlowEnum(SignatureFlow::NONE);
		$file->setDocmdpLevelEnum(DocMdpLevel::NOT_CERTIFIED);

		$this->policyService
			->method('resolveForUserId')
			->willReturnCallback(fn (string $policyKey): ResolvedPolicy => match ($policyKey) {
				SignatureFlowPolicy::KEY => $this->createResolvedPolicy(
					SignatureFlowPolicy::KEY,
					SignatureFlow::ORDERED_NUMERIC->value,
					'group',
				),
				DocMdpPolicy::KEY => $this->createResolvedPolicy(
					DocMdpPolicy::KEY,
					DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value,
					'system',
				),
				FooterPolicy::KEY => $this->createResolvedPolicy(
					FooterPolicy::KEY,
					'{"enabled":false}',
					'system',
				),
				IdentificationDocumentsPolicy::KEY => $this->createResolvedPolicy(
					IdentificationDocumentsPolicy::KEY,
					['enabled' => true, 'approvers' => ['legal']],
					'request',
				),
				SignerGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				SignerIpGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerIpGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => $this->createResolvedPolicy(
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY,
					3600,
					'group',
				),
				SignatureRejectionPolicy::KEY_ENABLED,
				SignatureRejectionPolicy::KEY_BEHAVIOR,
				SignatureRejectionPolicy::KEY_COMMENT_MODE,
				SignatureRejectionPolicy::KEY_VISIBILITY,
				SignatureRejectionPolicy::KEY_COMMENT_VISIBILITY => $this->createResolvedPolicy(
					$policyKey,
					SignatureRejectionPolicyConfig::defaults()->toKeyedValues()[$policyKey],
					'system',
				),
				default => throw new \RuntimeException('Unexpected policy key: ' . $policyKey),
			});

		$saved = null;
		$this->fileService
			->method('update')
			->willReturnCallback(static function (FileEntity $file) use (&$saved): FileEntity {
				$saved = $file->getMetadata();
				return $file;
			});

		$this->getApplier()->syncCoreFlowPolicies($file, []);

		$this->assertSame([
			'effectiveValue' => 3600,
			'sourceScope' => 'group',
		], $file->getMetadata()['policy_snapshot'][ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY] ?? null);
		$this->assertSame($file->getMetadata(), $saved, 'every stored policy is saved');
		$this->assertSame('{"enabled":false}', $file->getMetadata()['policy_snapshot'][FooterPolicy::KEY]['effectiveValue']);
		$this->assertArrayHasKey(IdentificationDocumentsPolicy::KEY, $file->getMetadata()['policy_snapshot']);
		$this->assertArrayHasKey(SignatureRejectionPolicy::KEY_ENABLED, $file->getMetadata()['policy_snapshot']);
		$this->assertSame(SignatureFlow::ORDERED_NUMERIC, $file->getSignatureFlowEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS, $file->getDocmdpLevelEnum());
	}

	public function testSyncAllPoliciesSyncsAllRegisteredProviders(): void {
		$file = new FileEntity();
		$file->setUserId('john');
		$file->setSignatureFlowEnum(SignatureFlow::PARALLEL);
		$file->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_FORM_FILLING);
		$file->setMetadata([
			'policy_snapshot' => [
				SignatureFlowPolicy::KEY => [
					'effectiveValue' => SignatureFlow::PARALLEL->value,
					'sourceScope' => 'system',
				],
				DocMdpPolicy::KEY => [
					'effectiveValue' => DocMdpLevel::CERTIFIED_FORM_FILLING->value,
					'sourceScope' => 'group',
				],
				FooterPolicy::KEY => [
					'effectiveValue' => '{"enabled":false}',
					'sourceScope' => 'system',
				],
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => [
						'enabled' => true,
						'approvers' => ['legal'],
					],
					'sourceScope' => 'request',
				],
				IdentifyMethodsPolicy::KEY => [
					'effectiveValue' => [
						[
							'name' => 'email',
							'enabled' => true,
							'signatureMethods' => [],
							'requirement' => 'required',
						],
					],
					'sourceScope' => 'system',
				],
			],
		]);

		$this->policyService
			->method('resolveForUserId')
			->willReturnCallback(fn (string $policyKey): ResolvedPolicy => match ($policyKey) {
				SignatureFlowPolicy::KEY => $this->createResolvedPolicy(
					SignatureFlowPolicy::KEY,
					SignatureFlow::PARALLEL->value,
					'system',
				),
				DocMdpPolicy::KEY => $this->createResolvedPolicy(
					DocMdpPolicy::KEY,
					DocMdpLevel::CERTIFIED_FORM_FILLING->value,
					'group',
				),
				FooterPolicy::KEY => $this->createResolvedPolicy(
					FooterPolicy::KEY,
					'{"enabled":false}',
					'system',
				),
				IdentificationDocumentsPolicy::KEY => $this->createResolvedPolicy(
					IdentificationDocumentsPolicy::KEY,
					[
						'enabled' => true,
						'approvers' => ['legal'],
					],
					'request',
				),
				LegalInformationPolicy::KEY => $this->createResolvedPolicy(
					LegalInformationPolicy::KEY,
					'Legal snapshot copy',
					'group',
				),
				IdentifyMethodsPolicy::KEY => $this->createResolvedPolicy(
					IdentifyMethodsPolicy::KEY,
					[
						[
							'name' => 'email',
							'enabled' => true,
							'signatureMethods' => [],
							'requirement' => 'required',
						],
					],
					'system',
				),
				SignerGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				SignerIpGeolocationPolicy::KEY => $this->createResolvedPolicy(
					SignerIpGeolocationPolicy::KEY,
					[
						'mode' => 'disabled',
					],
					'system',
				),
				ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => $this->createResolvedPolicy(
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY,
					3600,
					'group',
				),
				SignatureRejectionPolicy::KEY_ENABLED,
				SignatureRejectionPolicy::KEY_BEHAVIOR,
				SignatureRejectionPolicy::KEY_COMMENT_MODE,
				SignatureRejectionPolicy::KEY_VISIBILITY,
				SignatureRejectionPolicy::KEY_COMMENT_VISIBILITY => $this->createResolvedPolicy(
					$policyKey,
					SignatureRejectionPolicyConfig::defaults()->toKeyedValues()[$policyKey],
					'system',
				),
				default => throw new \RuntimeException('Unexpected policy key: ' . $policyKey),
			});

		$saved = null;
		$this->fileService
			->method('update')
			->willReturnCallback(static function (FileEntity $file) use (&$saved): FileEntity {
				$saved = $file->getMetadata();
				return $file;
			});

		$this->getApplier()->syncAllPolicies($file, []);

		$this->assertSame([
			'effectiveValue' => 3600,
			'sourceScope' => 'group',
		], $file->getMetadata()['policy_snapshot'][ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY] ?? null);
		$this->assertSame($file->getMetadata(), $saved, 'every stored policy is saved');
		$this->assertSame(SignatureFlow::PARALLEL, $file->getSignatureFlowEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $file->getDocmdpLevelEnum());
		$this->assertArrayHasKey(FooterPolicy::KEY, $file->getMetadata()['policy_snapshot']);
		$this->assertArrayHasKey(IdentificationDocumentsPolicy::KEY, $file->getMetadata()['policy_snapshot']);
		$this->assertArrayHasKey(LegalInformationPolicy::KEY, $file->getMetadata()['policy_snapshot']);
		$this->assertArrayHasKey(SignatureRejectionPolicy::KEY_ENABLED, $file->getMetadata()['policy_snapshot']);
	}

	private function createResolvedPolicy(
		string $policyKey,
		mixed $effectiveValue,
		string $sourceScope,
	): ResolvedPolicy {
		return (new ResolvedPolicy())
			->setPolicyKey($policyKey)
			->setEffectiveValue($effectiveValue)
			->setSourceScope($sourceScope)
			->setVisible(true)
			->setEditableByCurrentActor(true)
			->setCanUseAsRequestOverride(true)
			->setCanSaveAsUserDefault(true);
	}
}
