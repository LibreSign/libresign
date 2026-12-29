<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCP\Files\File;
use OCP\IAppConfig;
use SignerPHP\PdfSigner\Application\DTO\CertificateCredentialsDto;
use SignerPHP\PdfSigner\Application\DTO\CertificationLevel;
use SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceDto;
use SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceXObjectDto;
use SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use SignerPHP\PdfSigner\Application\DTO\SignPdfRequestDto;
use SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use SignerPHP\PdfSigner\Application\Service\PdfSigningService;
use SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslCertificateValidator;
use SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSigningEngine;

class PhpNativeHandler extends Pkcs12Handler {
	public function __construct(
		private IAppConfig $appConfig,
		private DocMdpConfigService $docMdpConfigService,
		private SignatureTextService $signatureTextService,
		private SignatureBackgroundService $signatureBackgroundService,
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
		$certificationLevel = $this->resolveCertificationLevel($pdfContent);

		if (empty($visibleElements)) {
			return $service->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdfContent),
				$certificate,
				new SigningOptionsDto(
					metadata: $metadata,
					timestamp: $timestamp,
					certificationLevel: $certificationLevel,
					useDefaultAppearance: false,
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
		$tsaUrl = $this->appConfig->getValueString(Application::APP_ID, 'tsa_url', '');
		if (empty($tsaUrl)) {
			return null;
		}

		$username = null;
		$password = null;
		$authType = $this->appConfig->getValueString(Application::APP_ID, 'tsa_auth_type', 'none');
		if ($authType === 'basic') {
			$username = $this->appConfig->getValueString(Application::APP_ID, 'tsa_username', '') ?: null;
			$password = $this->appConfig->getValueString(Application::APP_ID, 'tsa_password', '') ?: null;
		}

		return new TimestampOptionsDto(
			tsaUrl: $tsaUrl,
			username: $username,
			password: $password,
		);
	}

	private function resolveCertificationLevel(string $pdfContent): ?CertificationLevel {
		// The stored level overrides later administrator changes. An explicit 0
		// must not fall back to a newly enabled global certification level.
		$stored = $this->getDocMdpLevel();
		if ($stored === null && !$this->docMdpConfigService->isEnabled()) {
			return null;
		}
		$resolved = $stored ?? $this->docMdpConfigService->getLevel();
		if (!$resolved->isCertifying()) {
			return null;
		}

		// DocMDP values mirror CertificationLevel: 1=NoChanges, 2=FormFilling, 3=FormFillAndAnnotations
		$level = $resolved->value;
		if ($this->hasExistingSignatures($pdfContent)) {
			return null;
		}

		return CertificationLevel::fromInt($level);
	}

	private function buildXObject(int $width, int $height, string $renderMode): SignatureAppearanceXObjectDto {
		// GRAPHIC_ONLY: only the background/signature image is shown; no text in n2.
		if ($renderMode === SignerElementsService::RENDER_MODE_GRAPHIC_ONLY) {
			return new SignatureAppearanceXObjectDto(stream: '', resources: []);
		}

		$params = $this->getSignatureParams();
		$params['ServerSignatureDate'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
			->format(\DateTimeInterface::ATOM);

		$textData = $this->signatureTextService->parse(context: $params);
		$parsed = trim((string)($textData['parsed'] ?? ''));

		$descFontSize = (float)($textData['templateFontSize'] ?? $this->signatureTextService->getTemplateFontSize());
		$descLineHeight = $descFontSize * 1.0;
		$leftPadding = max(2.0, $descFontSize * 0.15);

		$isDescriptionOnly = $renderMode === SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY;
		$textStartX = $isDescriptionOnly ? $leftPadding : ((float)$width / 2.0) + $leftPadding;
		$availableWidth = $isDescriptionOnly ? (float)$width : (float)$width / 2.0;

		$stream = '';

		// Left half: signer name as large text operators (SIGNAME_AND_DESCRIPTION only).
		// No image generation — the name is drawn directly with PDF text commands.
		if ($renderMode === SignerElementsService::RENDER_MODE_SIGNAME_AND_DESCRIPTION) {
			$commonName = !empty($params['SignerCommonName'])
				? (string)$params['SignerCommonName']
				: ($this->readCertificate()['subject']['CN'] ?? '');
			if ($commonName !== '') {
				$nameFontSize = $this->signatureTextService->getSignatureFontSize();
				$leftHalfW = (float)$width / 2.0;
				$nameLines = $this->wrapTextForPdf($commonName, $leftHalfW - $leftPadding * 2, $nameFontSize);
				$nameLineCount = count($nameLines);
				$totalNameHeight = $nameLineCount * $nameFontSize * 1.0;
				$nameStartY = ((float)$height + $totalNameHeight) / 2.0 - $nameFontSize;
				$nameStartY = max(0.0, $nameStartY);
				$nameY = $nameStartY;
				$estimatedCharWidth = $nameFontSize * 0.52;
				foreach ($nameLines as $nameLine) {
					$lineWidth = mb_strlen($nameLine, 'UTF-8') * $estimatedCharWidth;
					$nameX = max($leftPadding, ($leftHalfW - $lineWidth) / 2.0);
					$escaped = $this->escapePdfText($nameLine);
					$stream .= "BT\n";
					$stream .= sprintf("/F1 %.2F Tf\n", $nameFontSize);
					$stream .= "0 0 0 rg\n";
					$stream .= sprintf("%.2F %.2F Td\n", $nameX, $nameY);
					$stream .= sprintf("(%s) Tj\n", $escaped);
					$stream .= "ET\n";
					$nameY -= $nameFontSize * 1.0;
				}
			}
		}

		// Right half (or full width): description text.
		$currentY = (float)$height - $descFontSize - 2.0;
		foreach (explode(PHP_EOL, $parsed) as $line) {
			$wrappedLines = $this->wrapTextForPdf($line, $availableWidth, $descFontSize);
			foreach ($wrappedLines as $wrappedLine) {
				if ($currentY < 0) {
					break 2;
				}
				$escaped = $this->escapePdfText($wrappedLine);
				$stream .= "BT\n";
				$stream .= sprintf("/F1 %.2F Tf\n", $descFontSize);
				$stream .= "0 0 0 rg\n";
				$stream .= sprintf("%.2F %.2F Td\n", $textStartX, $currentY);
				$stream .= sprintf("(%s) Tj\n", $escaped);
				$stream .= "ET\n";
				$currentY -= $descLineHeight;
			}
		}

		return new SignatureAppearanceXObjectDto(
			stream: $stream,
			resources: [
				'Font' => [
					'F1' => [
						'Type' => '/Font',
						'Subtype' => '/Type1',
						'BaseFont' => '/Helvetica',
						'Encoding' => '/WinAnsiEncoding',
					],
				],
			],
		);
	}

	/**
	 * @return string[]
	 */
	private function wrapTextForPdf(string $line, float $availableWidth, float $fontSize): array {
		$trimmed = \Normalizer::normalize(trim($line));
		if ($trimmed === false) {
			throw new \InvalidArgumentException('Signature stamp contains invalid UTF-8.');
		}
		if ($trimmed === '') {
			return [''];
		}

		$estimatedCharWidth = max(1.0, $fontSize * 0.52);
		$maxChars = max(1, (int)floor($availableWidth / $estimatedCharWidth));
		if (mb_strlen($trimmed, 'UTF-8') <= $maxChars) {
			return [$trimmed];
		}

		$result = [];
		$current = '';
		foreach (preg_split('/\s+/', $trimmed) ?: [] as $word) {
			if ($word === '') {
				continue;
			}

			$candidate = $current === '' ? $word : $current . ' ' . $word;
			if (mb_strlen($candidate, 'UTF-8') <= $maxChars) {
				$current = $candidate;
				continue;
			}

			if ($current !== '') {
				$result[] = $current;
				$current = '';
			}

			while (mb_strlen($word, 'UTF-8') > $maxChars) {
				$result[] = mb_substr($word, 0, $maxChars, 'UTF-8');
				$word = mb_substr($word, $maxChars, null, 'UTF-8');
			}

			$current = $word;
		}

		if ($current !== '') {
			$result[] = $current;
		}

		return $result;
	}

	private function escapePdfText(string $value): string {
		$encoded = mb_convert_encoding($value, 'Windows-1252', 'UTF-8');
		if (mb_convert_encoding($encoded, 'UTF-8', 'Windows-1252') !== $value) {
			throw new \InvalidArgumentException(
				'Signature stamp contains characters that cannot be represented by WinAnsiEncoding.',
			);
		}

		$encoded = str_replace('\\', '\\\\', $encoded);
		$encoded = str_replace('(', '\\(', $encoded);
		$encoded = str_replace(')', '\\)', $encoded);

		return $encoded;
	}
}
