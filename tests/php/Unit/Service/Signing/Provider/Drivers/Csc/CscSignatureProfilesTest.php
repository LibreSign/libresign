<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\HttpClientInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\ValueObject\HttpResponse;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Remote\Csc\CscCertificateDiscovery;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Presentation\Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CscSignatureProfilesTest extends TestCase {
	private const string CREDENTIAL = 'synthetic-profile-key';

	#[DataProvider('profiles')]
	public function testTheCscSignatureCompletesAValidPdfInEverySupportedProfile(bool $padesBaselineB): void {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
		$certificateRequest = openssl_csr_new(['commonName' => 'CSC profile signer'], $key);
		self::assertNotFalse($certificateRequest);
		$certificate = openssl_csr_sign($certificateRequest, null, $key, 1, ['digest_alg' => 'sha256']);
		self::assertNotFalse($certificate);
		self::assertTrue(openssl_x509_export($certificate, $certificatePem));
		$adapter = CscIntegration::forSyntheticLab(self::cscService($certificatePem, $key), 'http://127.0.0.1', (string)openssl_x509_fingerprint($certificatePem, 'sha256'));
		$credentials = $adapter->certificates(self::CREDENTIAL);
		self::assertCount(1, $credentials);
		$pdf = file_get_contents(dirname(__DIR__, 6) . '/fixtures/pdfs/small_valid.pdf');
		self::assertIsString($pdf);
		$builder = Signer::externalSigner()
			->withPdfContent($pdf)
			->withCertificate($credentials[0]->certificate->certificatePem, $credentials[0]->certificate->chainPem)
			->withoutDefaultAppearance();
		if ($padesBaselineB) {
			$builder->withPadesBaselineB();
		}
		$prepared = $builder->prepare();

		$signed = $builder->complete($prepared->state, $adapter->sign($prepared->payload, $credentials[0])->bytes);

		$validation = Signer::validation()->withPdfContent($signed)->disableTrustChainValidation()->validate();
		self::assertTrue($validation->allValid);
		self::assertCount(1, $validation->entries);
		self::assertTrue($validation->entries[0]->cryptoValid);
		self::assertTrue($validation->entries[0]->byteRangeValid);
		self::assertSame($padesBaselineB, str_contains($signed, '/ETSI.CAdES.detached'));
	}

	public static function profiles(): array {
		return ['PDF Basic' => [false], 'PAdES B-B' => [true]];
	}

	private static function cscService(string $certificatePem, \OpenSSLAsymmetricKey $key): HttpClientInterface {
		return new class($certificatePem, $key) implements HttpClientInterface {
			public function __construct(
				private string $certificatePem,
				private \OpenSSLAsymmetricKey $key,
			) {
			}

			public function request(string $method, string $url, array $headers = [], string $body = '', int $timeoutSeconds = 10, bool $followRedirects = false): HttpResponse {
				$operation = substr((string)parse_url($url, PHP_URL_PATH), strlen('/csc/v1/'));
				$request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
				$response = match ($operation) {
					'info' => ['specs' => '1.0.4.0'],
					'credentials/info' => [
						'key' => ['status' => 'enabled', 'algo' => [CscCertificateDiscovery::SHA256_RSA_OID]],
						'cert' => ['certificates' => [base64_encode((string)base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $this->certificatePem), true))]],
					],
					'credentials/authorize' => ['SAD' => 'profile-operation'],
					'signatures/signHash' => $this->signHash($request),
					default => throw new \LogicException('Unexpected CSC operation ' . $operation),
				};
				return new HttpResponse(200, json_encode($response, JSON_THROW_ON_ERROR));
			}

			/** @param array<string, mixed> $request */
			private function signHash(array $request): array {
				$digest = base64_decode($request['hash'][0], true);
				TestCase::assertIsString($digest);
				TestCase::assertTrue(openssl_private_encrypt(hex2bin('3031300d060960864801650304020105000420') . $digest,
					$signature, $this->key, OPENSSL_PKCS1_PADDING));
				return ['signatures' => [base64_encode($signature)]];
			}
		};
	}
}
