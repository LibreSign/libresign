<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\AppFramework\Utility\ITimeFactory;

final class CredentialEligibility {
	private const KEY_TYPES = [
		OPENSSL_KEYTYPE_RSA => 'rsa',
		OPENSSL_KEYTYPE_EC => 'ec',
	];

	public function __construct(
		private ITimeFactory $clock,
	) {
	}

	/**
	 * @return array{id: string, certificateSha256: string, subject: string, keyType: 'rsa'|'ec', validTo: string}
	 */
	public function describe(RemoteCertificate $remote): array {
		$certificate = $this->readCertificate($remote);
		$parsed = openssl_x509_parse($certificate);
		if (!is_array($parsed)) {
			throw new \DomainException('Remote signing certificate is invalid');
		}
		$validFrom = $parsed['validFrom_time_t'] ?? null;
		$validTo = $parsed['validTo_time_t'] ?? null;
		$now = $this->clock->getTime();
		if (!is_int($validFrom) || !is_int($validTo) || $validFrom > $now || $validTo <= $now) {
			throw new \DomainException('Remote signing certificate is not currently valid');
		}
		$keyUsage = $parsed['extensions']['keyUsage'] ?? null;
		if ($keyUsage !== null && (!is_string($keyUsage)
			|| (!str_contains($keyUsage, 'Digital Signature') && !str_contains($keyUsage, 'Non Repudiation')))) {
			throw new \DomainException('Remote signing certificate does not permit document signatures');
		}
		$fingerprint = openssl_x509_fingerprint($certificate, 'sha256');
		if (!is_string($fingerprint) || strlen($fingerprint) !== 64) {
			throw new \DomainException('Remote signing certificate fingerprint cannot be computed');
		}
		$commonName = $parsed['subject']['CN'] ?? '';
		return [
			'id' => $remote->identifier,
			'certificateSha256' => strtolower($fingerprint),
			'subject' => is_string($commonName) && preg_match('/^[^\x00-\x1f\x7f]{1,128}$/uD', $commonName) === 1 ? $commonName : '',
			'keyType' => $this->keyType($certificate),
			'validTo' => gmdate('Y-m-d\TH:i:s\Z', $validTo),
		];
	}

	public function assertCompatible(RemoteCertificate $remote, ExternalSigningPayload $payload): void {
		[$algorithm, $encoding] = match ($this->keyType($this->readCertificate($remote))) {
			'rsa' => [SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1],
			'ec' => [SignatureAlgorithm::Ecdsa, SignatureEncoding::EcdsaDer],
		};
		if ($payload->signatureAlgorithm !== $algorithm || $payload->signatureEncoding !== $encoding) {
			throw new \DomainException('Remote signing certificate cannot produce the prepared signature');
		}
	}

	private function readCertificate(RemoteCertificate $remote): \OpenSSLCertificate {
		$certificate = @openssl_x509_read($remote->certificate->certificatePem);
		if ($certificate === false) {
			throw new \DomainException('Remote signing certificate is invalid');
		}
		return $certificate;
	}

	/** @return 'rsa'|'ec' */
	private function keyType(\OpenSSLCertificate $certificate): string {
		$publicKey = openssl_pkey_get_public($certificate);
		$details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
		$keyType = is_array($details) ? (self::KEY_TYPES[$details['type']] ?? null) : null;
		if ($keyType === null) {
			throw new \DomainException('Remote signing certificate key type is not supported');
		}
		return $keyType;
	}
}
