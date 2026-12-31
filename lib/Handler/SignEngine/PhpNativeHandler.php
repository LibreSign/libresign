<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureHashAlgorithm\SignatureHashAlgorithmPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificateCredentialsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificationLevel;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceXObjectDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignPdfRequestDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfSigningService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslCertificateValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSigningEngine;
use OCP\Files\File;
use OCP\IAppConfig;

class PhpNativeHandler extends Pkcs12Handler {
	public function __construct(
		private IAppConfig $appConfig,
		private DocMdpConfigService $docMdpConfigService,
		private SignatureTextService $signatureTextService,
		private SignatureStampAppearanceBuilder $signatureStampAppearanceBuilder,
		private SignatureBackgroundService $signatureBackgroundService,
		private PolicyService $policyService,
		protected CertificateEngineFactory $certificateEngineFactory,
	) {
	}

	#[\Override]
	public function sign(): File {
		$this->beforeSign();
		$signedContent = $this->getSignedContent();
		$this->getInputFile()->putContent($signedContent);
		return $this->getInputFile();
	}

	#[\Override]
	public function getSignedContent(): string {
		$pdfContent = $this->getInputFile()->getContent();
		$certificate = CertificateCredentialsDto::fromContent(
			$this->getCertificate(),
			$this->getPassword(),
		);
		$service = new PdfSigningService(
			new OpenSslCertificateValidator(),
			new NativePdfSigningEngine(),
		);

		$visibleElements = $this->getVisibleElements();
		$metadata = $this->buildMetadata();
		$timestamp = $this->buildTimestampOptions();
		$hashAlgorithm = $this->resolveHashAlgorithm();
		$certificationLevel = $this->resolveCertificationLevel($pdfContent);

		if ($visibleElements === []) {
			return $service->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdfContent),
				$certificate,
				new SigningOptionsDto(
					metadata: $metadata,
					timestamp: $timestamp,
					certificationLevel: $certificationLevel,
					useDefaultAppearance: false,
					hashAlgorithm: $hashAlgorithm,
				),
			));
		}

		$applyOnce = $certificationLevel;
		// signer-php expects screen/top-left coords (Y=0 at top, grows downward).
		// LibreSign stores PDF bottom-left coords (Y=0 at bottom, lly < ury).
		// Conversion: screen_y = pageHeight - pdf_y
		// Page dimensions come from FileEntity::getMetadata()['d'] (0-based array of ['w','h']).
		$pageDimensions = $this->getSignatureParams()['PageDimensions'] ?? [];
		foreach ($visibleElements as $element) {
			$fileElement = $element->getFileElement();
			$llx = (float)($fileElement->getLlx() ?? 0);
			$lly = (float)($fileElement->getLly() ?? 0);
			$urx = (float)($fileElement->getUrx() ?? 0);
			$ury = (float)($fileElement->getUry() ?? 0);
			$width = (int)($urx - $llx);
			$height = (int)($ury - $lly);
			// signer-php uses 0-based page index; LibreSign stores 1-based
			$pageIndex = max(0, $fileElement->getPage() - 1);
			$pageHeight = $this->resolvePageHeight($pageDimensions, $pageIndex);
			$appearance = $this->buildAppearanceForElement(
				llx: $llx,
				lly: $lly,
				urx: $urx,
				ury: $ury,
				pageHeight: $pageHeight,
				pageIndex: $pageIndex,
				width: $width,
				height: $height,
				signatureImagePath: $element->getTempFile(),
			);
			$pdfContent = $service->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdfContent),
				$certificate,
				new SigningOptionsDto(
					metadata: $metadata,
					appearance: $appearance,
					timestamp: $timestamp,
					// DocMDP only applies once (the first signature certifies)
					certificationLevel: $applyOnce,
					hashAlgorithm: $hashAlgorithm,
				),
			));
			$applyOnce = null;
		}

		return $pdfContent;
	}

	private function buildAppearanceForElement(
		float $llx,
		float $lly,
		float $urx,
		float $ury,
		float $pageHeight,
		int $pageIndex,
		int $width,
		int $height,
		string $signatureImagePath = '',
	): SignatureAppearanceDto {
		$renderMode = $this->signatureTextService->getRenderMode();

		// n0 layer: background stamp is always placed full-bbox when enabled.
		$imagePath = $this->signatureBackgroundService->isEnabled()
			? $this->signatureBackgroundService->getImagePath()
			: null;

		// GRAPHIC_AND_DESCRIPTION: user's drawn image goes into the n2 xObject layer
		// on the left half of the bbox so it does not distort or cover the description text.
		// Background (if enabled) still occupies the full n0 layer behind everything.
		// GRAPHIC_ONLY: user's drawn image occupies the full bbox in n2; no description text.
		$userImgPath = null;
		$userImgRect = null;
		if ($renderMode === SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION) {
			if ($signatureImagePath !== '' && is_file($signatureImagePath)) {
				$userImgPath = $signatureImagePath;
				$userImgRect = [0.0, 0.0, (float)$width / 2.0, (float)$height];
			}
		} elseif ($renderMode === SignerElementsService::RENDER_MODE_GRAPHIC_ONLY) {
			if ($signatureImagePath !== '' && is_file($signatureImagePath)) {
				$userImgPath = $signatureImagePath;
				$userImgRect = null; // full bbox
			}
		}

		return new SignatureAppearanceDto(
			backgroundImagePath: $imagePath,
			rect: [
				$llx,
				$pageHeight - $ury,  // screen top = pageH - PDF ury
				$urx,
				$pageHeight - $lly,  // screen bottom = pageH - PDF lly
			],
			page: $pageIndex,
			xObject: $this->buildXObject($width, $height, $renderMode),
			signatureImagePath: $userImgPath,
			signatureImageFrame: $userImgRect,
		);
	}

	#[\Override]
	public function readCertificate(): array {
		$normalizedCertificate = null;
		$result = $this->certificateEngineFactory
			->getEngine()
			->readCertificate(
				$this->getCertificate(),
				$this->getPassword(),
				$normalizedCertificate,
			);

		if ($normalizedCertificate !== null) {
			$this->setCertificate($normalizedCertificate);
		}
		return $result;
	}

	private function buildMetadata(): SignatureMetadataDto {
		$params = $this->getSignatureParams();
		$name = !empty($params['SignerCommonName']) ? (string)$params['SignerCommonName'] : null;
		$email = !empty($params['SignerEmail']) ? (string)$params['SignerEmail'] : null;

		return new SignatureMetadataDto(
			actor: ($name !== null || $email !== null)
				? new SignatureActorDto(
					name: $this->escapePdfString($name),
					contactInfo: $this->escapePdfString($email),
				)
				: null,
		);
	}

	/**
	 * The library writes the text between parentheses without escaping it, and
	 * whoever issued the certificate chose this text: a parenthesis would close
	 * the string and what comes after it would become part of the signature.
	 */
	private function escapePdfString(?string $text): ?string {
		if ($text === null) {
			return null;
		}
		return preg_replace_callback(
			'~[\x00-\x1F\x7F\\\\()/<>\[\]{}%]~',
			static fn (array $match): string => sprintf('\\%03o', ord($match[0])),
			$text,
		);
	}

	private function resolvePageHeight(array $pageDimensions, int $pageIndex): float {
		$pageHeight = $pageDimensions[$pageIndex]['h'] ?? null;
		if (!is_numeric($pageHeight) || (float)$pageHeight <= 0.0) {
			throw new \RuntimeException(sprintf('Missing or invalid PageDimensions for page index %d.', $pageIndex));
		}
		return (float)$pageHeight;
	}

	private function buildTimestampOptions(): ?TimestampOptionsDto {
		$tsaSettings = $this->getTsaSettings();
		$tsaUrl = $tsaSettings['url'];
		if (empty($tsaUrl)) {
			return null;
		}

		$username = null;
		$password = null;
		$authType = $tsaSettings['auth_type'];
		if ($authType === 'basic') {
			$username = $tsaSettings['username'] ?: null;
			$password = $this->appConfig->getValueString(Application::APP_ID, TsaPolicy::PASSWORD_APP_CONFIG_KEY, '') ?: null;
		}

		return new TimestampOptionsDto(
			tsaUrl: $tsaUrl,
			hashAlgorithm: $tsaSettings['hash_algorithm'],
			username: $username,
			password: $password,
			policyOid: $tsaSettings['policy_oid'] ?: null,
		);
	}

	/** Of the algorithms the policy offers, only RIPEMD160 is unknown to the library: SHA-256 takes its place. */
	private function resolveHashAlgorithm(): HashAlgorithm {
		$algorithm = (string)$this->policyService->resolve(SignatureHashAlgorithmPolicy::KEY)->getEffectiveValue();

		return HashAlgorithm::tryFrom(strtolower($algorithm)) ?? HashAlgorithm::Sha256;
	}

	/**
	 * @return array{url: string, policy_oid: string, auth_type: string, username: string, hash_algorithm: string}
	 */
	private function getTsaSettings(): array {
		$resolved = $this->policyService->resolve(TsaPolicy::KEY)->getEffectiveValue();
		return TsaPolicyValue::decode($resolved);
	}

	private function resolveCertificationLevel(string $pdfContent): ?CertificationLevel {
		$level = $this->getDocMdpLevel();
		if (!$level instanceof DocMdpLevel && $this->docMdpConfigService->isEnabled()) {
			$level = $this->docMdpConfigService->getLevel();
		}
		if (!$level instanceof DocMdpLevel || !$level->isCertifying()) {
			return null;
		}

		if ($this->hasExistingSignatures($pdfContent)) {
			return null;
		}

		// DocMDP values mirror CertificationLevel: 1=NoChanges, 2=FormFilling, 3=FormFillAndAnnotations
		return CertificationLevel::fromInt($level->value);
	}

	private function buildXObject(int $width, int $height, string $renderMode): SignatureAppearanceXObjectDto {
		$params = $this->getSignatureParams();
		$fallbackCommonName = $this->readCertificate()['subject']['CN'] ?? null;

		return $this->signatureStampAppearanceBuilder->buildXObject(
			width: $width,
			height: $height,
			renderMode: $renderMode,
			context: $params,
			fallbackCommonName: is_string($fallbackCommonName) ? $fallbackCommonName : null,
		);
	}

}
