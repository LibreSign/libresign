<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod;

use OCA\Libresign\Enum\CrlValidationStatus;
use OCA\Libresign\Exception\InvalidPasswordException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\Password;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureExtractor;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class PasswordTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IdentifyService&MockObject $identifyService;
	private Pkcs12Handler&MockObject $pkcs12Handler;
	private IUserSession&MockObject $userSession;
	private IAppConfig $appConfig;
	private FolderService&MockObject $folderService;
	private CertificateEngineFactory&Stub $certificateEngineFactory;
	private IL10N $l10n;
	private FooterHandler&Stub $footerHandler;
	private LoggerInterface&MockObject $logger;
	private CaIdentifierService&Stub $caIdentifierService;
	private DocMdpHandler&Stub $docMdpHandler;
	private CrlService&Stub $crlService;
	private PdfSignatureValidationService&Stub $pdfSignatureValidationService;
	private PdfSignatureExtractor $pdfSignatureExtractor;

	#[\Override]
	public function setUp(): void {
		$this->identifyService = $this->createMock(IdentifyService::class);
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->folderService = $this->createMock(FolderService::class);
		$this->certificateEngineFactory = $this->createStub(CertificateEngineFactory::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
		$this->footerHandler = $this->createStub(FooterHandler::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('signer');
		$this->userSession->method('getUser')->willReturn($user);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->identifyService->method('getL10n')->willReturn($this->l10n);
		$this->identifyService->method('getLogger')->willReturn($this->logger);
		$this->caIdentifierService = $this->createStub(CaIdentifierService::class);
		$this->docMdpHandler = $this->createStub(DocMdpHandler::class);
		$this->crlService = $this->createStub(CrlService::class);
		$this->pdfSignatureValidationService = $this->createStub(PdfSignatureValidationService::class);
		$this->pdfSignatureExtractor = new PdfSignatureExtractor();
		$this->pkcs12Handler = $this->getPkcs12Instance();
	}

	private function getClass(): Password {
		return new Password(
			$this->identifyService,
			$this->pkcs12Handler,
			$this->userSession,
		);
	}

	/**
	 * @return Pkcs12Handler&MockObject
	 */
	private function getPkcs12Instance(array $methods = []): Pkcs12Handler&MockObject {
		return $this->getMockBuilder(Pkcs12Handler::class)
			->setConstructorArgs([
				$this->folderService,
				$this->appConfig,
				$this->certificateEngineFactory,
				$this->l10n,
				$this->footerHandler,
				$this->logger,
				$this->caIdentifierService,
				$this->docMdpHandler,
				$this->crlService,
				$this->pdfSignatureValidationService,
				$this->pdfSignatureExtractor,
			])
			->onlyMethods($methods)
			->getMock();
	}

	public function testToArrayDoesNotMutateSigningCertificateState(): void {
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getContent')->willReturn('persistent-user-certificate');
		$folder->method('get')->with('signature.pfx')->willReturn($file);
		$this->folderService->method('getFolder')->willReturn($folder);

		$password = $this->getClass();
		$data = $password->toArray();

		$this->assertTrue($data['hasSignatureFile']);
		$this->assertSame('', $this->pkcs12Handler->getCertificate());
	}

	#[DataProvider('providerValidateToIdentify')]
	public function testValidateToIdentify(string $pfx, bool $shouldThrow): void {
		$this->pkcs12Handler = $this->getPkcs12Instance([
			'getPfxOfCurrentSigner',
			'setCertificate',
			'setPassword',
			'readCertificate',
		]);
		$this->pkcs12Handler->method('getPfxOfCurrentSigner')->willReturn($pfx);
		$this->pkcs12Handler->method('setCertificate')->willReturnSelf();
		$this->pkcs12Handler->method('setPassword')->willReturnSelf();
		$this->pkcs12Handler->method('readCertificate')->willReturn([]);

		$password = $this->getClass();
		$password->setCodeSentByUser('senha');

		if ($shouldThrow) {
			$this->expectException(LibresignException::class);
			$password->validateToIdentify();
		} else {
			$password->validateToIdentify();
			$this->expectNotToPerformAssertions();
		}
	}

	public function testValidateToIdentifyRejectsInvalidCertificatePassword(): void {
		$this->pkcs12Handler = $this->getPkcs12Instance([
			'getPfxOfCurrentSigner',
			'setCertificate',
			'setPassword',
			'readCertificate',
		]);
		$this->pkcs12Handler->method('getPfxOfCurrentSigner')->willReturn('mock-pfx');
		$this->pkcs12Handler->method('setCertificate')->willReturnSelf();
		$this->pkcs12Handler->method('setPassword')->willReturnSelf();
		$this->pkcs12Handler->method('readCertificate')->willThrowException(new InvalidPasswordException());

		$password = $this->getClass();
		$password->setCodeSentByUser('wrong-password');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid password');
		$password->validateToIdentify();
	}

	public static function providerValidateToIdentify(): array {
		return [
			'valid pfx' => ['mock-pfx', false],
			'empty pfx' => ['', true],
		];
	}

	#[DataProvider('providerValidateToSignWithError')]
	public function testValidateToSignWithError(bool $throwsException, string $pfx): void {
		$this->pkcs12Handler = $this->getPkcs12Instance(['getPfxOfCurrentSigner', 'setCertificate', 'setPassword', 'readCertificate']);
		$this->pkcs12Handler->method('getPfxOfCurrentSigner')->willReturn($pfx);
		$this->pkcs12Handler->method('setCertificate')->willReturnSelf();
		$this->pkcs12Handler->method('setPassword')->willReturnSelf();
		if ($pfx !== '') {
			$this->pkcs12Handler->method('readCertificate')->willThrowException(new InvalidPasswordException());
		}
		if ($throwsException) {
			$this->expectException(LibresignException::class);
		} else {
			$this->expectNotToPerformAssertions();
		}

		$password = $this->getClass();
		$password->setCodeSentByUser('senha');
		$password->validateToSign();
	}

	public static function providerValidateToSignWithError(): array {
		return [
			'Invalid certificate' => [true, ''],
			'throws InvalidPasswordException' => [true, 'mock-pfx'],
		];
	}

	#[DataProvider('providerValidateToSignWithCertificateData')]
	public function testValidateToSignWithCertificateData(
		array $certificateData,
		bool $shouldThrow,
		?int $expectedCode = null,
		?string $expectedMessage = null,
	): void {
		$this->pkcs12Handler = $this->getPkcs12Instance(['getPfxOfCurrentSigner', 'setCertificate', 'setPassword', 'readCertificate']);
		$this->pkcs12Handler->method('getPfxOfCurrentSigner')->willReturn('mock-pfx');
		$this->pkcs12Handler->method('setCertificate')->willReturnSelf();
		$this->pkcs12Handler->method('setPassword')->willReturnSelf();
		$this->pkcs12Handler->method('readCertificate')->willReturn($certificateData);

		$this->identifyService->method('getL10n')->willReturn($this->l10n);
		$this->identifyService->method('getLogger')->willReturn($this->logger);

		$password = $this->getClass();
		$password->setCodeSentByUser('senha');

		if ($shouldThrow) {
			$this->expectException(LibresignException::class);
			if ($expectedCode !== null) {
				$this->expectExceptionCode($expectedCode);
			}
			if ($expectedMessage !== null) {
				$this->expectExceptionMessage($expectedMessage);
			}
		}

		$password->validateToSign();

		if (!$shouldThrow) {
			$this->expectNotToPerformAssertions();
		}
	}

	public static function providerValidateToSignWithCertificateData(): array {
		$futureTimestamp = (new \DateTime('+50 years'))->getTimestamp();
		$pastTimestamp = (new \DateTime('-50 years'))->getTimestamp();

		return [
			'valid certificate - no expiration data' => [
				'certificateData' => [],
				'shouldThrow' => false,
			],
			'valid certificate - future expiration' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
				],
				'shouldThrow' => false,
			],
			'expired certificate' => [
				'certificateData' => [
					'validTo_time_t' => $pastTimestamp,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is string' => [
				'certificateData' => [
					'validTo_time_t' => '1234567890',
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is null' => [
				'certificateData' => [
					'validTo_time_t' => null,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is float' => [
				'certificateData' => [
					'validTo_time_t' => 1234567890.5,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is boolean true' => [
				'certificateData' => [
					'validTo_time_t' => true,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is boolean false' => [
				'certificateData' => [
					'validTo_time_t' => false,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - validTo_time_t is array' => [
				'certificateData' => [
					'validTo_time_t' => ['timestamp' => 1234567890],
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'revoked certificate' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::REVOKED,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'valid certificate with crl validation' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::VALID,
				],
				'shouldThrow' => false,
			],
			'disabled crl validation - admin disabled external check' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::DISABLED,
				],
				'shouldThrow' => false,
			],
			'invalid certificate - legacy crl distribution point' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::LEGACY_DISTRIBUTION_POINT,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
				'expectedMessage' => 'This signing certificate uses an outdated revocation URL. Regenerate your signing certificate before signing.',
			],
			'invalid certificate - crl urls_inaccessible' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::URLS_INACCESSIBLE,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - crl validation_failed' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::VALIDATION_FAILED,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - crl validation_error' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::VALIDATION_ERROR,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - crl no_urls' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::NO_URLS,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'invalid certificate - crl missing' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::MISSING,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'revoked and expired certificate' => [
				'certificateData' => [
					'validTo_time_t' => $pastTimestamp,
					'crl_validation' => CrlValidationStatus::REVOKED,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'crl missing - but validation enabled (default) still blocks' => [
				'certificateData' => [
					'validTo_time_t' => $futureTimestamp,
					'crl_validation' => CrlValidationStatus::MISSING,
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
			'valid certificate - old date but valid (1970s timestamp)' => [
				'certificateData' => [
					'validTo_time_t' => 31536000, // 1971-01-01
				],
				'shouldThrow' => true,
				'expectedCode' => 422,
			],
		];
	}
}
