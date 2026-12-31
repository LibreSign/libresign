<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Handler\SignEngine;

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\SignEngine\PhpNativeHandler;
use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Signature\TimestampOptionsFactory;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Tests\Fixtures\PdfGenerator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificationLevel;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class PhpNativeHandlerTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IAppConfig $appConfig;
	private DocMdpConfigService&MockObject $docMdpConfigService;
	private CertificateEngineFactory&MockObject $certificateEngineFactory;
	private PolicyService&MockObject $policyService;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->docMdpConfigService = $this->createMock(DocMdpConfigService::class);
		$this->certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService
			->method('resolve')
			->willReturnCallback(function (string|\BackedEnum $policyKey): ResolvedPolicy {
				$key = $policyKey instanceof \BackedEnum ? (string)$policyKey->value : $policyKey;
				$value = match ($key) {
					TsaPolicy::KEY => $this->appConfig->getValueString(Application::APP_ID, TsaPolicy::SYSTEM_APP_CONFIG_KEY, ''),
					default => null,
				};

				return (new ResolvedPolicy())
					->setPolicyKey($key)
					->setEffectiveValue($value);
			});
	}

	#[DataProvider('providerHasExistingSignatures')]
	public function testHasExistingSignatures(string $pdfContent, bool $expected): void {
		$handler = $this->getHandler();
		$actual = $this->callPrivateMethod($handler, 'hasExistingSignatures', $pdfContent);
		$this->assertSame($expected, $actual);
	}

	public static function providerHasExistingSignatures(): array {
		return [
			'ByteRange marker signals existing signature' => ['/ByteRange [0 0 0 0]', true],
			'/Type /Sig signals existing signature' => ['/Type /Sig ', true],
			'/DocMDP signals existing signature' => ['/DocMDP ', true],
			'/Perms signals existing signature' => ['/Perms ', true],
			'plain PDF content has no signature' => ['%PDF-1.4 startxref 0 %%EOF', false],
			'unreferenced signature dictionary is not an existing signature' => [PdfGenerator::createPdfWithStandaloneDocMdpSignature(1), false],
			'certification the document uses is an existing signature' => [PdfGenerator::createPdfWithStandaloneDocMdpSignature(1, '/Perms << /DocMDP 5 0 R >>'), true],
		];
	}

	#[DataProvider('providerResolveCertificationLevel')]
	public function testResolveCertificationLevel(
		bool $docMdpEnabled,
		string $pdfContent,
		bool $expectNull,
	): void {
		$this->docMdpConfigService->method('isEnabled')->willReturn($docMdpEnabled);
		if ($docMdpEnabled) {
			$this->docMdpConfigService->method('getLevel')
				->willReturn(DocMdpLevel::CERTIFIED_FORM_FILLING);
		}

		$handler = $this->getHandler();

		$result = $this->callPrivateMethod($handler, 'resolveCertificationLevel', $pdfContent);

		if ($expectNull) {
			$this->assertNull($result);
		} else {
			$this->assertInstanceOf(CertificationLevel::class, $result);
		}
	}

	public static function providerResolveCertificationLevel(): array {
		return [
			'DocMDP disabled always returns null' => [
				false, '%PDF-1.4 startxref 0 %%EOF', true,
			],
			'DocMDP enabled, clean PDF certifies the first signature' => [
				true, '%PDF-1.4 startxref 0 %%EOF', false,
			],
			'DocMDP enabled, PDF already signed skips certification' => [
				true, '/ByteRange [0 0 0 0]', true,
			],
			'DocMDP enabled, PDF already certified skips certification' => [
				true, '/Perms << /DocMDP 5 0 R >>', true,
			],
			'DocMDP enabled, unreferenced signature dictionary still certifies' => [
				true, PdfGenerator::createPdfWithStandaloneDocMdpSignature(1), false,
			],
		];
	}

	#[DataProvider('providerTheGivenLevelWinsOverTheCurrentLevel')]
	public function testTheGivenLevelWinsOverTheCurrentLevel(?DocMdpLevel $givenLevel, DocMdpLevel $currentLevel, ?CertificationLevel $expected): void {
		$this->docMdpConfigService->method('isEnabled')->willReturn($currentLevel->isCertifying());
		$this->docMdpConfigService->method('getLevel')->willReturn($currentLevel);

		$handler = $this->getHandler();
		$handler->setDocMdpLevel($givenLevel);

		$this->assertSame($expected, $this->callPrivateMethod($handler, 'resolveCertificationLevel', '%PDF-1.4 startxref 0 %%EOF'));
	}

	public static function providerTheGivenLevelWinsOverTheCurrentLevel(): array {
		return [
			'another certifying level' => [DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS, DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, CertificationLevel::FormFillSignaturesAndAnnotations],
			'not certified while the current level certifies' => [DocMdpLevel::NOT_CERTIFIED, DocMdpLevel::CERTIFIED_FORM_FILLING, null],
			'certified while the current level does not' => [DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, DocMdpLevel::NOT_CERTIFIED, CertificationLevel::NoChangesAllowed],
			'no level given falls back to the current level' => [null, DocMdpLevel::CERTIFIED_FORM_FILLING, CertificationLevel::FormFillAndSignatures],
		];
	}

	private function getHandler(): PhpNativeHandler {
		$signatureTextService = $this->createMock(SignatureTextService::class);
		return new PhpNativeHandler(
			new CertificationLevelResolver($this->docMdpConfigService),
			new VisibleSignatureAppearance(
				$signatureTextService,
				new SignatureStampAppearanceBuilder($signatureTextService),
				$this->createMock(SignatureBackgroundService::class),
			),
			new TimestampOptionsFactory($this->policyService, $this->appConfig),
			$this->policyService,
			$this->certificateEngineFactory,
		);
	}

	private function callPrivateMethod(object $instance, string $methodName, mixed ...$args): mixed {
		$method = new \ReflectionMethod($instance, $methodName);
		return $method->invoke($instance, ...$args);
	}
}
