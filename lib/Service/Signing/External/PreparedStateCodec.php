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

final class PreparedStateCodec {
	public const int FORMAT = 1;
	public const MAX_JSON_BYTES = 8 * 1024 * 1024 - 1024;
	public const int MAX_SOURCE_BYTES = 4 * 1024 * 1024;
	private const int MAX_CERTIFICATE_BYTES = 16384;
	private const array KEYS = [
		'version', 'inputBase64', 'inputType', 'digestAlgorithm', 'signatureAlgorithm',
		'signatureEncoding', 'state', 'preparationInputSha256', 'certificatePem', 'visibleSignature', 'connection',
		'preparationInputLength', 'footerPolicy',
	];

	public static function assertSourceSize(int $bytes): void {
		if ($bytes > self::MAX_SOURCE_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('New external signing preparations support PDF files up to 4 MiB');
		}
	}

	/** @param array<string, string> $connection */
	public static function encode(PreparedExternalOperation $prepared, string $certificatePem, string $visibleSignature = '', array $connection = [], string $footerPolicy = ''): string {
		if (!self::isValidCertificateField($certificatePem)) {
			throw new \InvalidArgumentException('Invalid pinned signing certificate');
		}
		$payload = $prepared->upstream->payload;
		$rawBytes = strlen($payload->inputBase64) + strlen($prepared->upstream->state)
			+ strlen($prepared->preparationInputSha256) + strlen($certificatePem);
		if ($rawBytes > self::MAX_JSON_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('Prepared signing state exceeds safe storage limit');
		}
		$json = json_encode([
			'version' => self::FORMAT,
			'inputBase64' => $payload->inputBase64,
			'inputType' => $payload->inputType->value,
			'digestAlgorithm' => $payload->digestAlgorithm->value,
			'signatureAlgorithm' => $payload->signatureAlgorithm->value,
			'signatureEncoding' => $payload->signatureEncoding->value,
			'state' => $prepared->upstream->state,
			'preparationInputSha256' => $prepared->preparationInputSha256,
			'certificatePem' => $certificatePem,
			'visibleSignature' => $visibleSignature,
			'connection' => json_encode($connection, JSON_THROW_ON_ERROR),
			'preparationInputLength' => (string)$prepared->preparationInputLength,
			'footerPolicy' => $footerPolicy,
		], JSON_THROW_ON_ERROR);
		if (strlen($json) > self::MAX_JSON_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('Prepared signing state exceeds safe storage limit');
		}
		try {
			self::decode($json);
		} catch (\UnexpectedValueException $exception) {
			throw new \InvalidArgumentException('Prepared signing state could not be restored', 0, $exception);
		}
		return $json;
	}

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
				(int)$data['preparationInputLength'],
			);
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	public static function pinnedCertificate(#[\SensitiveParameter] string $json): string {
		try {
			return self::parse($json)['certificatePem'];
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	public static function visibleSignature(#[\SensitiveParameter] string $json): string {
		try {
			return self::parse($json)['visibleSignature'];
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	/** @return array<string, string> */
	public static function connection(#[\SensitiveParameter] string $json): array {
		$data = json_decode(self::parse($json)['connection'], true, 4, JSON_THROW_ON_ERROR);
		if (!is_array($data) || array_filter($data, is_string(...)) !== $data) {
			throw new \UnexpectedValueException('Invalid signer connection');
		}
		return $data;
	}

	public static function footerPolicy(#[\SensitiveParameter] string $json): string {
		try {
			return self::parse($json)['footerPolicy'];
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	private static function isValidCertificateField(string $certificatePem): bool {
		return $certificatePem !== '' && strlen($certificatePem) <= self::MAX_CERTIFICATE_BYTES;
	}

	/** @return array<string, string> */
	private static function parse(string $json): array {
		if (strlen($json) > self::MAX_JSON_BYTES) {
			throw new \UnexpectedValueException('Oversized prepared state');
		}
		$data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
		if (is_array($data)) {
			$data += ['visibleSignature' => '', 'connection' => '[]', 'preparationInputLength' => '0', 'footerPolicy' => ''];
		}
		if (!is_array($data) || array_keys($data) !== self::KEYS || $data['version'] !== self::FORMAT) {
			throw new \UnexpectedValueException('Unsupported prepared state schema');
		}
		unset($data['version']);
		foreach ($data as $value) {
			if (!is_string($value)) {
				throw new \UnexpectedValueException('Invalid prepared state field');
			}
		}
		if (!preg_match('/^[a-f0-9]{64}$/D', $data['preparationInputSha256'])
			|| !ctype_digit($data['preparationInputLength'])
			|| $data['state'] === '' || !is_string(base64_decode($data['inputBase64'], true))
			|| !self::isValidCertificateField($data['certificatePem'])) {
			throw new \UnexpectedValueException('Invalid prepared state');
		}
		return $data;
	}
}
