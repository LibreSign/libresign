<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureValue;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteSignatureProviderInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

final class SyntheticRemoteSigner implements RemoteSignatureProviderInterface {
	private const string DIGEST_INFO_SHA256 = '3031300d060960864801650304020105000420';

	public int $calls = 0;
	public ?string $returnedSignature = null;
	public ?\Closure $whileSigning = null;

	public function __construct(
		private \OpenSSLAsymmetricKey $key,
		public ?\Throwable $failure = null,
	) {
	}

	#[\Override]
	public function sign(ExternalSigningPayload $payload, RemoteCertificate $certificate): SignatureValue {
		$this->calls++;
		$whileSigning = $this->whileSigning;
		$this->whileSigning = null;
		if ($whileSigning instanceof \Closure) {
			$whileSigning();
		}
		if ($this->failure instanceof \Throwable) {
			throw $this->failure;
		}
		if ($this->returnedSignature !== null) {
			return new SignatureValue($this->returnedSignature);
		}
		if (!openssl_private_encrypt(hex2bin(self::DIGEST_INFO_SHA256) . $payload->input(), $signature, $this->key, OPENSSL_PKCS1_PADDING)) {
			throw new \RuntimeException('Synthetic signature failed');
		}
		return new SignatureValue($signature);
	}
}
