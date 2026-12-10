<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;

/**
 * Versioned, bounded serializer for trusted external signing preparations.
 *
 * This class neither encrypts nor stores state: the session store owns the
 * ciphertext boundary and transaction. Pure serialization can be tested
 * without a Nextcloud runtime, database, or cryptographic service mock.
 */
final class PreparedStateCodec {
	public const FORMAT = 1;
	public const RECOVERY_FORMAT = 2;
	// The upstream prepared state embeds a base64 PDF. Reserve room for
	// CMS data, JSON escaping and the Nextcloud authenticated ciphertext.
	// This budget applies only to new synthetic laboratory preparations.
	public const MAX_SOURCE_BYTES = 4 * 1024 * 1024;
	private const MAX_JSON_BYTES = 8 * 1024 * 1024;
	// Leave room for the native ICrypto hex-encoded IV, HMAC and block padding.
	private const MAX_NEW_JSON_BYTES = self::MAX_JSON_BYTES - 512;
	public const MAX_STORED_BYTES = 16777215;

	public static function assertSourceSize(int $bytes): void {
		if ($bytes > self::MAX_SOURCE_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('New CSC preparations support PDF files up to 4 MiB');
		}
	}

	public static function encode(PreparedExternalOperation $prepared, ?string $certificatePem = null): string {
		$payload = $prepared->upstream->payload;
		$data = [
			'version' => $certificatePem === null ? self::FORMAT : self::RECOVERY_FORMAT,
			'inputBase64' => $payload->inputBase64,
			'inputType' => $payload->inputType->value,
			'digestAlgorithm' => $payload->digestAlgorithm->value,
			'signatureAlgorithm' => $payload->signatureAlgorithm->value,
			'signatureEncoding' => $payload->signatureEncoding->value,
			'state' => $prepared->upstream->state,
			'preparationInputSha256' => $prepared->preparationInputSha256,
		];
		if ($certificatePem !== null) {
			if ($certificatePem === '' || strlen($certificatePem) > 16384) {
				throw new \InvalidArgumentException('Invalid pinned signing certificate');
			}
			$data['certificatePem'] = $certificatePem;
		}
		$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		if (strlen($json) > self::MAX_NEW_JSON_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('Prepared signing state exceeds safe storage limit');
		}
		return $json;
	}

	/** Decode the prepared operation. Extra certificate data never leaks into public session metadata. */
	public static function decode(#[\SensitiveParameter] string $json): PreparedExternalOperation {
		try {
			$data = self::parse($json);
			$payload = new ExternalSigningPayload(
				$data['inputBase64'],
				SigningInputType::from($data['inputType']),
				HashAlgorithm::from($data['digestAlgorithm']),
				SignatureAlgorithm::from($data['signatureAlgorithm']),
				SignatureEncoding::from($data['signatureEncoding']),
			);
			return new PreparedExternalOperation(
				new PreparedExternalSignature($payload, $data['state']),
				$data['preparationInputSha256'],
			);
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	/** The certificate is public X.509 data, but remains encrypted with the private session state. */
	public static function recoveryCertificate(#[\SensitiveParameter] string $json): ?string {
		try {
			$data = self::parse($json);
			return $data['version'] === self::RECOVERY_FORMAT ? $data['certificatePem'] : null;
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	/** @return array<string, mixed> */
	private static function parse(string $json): array {
		if (strlen($json) > self::MAX_JSON_BYTES) {
			throw new \UnexpectedValueException('Oversized prepared state');
		}
		$data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
		$keys = [
			'version', 'inputBase64', 'inputType', 'digestAlgorithm',
			'signatureAlgorithm', 'signatureEncoding', 'state', 'preparationInputSha256',
		];
		$version = is_array($data) ? ($data['version'] ?? null) : null;
		if ($version === self::RECOVERY_FORMAT) {
			$keys[] = 'certificatePem';
		} elseif ($version !== self::FORMAT) {
			throw new \UnexpectedValueException('Unsupported prepared state schema');
		}
		if (!is_array($data) || array_keys($data) !== $keys) {
			throw new \UnexpectedValueException('Unsupported prepared state schema');
		}
		foreach (array_slice($data, 1) as $value) {
			if (!is_string($value)) {
				throw new \UnexpectedValueException('Invalid prepared state field');
			}
		}
		if (!preg_match('/^[a-f0-9]{64}$/D', $data['preparationInputSha256'])
			|| $data['state'] === '' || !is_string(base64_decode($data['inputBase64'], true))
			|| ($version === self::RECOVERY_FORMAT
				&& ($data['certificatePem'] === '' || strlen($data['certificatePem']) > 16384))) {
			throw new \UnexpectedValueException('Invalid prepared state');
		}
		return $data;
	}
}
