<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Handler\SignEngine;

use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\CertificateEngine\IEngineHandler;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\SignEngine\JSignPdf\JSignPdfHandler;
use OCA\Libresign\Handler\SignEngine\PhpNativeHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class Pkcs12HandlerTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private FolderService&MockObject $folderService;

	protected function setUp(): void {
		parent::setUp();
		$this->folderService = $this->createMock(FolderService::class);
	}

	private function getHandler(?CertificateEngineFactory $factory = null, ?IAppConfig $appConfig = null): Pkcs12Handler {
		return new Pkcs12Handler(
			$this->folderService,
			$appConfig ?? $this->createMock(IAppConfig::class),
			$factory ?? $this->createMock(CertificateEngineFactory::class),
			$this->createStub(IL10N::class),
			$this->createStub(FooterHandler::class),
			$this->createStub(LoggerInterface::class),
			$this->createStub(CaIdentifierService::class),
			$this->createStub(DocMdpHandler::class),
			$this->createStub(CrlService::class),
			$this->createStub(PdfSignatureValidationService::class),
		);
	}

	public function testGetPfxOfCurrentSignerRestoresFolderContext(): void {
		$folder = $this->createMock(Folder::class);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn('alice-pfx');
		$folder->method('get')->with('signature.pfx')->willReturn($file);

		$this->folderService->method('getUserId')->willReturn('original-user');
		$this->folderService->method('getFolder')->willReturn($folder);
		$this->folderService
			->expects($this->exactly(2))
			->method('setUserId')
			->willReturnCallback(function (?string $uid): void {
				static $call = 0;
				$expected = ['alice', 'original-user'];
				$this->assertSame($expected[$call++], $uid);
			});

		$this->assertSame('alice-pfx', $this->getHandler()->getPfxOfCurrentSigner('alice'));
	}

	public function testGetPfxOfCurrentSignerPropagatesUnexpectedStorageFailure(): void {
		$folder = $this->createMock(Folder::class);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willThrowException(new GenericFileException());
		$folder->method('get')->with('signature.pfx')->willReturn($file);

		$this->folderService->method('getUserId')->willReturn('original-user');
		$this->folderService->method('getFolder')->willReturn($folder);
		$this->folderService
			->expects($this->exactly(2))
			->method('setUserId');

		$this->expectException(GenericFileException::class);
		$this->getHandler()->getPfxOfCurrentSigner('alice');
	}

	public function testGetPfxOfCurrentSignerDoesNotReuseCertificateFromDifferentUser(): void {
		$aliceFolder = $this->createMock(Folder::class);
		$aliceFile = $this->createMock(File::class);
		$aliceFile->method('getContent')->willReturn('alice-pfx');
		$aliceFolder->method('get')->with('signature.pfx')->willReturn($aliceFile);

		$bobFolder = $this->createMock(Folder::class);
		$bobFile = $this->createMock(File::class);
		$bobFile->method('getContent')->willReturn('bob-pfx');
		$bobFolder->method('get')->with('signature.pfx')->willReturn($bobFile);

		$this->folderService
			->method('getFolder')
			->willReturnOnConsecutiveCalls($aliceFolder, $bobFolder);

		$handler = $this->getHandler();

		$this->assertSame('alice-pfx', $handler->getPfxOfCurrentSigner('alice'));
		$this->assertSame('bob-pfx', $handler->getPfxOfCurrentSigner('bob'));
	}

	/** @param class-string<PhpNativeHandler|JSignPdfHandler> $class */
	#[DataProvider('providePdfSigningEngines')]
	public function testSignForwardsNormalizedCertificateToPdfEngine(string $engineName, string $property, string $class): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($engineName);
		$certificateEngine = $this->createMock(IEngineHandler::class);
		$certificateEngine->expects($this->once())->method('readCertificate')
			->willReturnCallback(static function (string $certificate, string $password, ?string &$normalized = null): array {
				self::assertSame('legacy-pfx', $certificate);
				self::assertSame(' password $\'" ', $password);
				$normalized = 'normalized-pfx';
				return ['subject' => ['CN' => 'Synthetic signer']];
			});
		$factory = $this->createMock(CertificateEngineFactory::class);
		$factory->method('getEngine')->willReturn($certificateEngine);
		/** @var (PhpNativeHandler|JSignPdfHandler)&MockObject $engine */
		$engine = $this->getMockBuilder($class)
			->disableOriginalConstructor()
			->onlyMethods(['getSignedContent'])
			->getMock();
		$engine->expects($this->once())->method('getSignedContent')->willReturnCallback(static function () use ($engine): string {
			self::assertSame('normalized-pfx', $engine->getCertificate());
			self::assertSame(' password $\'" ', $engine->getPassword());
			return 'signed';
		});
		$handler = $this->getHandler($factory, $appConfig);
		(new \ReflectionProperty(Pkcs12Handler::class, $property))->setValue($handler, $engine);
		$handler->setInputFile($this->createMock(File::class))
			->setCertificate('legacy-pfx')
			->setPassword(' password $\'" ');
		$this->assertSame(['subject' => ['CN' => 'Synthetic signer']], $handler->readCertificate());
		$this->assertSame('normalized-pfx', $handler->getCertificate());
		$handler->sign();
	}

	/** @param class-string<PhpNativeHandler|JSignPdfHandler> $class */
	#[DataProvider('providePdfSigningEngines')]
	public function testPdfEngineReadRetainsNormalizedCertificate(string $engineName, string $property, string $class): void {
		$certificateEngine = $this->createMock(IEngineHandler::class);
		$certificateEngine->expects($this->once())->method('readCertificate')
			->willReturnCallback(static function (string $certificate, string $password, ?string &$normalized = null): array {
				self::assertSame('legacy-pfx', $certificate);
				self::assertSame('password', $password);
				$normalized = 'normalized-pfx';
				return ['subject' => ['CN' => 'Synthetic signer']];
			});
		$factory = $this->createMock(CertificateEngineFactory::class);
		$factory->method('getEngine')->willReturn($certificateEngine);
		/** @var (PhpNativeHandler|JSignPdfHandler)&MockObject $engine */
		$engine = $this->getMockBuilder($class)->disableOriginalConstructor()->onlyMethods([])->getMock();
		(new \ReflectionProperty($engine, 'certificateEngineFactory'))->setValue($engine, $factory);
		$engine->setCertificate('legacy-pfx')->setPassword('password');
		$this->assertSame(['subject' => ['CN' => 'Synthetic signer']], $engine->readCertificate());
		$this->assertSame('normalized-pfx', $engine->getCertificate());
	}

	public static function providePdfSigningEngines(): array {
		return [
			'JSignPdf' => ['JSignPdf', 'jSignPdfHandler', JSignPdfHandler::class],
			'PHP native' => ['PhpNative', 'phpNativeHandler', PhpNativeHandler::class],
		];
	}

	public function testSignPassesTheGivenLevelToTheEngine(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('PhpNative');
		$handler = new Pkcs12Handler(
			$this->folderService,
			$appConfig,
			$this->createStub(CertificateEngineFactory::class),
			$this->createStub(IL10N::class),
			$this->createStub(FooterHandler::class),
			$this->createStub(LoggerInterface::class),
			$this->createStub(CaIdentifierService::class),
			$this->createStub(DocMdpHandler::class),
			$this->createStub(CrlService::class),
			$this->createStub(PdfSignatureValidationService::class),
		);
		$engine = $this->getMockBuilder(PhpNativeHandler::class)
			->disableOriginalConstructor()
			->onlyMethods(['getSignedContent'])
			->getMock();
		$engine->method('getSignedContent')->willReturn('signed');
		(new \ReflectionProperty(Pkcs12Handler::class, 'phpNativeHandler'))->setValue($handler, $engine);

		$handler->setInputFile($this->createMock(File::class));
		$handler->setDocMdpLevel(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);
		$handler->sign();

		$this->assertSame(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, $engine->getDocMdpLevel());
	}
}
