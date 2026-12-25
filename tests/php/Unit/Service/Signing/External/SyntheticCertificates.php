<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use PHPUnit\Framework\Assert;

trait SyntheticCertificates {
	private static function certificate(string $keyType, string $commonName, string $keyUsage, string $basicConstraints = 'critical,CA:FALSE', ?string $extendedKeyUsage = null, int $rsaBits = 2048): string {
		$key = openssl_pkey_new($keyType === 'ec'
			? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
			: ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $rsaBits]);
		Assert::assertNotFalse($key);
		$configuration = tempnam(sys_get_temp_dir(), 'remote-credential-');
		Assert::assertIsString($configuration);
		try {
			$extensions = "basicConstraints = {$basicConstraints}\nkeyUsage = critical,{$keyUsage}\n";
			if ($extendedKeyUsage !== null) {
				$extensions .= "extendedKeyUsage = {$extendedKeyUsage}\n";
			}
			file_put_contents($configuration, "[req]\ndistinguished_name = dn\n[dn]\n[signer]\n{$extensions}");
			$request = openssl_csr_new(['commonName' => $commonName], $key, ['config' => $configuration]);
			Assert::assertNotFalse($request);
			$certificate = openssl_csr_sign($request, null, $key, 1, ['config' => $configuration, 'x509_extensions' => 'signer', 'digest_alg' => 'sha256']);
			Assert::assertNotFalse($certificate);
			Assert::assertTrue(openssl_x509_export($certificate, $pem));
			return $pem;
		} finally {
			unlink($configuration);
		}
	}
}
