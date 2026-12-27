<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Service;

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\Libresign\Service\SignatureBackgroundService;
use OCP\Files\IAppData;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SignatureBackgroundServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignatureBackgroundService $service;
	private IAppConfig $appConfig;
	private IAppData&MockObject $appData;
	private IConfig&MockObject $config;
	private ITempManager&MockObject $tempManager;

	public function setUp(): void {
		$this->appData = $this->createMock(IAppData::class);
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->config = $this->createMock(IConfig::class);
		$this->tempManager = $this->createMock(ITempManager::class);
	}

	private function getClass(): SignatureBackgroundService {
		$this->service = new SignatureBackgroundService(
			$this->appData,
			$this->appConfig,
			$this->config,
			$this->tempManager,
		);
		return $this->service;
	}

	#[DataProvider('providerOptimizeImageOpacity')]
	public function testOptimizeImageOpacity(string $format, string $color, int $size, float $opacity, float $expectedAlpha): void {
		$image = new \Imagick();
		$image->readImageBlob($this->optimizeImage($this->createImage($format, $color, $size), $opacity));

		$alpha = $image->getImagePixelColor(5, 5)->getColorValue(\Imagick::COLOR_ALPHA);
		$this->assertEqualsWithDelta($expectedAlpha, $alpha, 0.01);
	}

	public static function providerOptimizeImageOpacity(): array {
		return [
			'opaque png that fits' => ['png', 'red', 10, 1, 1],
			'opaque png that fits with opacity' => ['png', 'red', 10, 0.5, 0.5],
			'opaque png to resize' => ['png', 'red', 2000, 1, 1],
			'opaque png to resize with opacity' => ['png', 'red', 2000, 0.5, 0.5],
			'opaque jpeg' => ['jpeg', 'red', 10, 1, 1],
			'translucent png that fits' => ['png', 'rgba(255, 0, 0, 0.8)', 10, 0.5, 0.4],
			'translucent png to resize' => ['png', 'rgba(255, 0, 0, 0.8)', 2000, 1, 0.8],
		];
	}

	private function createImage(string $format, string $color, int $size): string {
		$image = new \Imagick();
		$image->newImage($size, $size, $color);
		$image->setImageFormat($format);
		return $image->getImageBlob();
	}

	private function optimizeImage(string $content, float $opacity): string {
		return self::invokePrivate($this->getClass(), 'optmizeImage', [$content, $opacity]);
	}

	#[DataProvider('providerScaleDimensions')]
	public function testScaleDimensions(
		int $inputWidth,
		int $inputHeight,
		float $configWidth,
		float $configHeight,
		int $expectedWidth,
		int $expectedHeight,
	): void {
		$this->appConfig->setValueFloat('libresign', 'signature_width', $configWidth);
		$this->appConfig->setValueFloat('libresign', 'signature_height', $configHeight);
		$class = $this->getClass();
		$result = self::invokePrivate($class, 'scaleDimensions', [$inputWidth, $inputHeight]);
		$this->assertSame(
			['width' => $expectedWidth, 'height' => $expectedHeight],
			$result
		);
	}

	public static function providerScaleDimensions(): array {
		return [
			'under limit => return equals'
				=> [100, 50, 200, 100, 100, 50],
			'between upscale limit => return equals'
				=> [500, 200, 200, 100, 500, 200],
			'height over upscale limit => reduce to scale limit'
				=> [800, 600, 200, 100, 400, 300],
			'width and height over upscale limit => reduce to scale limit'
				=> [2000, 1600, 200, 100, 375, 300],
			'every return integer'
				=> [2000, 1600, 200.7, 100.5, 376, 301],
		];
	}

	#[DataProvider('providerIsEnabled')]
	public function testIsEnabled(?string $backgroundType, bool $expected): void {
		if ($backgroundType !== null) {
			$this->appConfig->setValueString('libresign', 'signature_background_type', $backgroundType);
		}

		$this->assertSame($expected, $this->getClass()->isEnabled());
	}

	/**
	 * @return array<string, array{?string, bool}>
	 */
	public static function providerIsEnabled(): array {
		return [
			'default background is enabled' => ['default', true],
			'custom background is enabled' => ['custom', true],
			'deleted background is disabled' => ['deleted', false],
			'unknown value remains enabled' => ['whatever', true],
			'missing configuration uses default background' => [null, true],
		];
	}
}
