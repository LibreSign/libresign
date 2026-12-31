<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\HttpClientInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\ValueObject\HttpResponse;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Remote\Csc\CscCertificateDiscovery;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CscIntegrationTest extends TestCase {
	#[DataProvider('unsafeUrls')]
	public function testRejectsUnsafeEndpoint(string $url): void {
		$this->expectException(\InvalidArgumentException::class);
		CscIntegration::fromConfiguredSyntheticLab($this->createMock(IClientService::class), $this->pinnedConfig('https://csc.example.org', str_repeat('a', 64)), new NullLogger(), ['baseUrl' => $url]);
	}

	public static function unsafeUrls(): array {
		return [
			'HTTP' => ['http://sign.example.org'],
			'loopback' => ['https://127.0.0.1'],
			'private IP' => ['https://10.0.0.1'],
			'IPv6' => ['https://[::1]'],
			'local hostname' => ['https://sign.local'],
			'internal hostname' => ['https://sign.internal'],
			'userinfo' => ['https://user:secret@sign.example.org'],
			'query' => ['https://sign.example.org/?token=secret'],
			'fragment' => ['https://sign.example.org/#token'],
			'encoded path' => ['https://sign.example.org/%2e%2e'],
			'traversal' => ['https://sign.example.org/a/../b'],
			'backslash' => ['https://sign.example.org\@127.0.0.1'],
			'CSC API suffix' => ['https://sign.example.org/csc/v1'],
			'CSC API suffix with trailing slash' => ['https://sign.example.org/csc/v1/'],
			'CSC API suffix behind a prefix' => ['https://sign.example.org/api/csc/v1'],
			'CRLF' => ["https://sign.example.org\r\nHost: localhost"],
		];
	}

	public function testRejectsSecretInsidePublicConfiguration(): void {
		$this->expectException(\InvalidArgumentException::class);
		CscIntegration::fromConfiguredSyntheticLab($this->createMock(IClientService::class), $this->pinnedConfig('https://sign.example.org', str_repeat('a', 64)), new NullLogger(), [
			'baseUrl' => 'https://sign.example.org', 'accessToken' => 'must-be-in-secret-store',
		]);
	}

	/** @return array<string, array{string, bool}> */
	public static function unprotectedOutgoingRequests(): array {
		return [
			'local addresses allowed' => ['allow_local_remote_servers', true],
			'DNS pinning disabled' => ['dns_pinning', false],
		];
	}

	#[DataProvider('unprotectedOutgoingRequests')]
	public function testRejectsUnprotectedOutgoingRequests(string $setting, bool $value): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default = false): bool => $key === $setting ? $value : $default,
		);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => match ($key) {
			'libresign_csc_synthetic_lab_url' => 'https://sign.example.org',
			'libresign_csc_synthetic_lab_certificate_sha256' => str_repeat('a', 64),
			default => $default,
		});
		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('CSC requires Nextcloud local-address blocking and DNS pinning.');
		CscIntegration::fromConfiguredSyntheticLab($this->createMock(IClientService::class), $config, new NullLogger(), ['baseUrl' => 'https://sign.example.org']);
	}

	public function testSignsHashBoundSadWithSyntheticRsaCertificate(): void {
		[$pem, $key] = self::syntheticCert();
		$requests = [];
		$transport = self::transport(static function (string $operation, array $data) use ($pem, $key, &$requests): array {
			$requests[] = [$operation, $data];
			return match ($operation) {
				'info' => ['specs' => '1.0.4.0'],
				'credentials/list' => ['credentialIDs' => ['synthetic']],
				'credentials/info' => self::credentialInfo($pem),
				'credentials/authorize' => ['SAD' => 'one-hash-only'],
				'signatures/signHash' => self::signWithPrivateKey($data, $key),
				default => throw new \LogicException('Unexpected operation'),
			};
		});
		$adapter = CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1:15432', self::fingerprint($pem));
		$certificates = $adapter->certificates();
		$this->assertCount(1, $certificates);
		$this->assertSame('synthetic', $certificates[0]->identifier);
		$this->assertSame(openssl_x509_fingerprint($pem, 'sha256'), openssl_x509_fingerprint($certificates[0]->certificate->certificatePem, 'sha256'));
		$payload = self::payload();
		$this->assertNotSame('', $adapter->sign($payload, $certificates[0])->bytes);
		$authorized = array_values(array_filter($requests, static fn (array $request): bool => $request[0] === 'credentials/authorize'));
		$submitted = array_values(array_filter($requests, static fn (array $request): bool => $request[0] === 'signatures/signHash'));
		$this->assertCount(1, $authorized);
		$this->assertCount(1, $submitted);
		$this->assertSame([$payload->inputBase64], $authorized[0][1]['hash']);
		$this->assertSame([$payload->inputBase64], $submitted[0][1]['hash']);
		$this->assertSame('one-hash-only', $submitted[0][1]['SAD']);
		$this->assertSame(CscCertificateDiscovery::SHA256_RSA_OID, $submitted[0][1]['signAlgo']);
	}

	public function testRejectsCertificateSubstitutionBeforeAuthorization(): void {
		[$expected] = self::syntheticCert();
		[$changed] = self::syntheticCert();
		$operations = [];
		$transport = self::transport(static function (string $operation) use ($changed, &$operations): array {
			$operations[] = $operation;
			return match ($operation) {
				'info' => ['specs' => '1.0.4.0'],
				'credentials/info' => self::credentialInfo($changed),
				default => throw new \LogicException('Must not authorize a changed certificate'),
			};
		});
		try {
			CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1', self::fingerprint($expected))->sign(
				self::payload(), new RemoteCertificate('synthetic', new SigningCertificateDto($expected)),
			);
			$this->fail('Expected certificate substitution rejection');
		} catch (ExternalSigningNotSubmittedException $exception) {
			$this->assertInstanceOf(SignerException::class, $exception->getPrevious());
			$this->assertStringContainsString('certificate changed', $exception->getPrevious()->getMessage());
			$this->assertNotContains('credentials/authorize', $operations);
		}
	}

	public function testUnsupportedDigestNeverSubmitsSignature(): void {
		[$pem] = self::syntheticCert();
		$transport = self::transport(static fn (): array => throw new \LogicException('Unexpected HTTP request'));
		$this->expectException(ExternalSigningNotSubmittedException::class);
		CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1', self::fingerprint($pem))->sign(
			self::payload(HashAlgorithm::Sha512), new RemoteCertificate('synthetic', new SigningCertificateDto($pem)),
		);
	}

	public function testRejectedAuthorizationIsReportedAsNotSubmitted(): void {
		[$pem] = self::syntheticCert();
		$operations = [];
		$transport = self::transport(static function (string $operation) use ($pem, &$operations): array|HttpResponse {
			$operations[] = $operation;
			return match ($operation) {
				'info' => ['specs' => '1.0.4.0'],
				'credentials/info' => self::credentialInfo($pem),
				'credentials/authorize' => new HttpResponse(403, '{"error":"access_denied"}'),
				default => throw new \LogicException('Unexpected operation'),
			};
		});
		try {
			CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1', self::fingerprint($pem))->sign(
				self::payload(), new RemoteCertificate('synthetic', new SigningCertificateDto($pem)),
			);
			$this->fail('Expected a rejected authorization');
		} catch (ExternalSigningNotSubmittedException $exception) {
			$this->assertInstanceOf(SignerException::class, $exception->getPrevious());
			$this->assertNotContains('signatures/signHash', $operations);
		}
	}

	public function testSignHashThatWasNeverSentIsReportedAsNotSubmitted(): void {
		[$pem] = self::syntheticCert();
		$transport = self::transport(static fn (string $operation): array => match ($operation) {
			'info' => ['specs' => '1.0.4.0'],
			'credentials/info' => self::credentialInfo($pem),
			'credentials/authorize' => ['SAD' => 'synthetic'],
			'signatures/signHash' => throw new ExternalSigningRequestNotSentException('External signing request was not sent.'),
			default => throw new \LogicException('Unexpected operation'),
		});
		try {
			CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1', self::fingerprint($pem))->sign(
				self::payload(), new RemoteCertificate('synthetic', new SigningCertificateDto($pem)),
			);
			$this->fail('Expected a request that was not sent');
		} catch (ExternalSigningNotSubmittedException $exception) {
			$this->assertInstanceOf(ExternalSigningRequestNotSentException::class, $exception->getPrevious());
		}
	}

	public function testAmbiguousSignHashTimeoutIsReportedAsAnUnknownOutcome(): void {
		[$pem] = self::syntheticCert();
		$attempts = 0;
		$transport = self::transport(static function (string $operation) use ($pem, &$attempts): array|HttpResponse {
			if ($operation === 'signatures/signHash') {
				$attempts++;
				return new HttpResponse(0, '', 'timeout after posting request');
			}
			return match ($operation) {
				'info' => ['specs' => '1.0.4.0'],
				'credentials/info' => self::credentialInfo($pem),
				'credentials/authorize' => ['SAD' => 'synthetic'],
				default => throw new \LogicException('Unexpected operation'),
			};
		});
		$adapter = CscIntegration::forSyntheticLab($transport, 'http://127.0.0.1', self::fingerprint($pem));
		$certificate = new RemoteCertificate('synthetic', new SigningCertificateDto($pem));
		try {
			$adapter->sign(self::payload(), $certificate);
			$this->fail('Expected unknown outcome');
		} catch (RemoteSigningOutcomeUnknownException) {
			$this->assertSame(1, $attempts);
		}
	}

	private function pinnedConfig(string $baseUrl, string $fingerprint): IConfig {
		$config = $this->config();
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => match ($key) {
			'libresign_csc_synthetic_lab_url' => $baseUrl,
			'libresign_csc_synthetic_lab_certificate_sha256' => $fingerprint,
			default => $default,
		});
		return $config;
	}

	public function testConfiguredLaboratoryMustBePinnedByServerOperator(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\DomainException::class);
		CscIntegration::fromConfiguredSyntheticLab($service, $this->config(), new NullLogger(),
			['baseUrl' => 'https://csc.example.org']);
	}

	public function testConfiguredLaboratoryRejectsEndpointSubstitution(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\DomainException::class);
		CscIntegration::fromConfiguredSyntheticLab($service,
			$this->pinnedConfig('https://csc.example.org', str_repeat('a', 64)), new NullLogger(),
			['baseUrl' => 'https://evil.example.org']);
	}

	public function testConfiguredLaboratoryRejectsInvalidCertificatePin(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\DomainException::class);
		CscIntegration::fromConfiguredSyntheticLab($service,
			$this->pinnedConfig('https://csc.example.org', 'invalid'), new NullLogger(),
			['baseUrl' => 'https://csc.example.org']);
	}

	public static function pinFormats(): array {
		return [
			'lowercase hexadecimal' => [static fn (string $fingerprint): string => $fingerprint],
			'openssl command output' => [static fn (string $fingerprint): string => implode(':', str_split(strtoupper($fingerprint), 2))],
		];
	}

	#[DataProvider('pinFormats')]
	public function testConfiguredLabAllowsOnlyPinnedCertificateAndUsesTokenlessSsrfSafeTransport(\Closure $formatPin): void {
		[$pem, $key] = self::syntheticCert();
		[$other] = self::syntheticCert();
		$allowedHash = openssl_x509_fingerprint($pem, 'sha256');
		$this->assertIsString($allowedHash);
		$client = $this->createMock(IClient::class);
		$requests = [];
		$client->method('post')->willReturnCallback(function (string $url, array $options) use ($pem, $other, $key, &$requests): IResponse {
			$this->assertArrayNotHasKey('Authorization', $options['headers']);
			$this->assertFalse($options['allow_redirects']);
			$this->assertFalse($options['nextcloud']['allow_local_address']);
			$this->assertArrayNotHasKey('verify', $options);
			$operation = substr((string)parse_url($url, PHP_URL_PATH), strlen('/csc/v1/'));
			$payload = json_decode((string)$options['body'], true, flags: JSON_THROW_ON_ERROR);
			$requests[] = $operation;
			$info = match ($operation) {
				'info' => ['specs' => '1.0.4.0'],
				'credentials/list' => ['credentialIDs' => ['synthetic', 'other']],
				'credentials/info' => self::credentialInfo(($payload['credentialID'] ?? '') === 'other' ? $other : $pem),
				'credentials/authorize' => ['SAD' => 'pinned-operation-sad'],
				'signatures/signHash' => self::signWithPrivateKey($payload, $key),
				default => throw new \LogicException('Unexpected CSC operation'),
			};
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(json_encode($info, JSON_THROW_ON_ERROR));
			return $response;
		});
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$adapter = CscIntegration::fromConfiguredSyntheticLab($service,
			$this->pinnedConfig('https://csc.example.org', $formatPin($allowedHash)), new NullLogger(),
			['baseUrl' => 'https://csc.example.org']);
		$certificates = $adapter->certificates();
		$this->assertCount(1, $certificates);
		$this->assertSame('synthetic', $certificates[0]->identifier);
		$this->assertNotSame('', $adapter->sign(self::payload(), $certificates[0])->bytes);
		$this->assertContains('credentials/authorize', $requests);
		$this->assertContains('signatures/signHash', $requests);
		$this->expectException(ExternalSigningNotSubmittedException::class);
		$adapter->sign(self::payload(), new RemoteCertificate('other', new SigningCertificateDto($other)));
	}

	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(static fn (string $name, bool $default = false): bool => $default);
		return $config;
	}

	private static function fingerprint(string $pem): string {
		$fingerprint = openssl_x509_fingerprint($pem, 'sha256');
		self::assertIsString($fingerprint);
		return $fingerprint;
	}

	public function testALaboratoryWithoutAValidCertificatePinIsRefused(): void {
		$this->expectException(\DomainException::class);
		CscIntegration::forSyntheticLab(self::transport(static fn (): array => []), 'http://127.0.0.1', 'not-a-fingerprint');
	}

	private static function payload(HashAlgorithm $hash = HashAlgorithm::Sha256): ExternalSigningPayload {
		return new ExternalSigningPayload(base64_encode(str_repeat("\xA7", $hash === HashAlgorithm::Sha512 ? 64 : 32)), SigningInputType::Digest, $hash, SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1);
	}

	private static function syntheticCert(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
		$csr = openssl_csr_new(['commonName' => 'CSC synthetic test'], $key);
		self::assertNotFalse($csr);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($certificate);
		self::assertTrue(openssl_x509_export($certificate, $pem));
		return [$pem, $key];
	}

	private static function credentialInfo(string $pem): array {
		$der = base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
		self::assertIsString($der);
		return [
			'key' => ['status' => 'enabled', 'algo' => [CscCertificateDiscovery::SHA256_RSA_OID]],
			'cert' => ['certificates' => [base64_encode($der)]],
		];
	}

	private static function signWithPrivateKey(array $data, \OpenSSLAsymmetricKey $key): array {
		$digest = base64_decode($data['hash'][0], true);
		self::assertIsString($digest);
		self::assertSame(32, strlen($digest));
		self::assertTrue(openssl_private_encrypt(hex2bin('3031300d060960864801650304020105000420') . $digest, $raw, $key, OPENSSL_PKCS1_PADDING));
		return ['signatures' => [base64_encode($raw)]];
	}

	private static function transport(\Closure $handler): HttpClientInterface {
		return new class($handler) implements HttpClientInterface {
			public function __construct(
				private \Closure $handler,
			) {
			}
			public function request(string $method, string $url, array $headers = [], string $body = '', int $timeoutSeconds = 10, bool $followRedirects = false): HttpResponse {
				TestCase::assertSame('POST', $method);
				TestCase::assertFalse($followRedirects);
				$operation = substr((string)parse_url($url, PHP_URL_PATH), strlen('/csc/v1/'));
				$result = ($this->handler)($operation, json_decode($body, true, flags: JSON_THROW_ON_ERROR), $headers);
				return $result instanceof HttpResponse ? $result : new HttpResponse(200, json_encode($result, JSON_THROW_ON_ERROR));
			}
		};
	}
}
