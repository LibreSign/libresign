<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use PHPUnit\Framework\Assert;

trait SyntheticSigningKeys {
	/**
	 * @param array<string, int|string> $keyOptions
	 * @return array{string, \OpenSSLAsymmetricKey}
	 */
	private function signer(array $keyOptions = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048], string $commonName = 'Synthetic external signer'): array {
		$key = openssl_pkey_new($keyOptions);
		Assert::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
		$config = tempnam(sys_get_temp_dir(), 'ls-external-signer-');
		Assert::assertIsString($config);
		try {
			file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[v3_signer]\nbasicConstraints = critical,CA:FALSE\nkeyUsage = critical,digitalSignature,nonRepudiation\nsubjectKeyIdentifier = hash\n");
			$csr = openssl_csr_new(['commonName' => $commonName], $key);
			Assert::assertNotFalse($csr);
			$certificate = openssl_csr_sign($csr, null, $key, 1, [
				'config' => $config, 'x509_extensions' => 'v3_signer', 'digest_alg' => 'sha256',
			]);
			Assert::assertNotFalse($certificate);
			Assert::assertTrue(openssl_x509_export($certificate, $pem));
			return [$pem, $key];
		} finally {
			@unlink($config);
		}
	}
}
