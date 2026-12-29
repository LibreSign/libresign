<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\DataObjects\VisibleElementAssoc;
use OCA\Libresign\Exception\ExternalSigningStampTextUnsupportedException;
use OCA\Libresign\Exception\ExternalSigningStampUnusableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\Signature\SignatureStampContext;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureProfile;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCP\IUserSession;

final class ContextFactory {
	private const int MAX_NAME_LENGTH = 128;
	private const string FONT_CANNOT_WRITE_TEXT = 'Unicode text requires an embedded TrueType font covering every shaped glyph.';

	public function __construct(
		private SignerIdentity $signerIdentity,
		private IUserSession $userSession,
		private CertificationLevelResolver $certificationLevels,
		private SignatureStampContext $stampContexts,
		private VisibleSignatureAppearance $appearances,
	) {
	}

	public function create(string $pdf, AuthorizedRequest $signer, SigningCertificateDto $certificate, ?VisibleElementAssoc $visibleElement = null): SigningContextDto {
		$certificateData = openssl_x509_parse($certificate->certificatePem) ?: [];
		return new SigningContextDto(
			new PdfContentDto($pdf),
			new SigningOptionsDto(
				metadata: new SignatureMetadataDto(actor: $this->actor($signer, $certificateData)),
				signatureProfile: SignatureProfile::PdfBasic,
				appearance: $visibleElement instanceof \OCA\Libresign\DataObjects\VisibleElementAssoc ? $this->appearance($signer, $certificateData, $visibleElement) : null,
				useDefaultAppearance: false,
				certificationLevel: $this->certificationLevels->resolve(CertificationLevelResolver::storedLevel($signer->file, null), $pdf),
			),
			$certificate,
		);
	}

	/** @param array<array-key, mixed> $certificateData */
	private function appearance(AuthorizedRequest $signer, array $certificateData, VisibleElementAssoc $visibleElement): SignatureAppearanceDto {
		$stampContext = $this->stampContexts->create($signer->file, $signer->signRequest, $this->userSession->getUser(), $certificateData);
		$stampContext['SignerCommonName'] = $this->signerName($signer, $certificateData);
		try {
			return $this->appearances->create($visibleElement->getFileElement(), $stampContext, $visibleElement->getTempFile(), null);
		} catch (\InvalidArgumentException|LibresignException $exception) {
			if ($exception->getMessage() === self::FONT_CANNOT_WRITE_TEXT) {
				throw new ExternalSigningStampTextUnsupportedException('The stamp font cannot write the signature text', 0, $exception);
			}
			throw new ExternalSigningStampUnusableException('The stamp could not be created', 0, $exception);
		}
	}

	/** @param array<array-key, mixed> $certificateData */
	private function signerName(AuthorizedRequest $signer, array $certificateData): string {
		return trim($this->signerIdentity->commonName($certificateData)) ?: trim((string)$signer->signRequest->getDisplayName());
	}

	/** @param array<array-key, mixed> $certificateData */
	private function actor(AuthorizedRequest $signer, array $certificateData): ?SignatureActorDto {
		$name = $this->signerName($signer, $certificateData);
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
