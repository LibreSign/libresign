<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicyValue;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureTextService;
use OCP\Files\IAppData;
use OCP\IConfig;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

final class SignatureBackgroundServiceConsolidatedTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignatureBackgroundService $service;
	private IAppData&Stub $appData;
	private IConfig&Stub $config;
	private ITempManager&Stub $tempManager;
	private SignatureTextService&Stub $signatureTextService;
	private PolicyService&MockObject $policyService;

	protected function setUp(): void {
		$this->appData = $this->createStub(IAppData::class);
		$this->config = $this->createStub(IConfig::class);
		$this->tempManager = $this->createStub(ITempManager::class);
		$this->signatureTextService = $this->createStub(SignatureTextService::class);
		$this->policyService = $this->createMock(PolicyService::class);
	}

	private function getClass(): SignatureBackgroundService {
		$this->service = new SignatureBackgroundService(
			$this->appData,
			$this->config,
			$this->tempManager,
			$this->signatureTextService,
			$this->policyService,
		);
		return $this->service;
	}

	private function createResolvedPolicy(string $effectiveValue): ResolvedPolicy {
		$policy = new ResolvedPolicy();
		$policy->setEffectiveValue($effectiveValue);
		return $policy;
	}

	public function testGetSignatureBackgroundTypeReadsFromConsolidatedStampPolicy(): void {
		$consolidatedValue = json_encode([
			'template' => 'Dear @{firstname}',
			'template_font_size' => SignatureTextPolicyValue::DEFAULT_TEMPLATE_FONT_SIZE,
			'signature_font_size' => SignatureTextPolicyValue::DEFAULT_SIGNATURE_FONT_SIZE,
			'signature_width' => SignatureTextPolicyValue::DEFAULT_SIGNATURE_WIDTH,
			'signature_height' => SignatureTextPolicyValue::DEFAULT_SIGNATURE_HEIGHT,
			'background_type' => 'custom',
			'render_mode' => 'default',
		], JSON_THROW_ON_ERROR);

		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(SignatureTextPolicy::KEY)
			->willReturn($this->createResolvedPolicy($consolidatedValue));

		$result = $this->getClass()->getSignatureBackgroundType();

		$this->assertSame('custom', $result);
	}

	public function testGetSignatureBackgroundTypeDefaultsToDefaultWhenNotSet(): void {
		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(SignatureTextPolicy::KEY)
			->willReturn($this->createResolvedPolicy('{}'));

		$result = $this->getClass()->getSignatureBackgroundType();

		$this->assertSame('default', $result);
	}

	public function testGetSignatureBackgroundTypeReturnsDefaultForInvalidValue(): void {
		$consolidatedValue = json_encode([
			'background_type' => 'INVALID_VALUE',
		], JSON_THROW_ON_ERROR);

		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(SignatureTextPolicy::KEY)
			->willReturn($this->createResolvedPolicy($consolidatedValue));

		$result = $this->getClass()->getSignatureBackgroundType();

		// Invalid values normalize to 'default'
		$this->assertSame('default', $result);
	}

	public function testIsEnabledReturnsFalseWhenBackgroundTypeIsDeleted(): void {
		$consolidatedValue = json_encode([
			'background_type' => 'deleted',
		], JSON_THROW_ON_ERROR);

		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(SignatureTextPolicy::KEY)
			->willReturn($this->createResolvedPolicy($consolidatedValue));

		$result = $this->getClass()->isEnabled();

		$this->assertFalse($result);
	}

	public function testIsEnabledReturnsTrueWhenBackgroundTypeIsNotDeleted(): void {
		$consolidatedValue = json_encode([
			'background_type' => 'custom',
		], JSON_THROW_ON_ERROR);

		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(SignatureTextPolicy::KEY)
			->willReturn($this->createResolvedPolicy($consolidatedValue));

		$result = $this->getClass()->isEnabled();

		$this->assertTrue($result);
	}
}
