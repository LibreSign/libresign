<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureProfile;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCP\IUserSession;

final class ContextFactory {
	private const int MAX_NAME_LENGTH = 128;

	public function __construct(
		private SignerIdentity $signerIdentity,
		private IUserSession $userSession,
		private CertificationLevelResolver $certificationLevels,
	) {
	}

	public function create(string $pdf, AuthorizedRequest $signer, SigningCertificateDto $certificate): SigningContextDto {
		return new SigningContextDto(
			new PdfContentDto($pdf),
			new SigningOptionsDto(
				metadata: new SignatureMetadataDto(actor: $this->actor($signer, $certificate)),
				signatureProfile: SignatureProfile::PdfBasic,
				useDefaultAppearance: false,
				certificationLevel: $this->certificationLevels->resolve(CertificationLevelResolver::storedLevel($signer->file, null), $pdf),
			),
			$certificate,
		);
	}

	private function actor(AuthorizedRequest $signer, SigningCertificateDto $certificate): ?SignatureActorDto {
		$certificateData = openssl_x509_parse($certificate->certificatePem) ?: [];
		$name = trim($this->signerIdentity->commonName($certificateData)) ?: trim((string)$signer->signRequest->getDisplayName());
		$email = $this->signerIdentity->email($certificateData, $this->userSession->getUser(), $signer->signRequest);
		if ($name === '' && empty($email)) {
			return null;
		}
		return new SignatureActorDto(
			name: $name === '' ? null : self::escapeForPdf(mb_substr($name, 0, self::MAX_NAME_LENGTH)),
			contactInfo: empty($email) ? null : self::escapeForPdf($email),
		);
	}

	private static function escapeForPdf(string $text): string {
		return (string)preg_replace_callback(
			'/[\\\\()\/<>\[\]]/',
			static fn (array $delimiter): string => sprintf('\\%03o', ord($delimiter[0])),
			$text,
		);
	}
}
