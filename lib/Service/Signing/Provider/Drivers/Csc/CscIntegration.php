<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureValue;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\HttpClientInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Remote\Csc\CscCertificateDiscovery;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Remote\Csc\CscClient;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Remote\Csc\CscSignatureProvider;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

final class CscIntegration implements RemoteSigningProvider {
	private function __construct(
		private readonly CscClient $client,
		private readonly string $certificateSha256,
	) {
	}

	/** @param array<string, mixed> $configuration */
	public static function fromConfiguredSyntheticLab(
		IClientService $clientService,
		IConfig $systemConfig,
		LoggerInterface $logger,
		array $configuration,
	): self {
		if ($systemConfig->getSystemValueBool('allow_local_remote_servers', false)
			|| !$systemConfig->getSystemValueBool('dns_pinning', true)) {
			throw new \LogicException('CSC requires Nextcloud local-address blocking and DNS pinning.');
		}
		$baseUrl = self::validatedEndpoint($configuration, false);
		$pinnedUrl = $systemConfig->getSystemValueString('libresign_csc_synthetic_lab_url', '');
		if ($pinnedUrl === '' || !hash_equals($pinnedUrl, $baseUrl)) {
			throw new \DomainException('CSC synthetic laboratory endpoint or certificate is not pinned by the server operator');
		}
		$fingerprint = self::normalizedFingerprint($systemConfig->getSystemValueString('libresign_csc_synthetic_lab_certificate_sha256', ''));

		return new self(new CscClient(new NextcloudHttpTransport($clientService, $systemConfig, $logger), $baseUrl), $fingerprint);
	}

	public static function forSyntheticLab(HttpClientInterface $httpClient, string $baseUrl, string $certificateSha256): self {
		$baseUrl = self::validatedEndpoint(['baseUrl' => $baseUrl], true);

		return new self(new CscClient($httpClient, $baseUrl), self::normalizedFingerprint($certificateSha256));
	}

	/** @return list<RemoteCertificate> */
	#[\Override]
	public function certificates(?string $identifier = null): array {
		$certificates = (new CscCertificateDiscovery($this->client))->certificates($identifier);
		return array_values(array_filter($certificates,
			fn (RemoteCertificate $certificate): bool => $this->hasPinnedCertificate($certificate)));
	}

	#[\Override]
	public function sign(ExternalSigningPayload $payload, RemoteCertificate $certificate): SignatureValue {
		if (!$this->hasPinnedCertificate($certificate)) {
			throw new ExternalSigningNotSubmittedException('CSC credential certificate does not match the pinned synthetic laboratory');
		}
		try {
			return (new CscSignatureProvider($this->client))->sign($payload, $certificate);
		} catch (RemoteSigningOutcomeUnknownException $outcomeUnknown) {
			throw $outcomeUnknown;
		} catch (SignerException|ExternalSigningRequestNotSentException $notSubmitted) {
			throw new ExternalSigningNotSubmittedException('CSC signing was rejected before submission', 0, $notSubmitted);
		}
	}

	private static function normalizedFingerprint(string $pin): string {
		$fingerprint = strtolower(str_replace(':', '', $pin));
		if (preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) {
			throw new \DomainException('CSC synthetic laboratory endpoint or certificate is not pinned by the server operator');
		}
		return $fingerprint;
	}

	private function hasPinnedCertificate(RemoteCertificate $certificate): bool {
		$fingerprint = @openssl_x509_fingerprint($certificate->certificate->certificatePem, 'sha256');
		return is_string($fingerprint) && hash_equals($this->certificateSha256, strtolower($fingerprint));
	}

	/** @param array<string, mixed> $configuration */
	private static function validatedEndpoint(array $configuration, bool $lab): string {
		if (array_keys($configuration) !== ['baseUrl'] || !is_string($configuration['baseUrl'])
			|| $configuration['baseUrl'] === '' || strlen($configuration['baseUrl']) > 2048) {
			throw new \InvalidArgumentException('CSC configuration must contain only baseUrl; secrets are separate.');
		}
		$url = $configuration['baseUrl'];
		if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
			throw new \InvalidArgumentException('CSC endpoint contains prohibited characters.');
		}
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
			|| isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['query']) || isset($parts['fragment'])) {
			throw new \InvalidArgumentException('Invalid CSC endpoint.');
		}
		$host = strtolower($parts['host']);
		$scheme = strtolower($parts['scheme']);
		if ($parts['scheme'] !== $scheme) {
			throw new \InvalidArgumentException('CSC endpoint scheme must be lowercase.');
		}
		if ($lab) {
			if ($scheme !== 'http' || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
				throw new \InvalidArgumentException('CSC synthetic laboratory must use HTTP loopback.');
			}
		} elseif ($scheme !== 'https' || filter_var($host, FILTER_VALIDATE_IP)
			|| !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
			|| !str_contains($host, '.') || str_ends_with($host, '.')
			|| preg_match('/\.(?:localhost|local|internal|test|invalid)$/', $host)) {
			throw new \InvalidArgumentException('CSC endpoint must use a public HTTPS DNS name.');
		}
		$path = $parts['path'] ?? '';
		if (!preg_match('#^[/a-zA-Z0-9._~-]*$#', $path)
			|| preg_match('~(?:^|/)\.\.(?:/|$)|//~', $path)) {
			throw new \InvalidArgumentException('CSC endpoint has an unsafe path.');
		}
		if (preg_match('~/csc/v1/?$~Di', $path) === 1) {
			throw new \InvalidArgumentException('CSC endpoint must be the service root, without the /csc/v1 suffix.');
		}

		return $url;
	}
}
