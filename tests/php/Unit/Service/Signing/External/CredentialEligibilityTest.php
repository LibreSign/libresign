<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\CredentialEligibility;
use OCA\Libresign\Tests\Unit\TestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;

final class CredentialEligibilityTest extends TestCase {
	use SyntheticCertificates;

	private int $clockOffset = 0;
	private CredentialEligibility $eligibility;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(fn (): int => time() + $this->clockOffset);
		$this->eligibility = new CredentialEligibility($clock);
	}

	public function testDescribesOnlyPublicCertificateInformation(): void {
		$pem = self::certificate('rsa', 'Remote Signer', 'digitalSignature');

		$description = $this->eligibility->describe(new RemoteCertificate('credential-a', new SigningCertificateDto($pem)));

		self::assertSame('credential-a', $description['id']);
		self::assertSame(strtolower((string)openssl_x509_fingerprint($pem, 'sha256')), $description['certificateSha256']);
		self::assertSame('Remote Signer', $description['subject']);
		self::assertSame('rsa', $description['keyType']);
		self::assertSame(gmdate('Y-m-d\TH:i:s\Z', openssl_x509_parse($pem)['validTo_time_t']), $description['validTo']);
		self::assertSame(['id', 'certificateSha256', 'subject', 'keyType', 'validTo'], array_keys($description));
	}

	public function testEllipticCurveCertificateIsDescribedAsEc(): void {
		$description = $this->eligibility->describe(self::remote(self::certificate('ec', 'Curve Signer', 'nonRepudiation')));

		self::assertSame('ec', $description['keyType']);
	}

	public function testExpiredCertificateIsNotEligible(): void {
		$remote = self::remote(self::certificate('rsa', 'Expiring Signer', 'digitalSignature'));
		$this->clockOffset = 3 * 86400;

		$this->expectException(\DomainException::class);
		$this->eligibility->describe($remote);
	}

	public function testCertificateNotValidYetIsNotEligible(): void {
		$remote = self::remote(self::certificate('rsa', 'Future Signer', 'digitalSignature'));
		$this->clockOffset = -86400;

		$this->expectException(\DomainException::class);
		$this->eligibility->describe($remote);
	}

	public function testCertificateRestrictedToEncryptionIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote(self::certificate('rsa', 'Encryption Only', 'keyEncipherment')));
	}

	public function testRsaKeyShorterThan2048BitsIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote(self::certificate('rsa', 'Short Key Signer', 'digitalSignature', rsaBits: 1024)));
	}

	public function testCertificateAuthorityIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote(self::certificate('rsa', 'Issuing Authority', 'digitalSignature,keyCertSign', 'critical,CA:TRUE')));
	}

	/** @return array<string, array{string}> */
	public static function extendedUsagesWithoutDocumentSigning(): array {
		return [
			'server authentication only' => ['serverAuth'],
			'client and server authentication' => ['serverAuth,clientAuth'],
			'time stamping only' => ['critical,timeStamping'],
		];
	}

	#[DataProvider('extendedUsagesWithoutDocumentSigning')]
	public function testExtendedUsageWithoutDocumentSigningIsNotEligible(string $extendedKeyUsage): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote(self::certificate('rsa', 'Web Server', 'digitalSignature', 'critical,CA:FALSE', $extendedKeyUsage)));
	}

	/** @return array<string, array{string}> */
	public static function extendedUsagesWithDocumentSigning(): array {
		return [
			'email protection' => ['emailProtection'],
			'document signing' => ['1.3.6.1.5.5.7.3.36'],
			'Adobe PDF signing' => ['1.2.840.113583.1.1.5'],
			'Microsoft document signing' => ['1.3.6.1.4.1.311.10.3.12'],
			'any extended usage' => ['anyExtendedKeyUsage'],
			'server authentication with email protection' => ['serverAuth,emailProtection'],
		];
	}

	#[DataProvider('extendedUsagesWithDocumentSigning')]
	public function testExtendedUsageThatAllowsDocumentSigningIsEligible(string $extendedKeyUsage): void {
		$description = $this->eligibility->describe(self::remote(self::certificate('rsa', 'Document Signer', 'digitalSignature', 'critical,CA:FALSE', $extendedKeyUsage)));

		self::assertSame('Document Signer', $description['subject']);
	}

	public function testInvalidCertificateIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote("-----BEGIN CERTIFICATE-----\nbm90IGEgY2VydGlmaWNhdGU=\n-----END CERTIFICATE-----\n"));
	}

	public function testControlCharactersInTheSubjectAreNotEchoed(): void {
		$description = $this->eligibility->describe(self::remote(self::certificate('rsa', "Signer\x07Bell", 'digitalSignature')));

		self::assertSame('', $description['subject']);
	}

	private static function remote(string $pem): RemoteCertificate {
		return new RemoteCertificate('credential', new SigningCertificateDto($pem));
	}
}
