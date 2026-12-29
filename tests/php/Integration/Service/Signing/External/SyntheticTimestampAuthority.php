<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignProcessException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\TimestampTokenProviderInterface;
use PHPUnit\Framework\Assert;

final class SyntheticTimestampAuthority implements TimestampTokenProviderInterface {
	public int $calls = 0;
	public bool $unavailable = false;
	public bool $stampsOtherContent = false;
	private string $directory;
	private string $programPath;

	public function __construct() {
		$this->programPath = (string)getenv('PATH');
		$this->directory = sys_get_temp_dir() . '/ls-tsa-' . bin2hex(random_bytes(6));
		Assert::assertTrue(mkdir($this->directory, 0700));
		file_put_contents($this->directory . '/tsa.cnf', implode("\n", [
			'[req]', 'distinguished_name = dn', '[dn]',
			'[authority]', 'extendedKeyUsage = critical,timeStamping', 'keyUsage = critical,digitalSignature',
			'[tsa]', 'default_tsa = synthetic',
			'[synthetic]', "serial = {$this->directory}/serial", "signer_cert = {$this->directory}/tsa.pem", "signer_key = {$this->directory}/tsa.key",
			'signer_digest = sha256', 'default_policy = 1.2.3.4', 'digests = sha256,sha384,sha512',
			'ordering = no', 'tsa_name = no', 'ess_cert_id_chain = no', 'ess_cert_id_alg = sha256', '',
		]));
		file_put_contents($this->directory . '/serial', '01');
		$options = ['config' => $this->directory . '/tsa.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'authority'];
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		Assert::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
		$request = openssl_csr_new(['commonName' => 'Synthetic timestamp authority'], $key, $options);
		Assert::assertNotFalse($request);
		$certificate = openssl_csr_sign($request, null, $key, 1, $options, random_int(1, 99999));
		Assert::assertNotFalse($certificate);
		openssl_x509_export_to_file($certificate, $this->directory . '/tsa.pem');
		openssl_pkey_export_to_file($key, $this->directory . '/tsa.key', null, ['config' => $this->directory . '/tsa.cnf']);
	}

	public function __destruct() {
		foreach (glob($this->directory . '/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->directory);
	}

	#[\Override]
	public function requestTokenHex(string $signableDocument, array $byteRange, TimestampOptionsDto $options): string {
		$this->calls++;
		if ($this->unavailable) {
			throw new SignProcessException('Synthetic timestamp authority is unavailable');
		}
		$content = substr($signableDocument, $byteRange[0], $byteRange[1]) . substr($signableDocument, $byteRange[2], $byteRange[3]);
		file_put_contents($this->directory . '/content', $this->stampsOtherContent ? 'other content' : $content);
		$directory = escapeshellarg($this->directory);
		$programPath = escapeshellarg($this->programPath);
		exec("export PATH=$programPath; cd $directory && openssl ts -query -data content -sha256 -cert -out query 2>&1"
			. ' && openssl ts -reply -config tsa.cnf -queryfile query -token_out -out token 2>&1', $output, $exitCode);
		Assert::assertSame(0, $exitCode, implode("\n", $output));
		return strtoupper(bin2hex((string)file_get_contents($this->directory . '/token')));
	}
}
