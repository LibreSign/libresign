<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\CredentialEligibility;
use OCA\Libresign\Tests\Unit\TestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;

final class CredentialEligibilityTest extends TestCase {
	private int $now;
	private CredentialEligibility $eligibility;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->now = time();
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(fn (): int => $this->now);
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
		$this->now += 3 * 86400;

		$this->expectException(\DomainException::class);
		$this->eligibility->describe($remote);
	}

	public function testCertificateNotValidYetIsNotEligible(): void {
		$remote = self::remote(self::certificate('rsa', 'Future Signer', 'digitalSignature'));
		$this->now -= 86400;

		$this->expectException(\DomainException::class);
		$this->eligibility->describe($remote);
	}

	public function testCertificateRestrictedToEncryptionIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote(self::certificate('rsa', 'Encryption Only', 'keyEncipherment')));
	}

	public function testInvalidCertificateIsNotEligible(): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->describe(self::remote("-----BEGIN CERTIFICATE-----\nbm90IGEgY2VydGlmaWNhdGU=\n-----END CERTIFICATE-----\n"));
	}

	public function testControlCharactersInTheSubjectAreNotEchoed(): void {
		$description = $this->eligibility->describe(self::remote(self::certificate('rsa', "Signer\x07Bell", 'digitalSignature')));

		self::assertSame('', $description['subject']);
	}

	/** @return array<string, array{string, SignatureAlgorithm, SignatureEncoding}> */
	public static function compatiblePayloads(): array {
		return [
			'rsa' => ['rsa', SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1],
			'ec' => ['ec', SignatureAlgorithm::Ecdsa, SignatureEncoding::EcdsaDer],
		];
	}

	#[DataProvider('compatiblePayloads')]
	public function testAcceptsThePreparedOperationOfTheCertificateKey(string $keyType, SignatureAlgorithm $algorithm, SignatureEncoding $encoding): void {
		$this->eligibility->assertCompatible(self::remote(self::certificate($keyType, 'Signer', 'digitalSignature')), self::payload($algorithm, $encoding));

		$this->addToAssertionCount(1);
	}

	/** @return array<string, array{string, SignatureAlgorithm, SignatureEncoding}> */
	public static function mismatchedPayloads(): array {
		return [
			'ecdsa for an rsa key' => ['rsa', SignatureAlgorithm::Ecdsa, SignatureEncoding::EcdsaDer],
			'rsa for an ec key' => ['ec', SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1],
			'ecdsa encoding for rsa' => ['rsa', SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::EcdsaDer],
			'rsa encoding for ecdsa' => ['ec', SignatureAlgorithm::Ecdsa, SignatureEncoding::RsaPkcs1],
			'ecdsa algorithm with rsa encoding' => ['rsa', SignatureAlgorithm::Ecdsa, SignatureEncoding::RsaPkcs1],
			'rsa algorithm with ecdsa encoding' => ['ec', SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::EcdsaDer],
		];
	}

	#[DataProvider('mismatchedPayloads')]
	public function testRejectsAPreparedOperationTheKeyCannotProduce(string $keyType, SignatureAlgorithm $algorithm, SignatureEncoding $encoding): void {
		$this->expectException(\DomainException::class);
		$this->eligibility->assertCompatible(self::remote(self::certificate($keyType, 'Signer', 'digitalSignature')), self::payload($algorithm, $encoding));
	}

	private static function payload(SignatureAlgorithm $algorithm, SignatureEncoding $encoding): ExternalSigningPayload {
		return new ExternalSigningPayload(base64_encode(str_repeat("\x01", 32)), SigningInputType::Digest, HashAlgorithm::Sha256, $algorithm, $encoding);
	}

	private static function remote(string $pem): RemoteCertificate {
		return new RemoteCertificate('credential', new SigningCertificateDto($pem));
	}

	private static function certificate(string $keyType, string $commonName, string $keyUsage): string {
		$key = openssl_pkey_new($keyType === 'ec'
			? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
			: ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::assertNotFalse($key);
		$configuration = tempnam(sys_get_temp_dir(), 'remote-credential-');
		self::assertIsString($configuration);
		try {
			file_put_contents($configuration, "[req]\ndistinguished_name = dn\n[dn]\n[signer]\nbasicConstraints = critical,CA:FALSE\nkeyUsage = critical,{$keyUsage}\n");
			$request = openssl_csr_new(['commonName' => $commonName], $key, ['config' => $configuration]);
			self::assertNotFalse($request);
			$certificate = openssl_csr_sign($request, null, $key, 1, ['config' => $configuration, 'x509_extensions' => 'signer', 'digest_alg' => 'sha256']);
			self::assertNotFalse($certificate);
			self::assertTrue(openssl_x509_export($certificate, $pem));
			return $pem;
		} finally {
			unlink($configuration);
		}
	}
}
