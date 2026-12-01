<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing;

use OCA\Libresign\Vendor\Wobeto\EmailBlur\Blur;

/**
 * Remove recipient email addresses from public CSC signing responses.
 * The exact identity stays on the server for OTP and CSC authorization.
 */
final class PublicSigningIdentityPresenter {
	/** @param list<array<string, mixed>> $signers
	 * @return list<array<string, mixed>>
	 */
	public static function redactSigners(array $signers, RequestedSigningMethod $requestedMethod): array {
		if (!$requestedMethod->allowsExternalCertificate()) {
			return $signers;
		}
		foreach ($signers as &$signer) {
			if (is_array($signer['identifyMethods'] ?? null)) {
				foreach ($signer['identifyMethods'] as &$method) {
					if (($method['method'] ?? '') !== 'email' || !self::isEmail($method['value'] ?? null)) {
						continue;
					}
					$method['maskedValue'] = self::mask($method['value']);
					$method['hashOfEmail'] = md5(strtolower($method['value']));
					$method['value'] = '';
				}
				unset($method);
			}

			foreach (['email', 'displayName'] as $key) {
				if (self::isEmail($signer[$key] ?? null)) {
					$signer[$key] = self::mask($signer[$key]);
				}
			}
			if (is_string($signer['uid'] ?? null) && str_starts_with($signer['uid'], 'email:')) {
				$uidEmail = substr($signer['uid'], strlen('email:'));
				if (self::isEmail($uidEmail)) {
					$signer['uid'] = 'email:' . self::mask($uidEmail);
				}
			}
		}
		unset($signer);
		return $signers;
	}

	/** @param list<array<string, mixed>> $files
	 * @return list<array<string, mixed>>
	 */
	public static function redactEnvelopeFiles(array $files, RequestedSigningMethod $requestedMethod): array {
		if (!$requestedMethod->allowsExternalCertificate()) {
			return $files;
		}
		foreach ($files as &$file) {
			$file = self::redactValidationResponse($file, $requestedMethod);
		}
		unset($file);
		return $files;
	}

	/** @param array<string, mixed> $response
	 * @return array<string, mixed>
	 */
	public static function redactValidationResponse(array $response, ?RequestedSigningMethod $requestedMethod): array {
		// A file UUID has no selected signer. Apply the same protection to
		// the entire validation response if any signer can use CSC.
		$requestedMethod ??= self::containsExternalSigner($response)
			? RequestedSigningMethod::SIGNER_CHOICE
			: RequestedSigningMethod::LIBRESIGN;
		if (!$requestedMethod->allowsExternalCertificate()) {
			return $response;
		}
		if (is_array($response['signers'] ?? null)) {
			$response['signers'] = self::redactSigners($response['signers'], $requestedMethod);
		}
		if (is_array($response['files'] ?? null)) {
			$response['files'] = self::redactEnvelopeFiles($response['files'], $requestedMethod);
		}
		return $response;
	}

	/** @param array<string, mixed> $file */
	private static function containsExternalSigner(array $file): bool {
		foreach ($file['signers'] ?? [] as $signer) {
			$requirement = $signer['metadata'][RequestedSigningMethod::METADATA_KEY] ?? null;
			if (is_string($requirement) && RequestedSigningMethod::tryFrom($requirement)?->allowsExternalCertificate()) {
				return true;
			}
		}
		foreach ($file['files'] ?? [] as $child) {
			if (is_array($child) && self::containsExternalSigner($child)) {
				return true;
			}
		}
		return false;
	}

	private static function isEmail(mixed $value): bool {
		return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
	}

	private static function mask(string $email): string {
		return (new Blur(strtolower($email)))->make();
	}
}
