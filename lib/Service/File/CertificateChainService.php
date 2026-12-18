<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use OCA\Libresign\Db\File;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\OrganizationSeal\OrganizationSealService;
use Psr\Log\LoggerInterface;

class CertificateChainService {
	public function __construct(
		private Pkcs12Handler $pkcs12Handler,
		private LoggerInterface $logger,
	) {
	}

	public function getCertificateChain($fileNode, File $libreSignFile, $options): array {
		if (!$options->isValidateFile() || !$libreSignFile->getSignedNodeId()) {
			return [];
		}

		try {
			$resource = $fileNode->fopen('rb');
			if (!is_resource($resource)) {
				$this->logger->warning('Failed to load certificate chain: unable to open signed file stream');
				return [];
			}
			$sha256 = $this->getSha256FromResource($resource);
			rewind($resource);
			$this->pkcs12Handler->setIsLibreSignFile($sha256 === $libreSignFile->getSignedHash());
			$this->pkcs12Handler->setExternalCertificateFingerprints(OrganizationSealService::getSealFingerprints($libreSignFile));
			$this->pkcs12Handler->setPolicyUserIdForValidation($libreSignFile->getUserId());
			$certData = $this->pkcs12Handler->getCertificateChain($resource);
			fclose($resource);
			return $certData;
		} catch (\Exception $e) {
			$this->logger->warning('Failed to load certificate chain: ' . $e->getMessage());
			return [];
		}
	}

	private function getSha256FromResource($resource): string {
		if (!is_resource($resource)) {
			return '';
		}

		$hashContext = hash_init('sha256');
		while (!feof($resource)) {
			$buffer = fread($resource, 8192);
			if ($buffer === false) {
				break;
			}
			hash_update($hashContext, $buffer);
		}
		return hash_final($hashContext);
	}
}
