<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteCertificateDiscoveryInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

final class SyntheticCredentialDiscovery implements RemoteCertificateDiscoveryInterface {
	public int $calls = 0;
	/** @var list<?string> */
	public array $requestedIdentifiers = [];
	public ?\Closure $beforeListing = null;

	/** @param list<RemoteCertificate> $credentials */
	public function __construct(
		private array $credentials,
		private bool $ignoreFilter = false,
	) {
	}

	#[\Override]
	public function certificates(?string $identifier = null): array {
		$this->calls++;
		$this->requestedIdentifiers[] = $identifier;
		if ($this->beforeListing instanceof \Closure) {
			$hook = $this->beforeListing;
			$this->beforeListing = null;
			$hook();
		}
		if ($identifier === null || $this->ignoreFilter) {
			return $this->credentials;
		}
		return array_values(array_filter($this->credentials, static fn (RemoteCertificate $credential): bool => $credential->identifier === $identifier));
	}
}
