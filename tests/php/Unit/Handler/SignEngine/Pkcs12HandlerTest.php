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
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class Pkcs12HandlerTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private FolderService&MockObject $folderService;

	public function setUp(): void {
		parent::setUp();
		$this->folderService = $this->createMock(FolderService::class);
	}

	private function getHandler(): Pkcs12Handler {
		return new Pkcs12Handler(
			$this->folderService,
			$this->createMock(IAppConfig::class),
			$this->createMock(CertificateEngineFactory::class),
			$this->createMock(IL10N::class),
			$this->createMock(FooterHandler::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(CaIdentifierService::class),
			$this->createMock(DocMdpHandler::class),
			$this->createMock(CrlService::class),
			$this->createMock(PdfSignatureValidationService::class),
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

	public function testSignPassesTheGivenLevelToTheEngine(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('PhpNative');
		$handler = new Pkcs12Handler(
			$this->folderService,
			$appConfig,
			$this->createMock(CertificateEngineFactory::class),
			$this->createMock(IL10N::class),
			$this->createMock(FooterHandler::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(CaIdentifierService::class),
			$this->createMock(DocMdpHandler::class),
			$this->createMock(CrlService::class),
			$this->createMock(PdfSignatureValidationService::class),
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

	/**
	 * @return list<bool> isLibreSignRootCA of each certificate of the chain
	 */
	private function chainTrust(bool $libreSignFile, array $externalFingerprints, string $leaf, string $ca): array {
		$engine = $this->createMock(IEngineHandler::class);
		$engine->method('parseCertificate')->willReturnCallback(static fn (string $pem): array => openssl_x509_parse($pem));
		$factory = $this->createMock(CertificateEngineFactory::class);
		$factory->method('getEngine')->willReturn($engine);
		$handler = new Pkcs12Handler(
			$this->folderService,
			$this->createMock(IAppConfig::class),
			$factory,
			$this->createMock(IL10N::class),
			$this->createMock(FooterHandler::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(CaIdentifierService::class),
			$this->createMock(DocMdpHandler::class),
			$this->createMock(CrlService::class),
			$this->createMock(PdfSignatureValidationService::class),
		);
		$handler->setIsLibreSignFile($libreSignFile);
		$handler->setExternalCertificateFingerprints($externalFingerprints);

		$method = new \ReflectionMethod($handler, 'extractCertificateChain');
		$chain = $method->invoke($handler, [$leaf, $ca]);
		return array_values(array_map(static fn (array $cert): bool => $cert['isLibreSignRootCA'], $chain));
	}

	/**
	 * @return array{0: string, 1: string} leaf and CA certificates in PEM
	 */
	private static function certificates(): array {
		$caKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$caCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Other CA'], $caKey, ['digest_alg' => 'sha256']), null, $caKey, 1, ['digest_alg' => 'sha256'], 1);
		$leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$leafCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Seal'], $leafKey, ['digest_alg' => 'sha256']), $caCert, $caKey, 1, ['digest_alg' => 'sha256'], 2);
		openssl_x509_export($leafCert, $leaf);
		openssl_x509_export($caCert, $ca);
		return [$leaf, $ca];
	}

	public function testEveryChainOfALibreSignFileIsMarkedAsLibreSign(): void {
		[$leaf, $ca] = self::certificates();

		$this->assertSame([true, true], $this->chainTrust(true, [], $leaf, $ca));
	}

	public function testAnExternalSealCertificateIsNotMarkedAsLibreSignInALibreSignFile(): void {
		[$leaf, $ca] = self::certificates();
		$fingerprint = (string)openssl_x509_fingerprint($leaf, 'sha256');

		$this->assertSame([false, false], $this->chainTrust(true, [strtoupper($fingerprint)], $leaf, $ca));
	}

	public function testOtherChainsOfALibreSignFileKeepTheirTrustWhenASealIsListed(): void {
		[$leaf, $ca] = self::certificates();

		$this->assertSame([true, true], $this->chainTrust(true, [str_repeat('a', 64)], $leaf, $ca));
	}
}
