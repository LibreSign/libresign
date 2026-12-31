<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Handler\SignEngine;

use OCA\Libresign\Handler\SignEngine\ISignEngineHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Handler\SignEngine\Pkcs7Handler;
use OCA\Libresign\Handler\SignEngine\SignEngineFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

final class SignEngineFactoryTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private ContainerInterface&MockObject $container;

	protected function setUp(): void {
		parent::setUp();
		$this->container = $this->createMock(ContainerInterface::class);
	}

	private function getInstance(): SignEngineFactory {
		return new SignEngineFactory(
			$this->container,
		);
	}

	#[DataProvider('providerResolve')]
	public function testResolve(string $extension, string $instanceOf): void {
		$handler = $this->createStub($instanceOf);
		$this->container->expects($this->once())
			->method('get')
			->with($instanceOf)
			->willReturn($handler);

		$signEngine = $this->getInstance()->resolve($extension);

		$this->assertSame($handler, $signEngine);
		$this->assertInstanceOf($instanceOf, $signEngine);
		$this->assertInstanceOf(ISignEngineHandler::class, $signEngine);
	}

	public static function providerResolve(): array {
		return [
			['pdf', Pkcs12Handler::class],
			['PDF', Pkcs12Handler::class],
			['Pdf', Pkcs12Handler::class],
			['docx', Pkcs7Handler::class],
			['odt', Pkcs7Handler::class],
			['ODT', Pkcs7Handler::class],
			['jpg', Pkcs7Handler::class],
			['JPG', Pkcs7Handler::class],
			['png', Pkcs7Handler::class],
			['PNG', Pkcs7Handler::class],
			['txt', Pkcs7Handler::class],
			['TXT', Pkcs7Handler::class],
		];
	}
}
