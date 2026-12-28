<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signature;

use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class VisibleSignatureAppearanceTest extends TestCase {
	private const string SIGNATURE_IMAGE = __DIR__ . '/../../../../../img/app-dark.png';

	private SignatureTextService&MockObject $signatureText;
	private SignatureBackgroundService&MockObject $background;
	/** @var array<string, mixed>|null */
	private ?array $renderedContext = null;

	#[\Override]
	protected function setUp(): void {
		$this->signatureText = $this->createMock(SignatureTextService::class);
		$this->signatureText->method('parse')->willReturnCallback(function (string $template, array $context): array {
			$this->renderedContext = $context;
			return ['parsed' => 'Signed by', 'templateFontSize' => 10.0];
		});
		$this->signatureText->method('getTemplateFontSize')->willReturn(10.0);
		$this->signatureText->method('getSignatureFontSize')->willReturn(20.0);
		$this->background = $this->createMock(SignatureBackgroundService::class);
	}

	public function testTheBackgroundIsLeftOutWhenItIsDisabled(): void {
		$this->background->method('isEnabled')->willReturn(false);
		$this->background->expects($this->never())->method('getImagePath');

		self::assertNull($this->appearance(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY)->backgroundImagePath);
	}

	public function testTheBackgroundIsUsedWhenItIsEnabled(): void {
		$this->background->method('isEnabled')->willReturn(true);
		$this->background->method('getImagePath')->willReturn('/background.png');

		self::assertSame('/background.png', $this->appearance(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY)->backgroundImagePath);
	}

	public function testThePositionIsMeasuredFromTheTopOfItsPage(): void {
		$appearance = $this->appearance(
			SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY,
			page: 2,
			context: ['PageDimensions' => [['w' => 600, 'h' => 500], ['w' => 600, 'h' => 800]]],
		);

		self::assertSame([10.0, 730.0, 110.0, 780.0], $appearance->rect);
		self::assertSame(1, $appearance->page);
		self::assertStringContainsString('Signed by', (string)$appearance->xObject?->stream);
	}

	public function testAPageWithoutDimensionsIsRefused(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Missing or invalid PageDimensions for page index 0.');

		$this->appearance(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY, context: ['PageDimensions' => []]);
	}

	/** @return array<string, array{string, string, ?string, ?list<float>}> */
	public static function signatureImages(): array {
		return [
			'left half next to the description' => [SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION, self::SIGNATURE_IMAGE, self::SIGNATURE_IMAGE, [0.0, 0.0, 50.0, 50.0]],
			'whole field without a description' => [SignerElementsService::RENDER_MODE_GRAPHIC_ONLY, self::SIGNATURE_IMAGE, self::SIGNATURE_IMAGE, null],
			'no image given' => [SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION, '', null, null],
			'image not used by the stamp' => [SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY, self::SIGNATURE_IMAGE, null, null],
		];
	}

	/** @param ?list<float> $expectedFrame */
	#[DataProvider('signatureImages')]
	public function testTheDrawnSignatureIsPlacedByTheRenderMode(string $renderMode, string $image, ?string $expectedImage, ?array $expectedFrame): void {
		$appearance = $this->appearance($renderMode, image: $image);

		self::assertSame($expectedImage, $appearance->signatureImagePath);
		self::assertSame($expectedFrame, $appearance->signatureImageFrame);
	}

	public function testTheDescriptionUsesTheWholeWidthWhenItIsAlone(): void {
		self::assertMatchesRegularExpression('/1 0 0 1 2(?:\.0+)? 38(?:\.0+)? Tm/',
			$this->appearance(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY)->xObject->stream);
	}

	public function testTheDescriptionUsesTheRightHalfNextToTheDrawing(): void {
		self::assertMatchesRegularExpression('/1 0 0 1 52(?:\.0+)? 38(?:\.0+)? Tm/',
			$this->appearance(SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION)->xObject->stream);
	}

	public function testTheDrawingAloneHasNoText(): void {
		$xObject = $this->appearance(SignerElementsService::RENDER_MODE_GRAPHIC_ONLY)->xObject;

		self::assertSame('', $xObject->stream);
		self::assertSame([], $xObject->resources);
	}

	public function testTheSignerNameIsCenteredInTheLeftHalf(): void {
		$stream = $this->appearance(SignerElementsService::RENDER_MODE_SIGNAME_AND_DESCRIPTION, context: ['SignerCommonName' => 'Al'], width: 200, height: 80)->xObject->stream;

		self::assertMatchesRegularExpression('~/F1 20(?:\.0+)? Tf~', $stream);
		self::assertMatchesRegularExpression('/1 0 0 1 41\.110* 30(?:\.0+)? Tm/', $stream);
		self::assertMatchesRegularExpression('/1 0 0 1 102(?:\.0+)? /', $stream);
	}

	/** @return array<string, array{array<string, string>, ?string, ?string}> */
	public static function signerNames(): array {
		return [
			'the name of the stamp' => [['SignerCommonName' => 'Test User'], 'Certificate Name', 'Test User'],
			'the fallback name' => [[], 'Certificate Name', 'Certificate Name'],
			'no name' => [[], null, null],
		];
	}

	/** @param array<string, string> $context */
	#[DataProvider('signerNames')]
	public function testTheSignerNameFallsBackToTheGivenOne(array $context, ?string $fallbackName, ?string $expected): void {
		$stream = $this->appearance(SignerElementsService::RENDER_MODE_SIGNAME_AND_DESCRIPTION, context: $context, width: 300, height: 80, fallbackName: $fallbackName)->xObject->stream;

		self::assertStringNotContainsString('() Tj', $stream);
		if ($expected === null) {
			self::assertDoesNotMatchRegularExpression('~/F1 20(?:\.0+)? Tf~', $stream);
			return;
		}
		self::assertStringContainsString('Tj', $stream);
		self::assertMatchesRegularExpression('~/F1 20(?:\.0+)? Tf~', $stream);
		foreach (explode(' ', $expected) as $word) {
			self::assertStringContainsString($word, $stream);
		}
	}

	public function testTheStampDateCanBeFormattedByTheTemplate(): void {
		$this->appearance(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY);

		self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $this->renderedContext['ServerSignatureDate'] ?? ''));
	}

	/** @param array<string, mixed> $context */
	private function appearance(string $renderMode, string $image = '', array $context = [], int $page = 1, int $width = 100, int $height = 50, ?string $fallbackName = null): SignatureAppearanceDto {
		$this->signatureText->method('getRenderMode')->willReturn($renderMode);
		$fileElement = new FileElement();
		$fileElement->setPage($page);
		$fileElement->setLlx(10);
		$fileElement->setLly(20);
		$fileElement->setUrx(10 + $width);
		$fileElement->setUry(20 + $height);
		return (new VisibleSignatureAppearance(
			$this->signatureText,
			new SignatureStampAppearanceBuilder($this->signatureText),
			$this->background,
		))->create($fileElement, $context + ['PageDimensions' => [['w' => 600, 'h' => 800]]], $image, $fallbackName);
	}
}
