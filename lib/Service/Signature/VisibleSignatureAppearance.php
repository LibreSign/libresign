<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceDto;

final class VisibleSignatureAppearance {
	public function __construct(
		private SignatureTextService $signatureText,
		private SignatureStampAppearanceBuilder $stamp,
		private SignatureBackgroundService $background,
	) {
	}

	/** @param array<string, mixed> $stampContext */
	public function create(FileElement $fileElement, array $stampContext, string $signatureImagePath, ?string $fallbackCommonName): SignatureAppearanceDto {
		$left = (float)($fileElement->getLlx() ?? 0);
		$bottom = (float)($fileElement->getLly() ?? 0);
		$right = (float)$fileElement->getUrx();
		$top = (float)$fileElement->getUry();
		$width = (int)($right - $left);
		$height = (int)($top - $bottom);
		$pageIndex = max(0, $fileElement->getPage() - 1);
		$pageHeight = $this->pageHeight($stampContext['PageDimensions'] ?? [], $pageIndex);
		$renderMode = $this->signatureText->getRenderMode();
		$usesImage = in_array($renderMode, [SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION, SignerElementsService::RENDER_MODE_GRAPHIC_ONLY], true)
			&& $signatureImagePath !== '' && is_file($signatureImagePath);

		return new SignatureAppearanceDto(
			backgroundImagePath: $this->background->isEnabled() ? $this->background->getImagePath() : null,
			rect: [$left, $pageHeight - $top, $right, $pageHeight - $bottom],
			page: $pageIndex,
			xObject: $this->stamp->buildXObject(
				width: $width,
				height: $height,
				renderMode: $renderMode,
				context: $stampContext,
				fallbackCommonName: $fallbackCommonName,
			),
			signatureImagePath: $usesImage ? $signatureImagePath : null,
			signatureImageFrame: $usesImage && $renderMode === SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION
				? [0.0, 0.0, (float)$width / 2.0, (float)$height]
				: null,
		);
	}

	private function pageHeight(array $pageDimensions, int $pageIndex): float {
		$pageHeight = $pageDimensions[$pageIndex]['h'] ?? null;
		if (!is_numeric($pageHeight) || (float)$pageHeight <= 0.0) {
			throw new \RuntimeException(sprintf('Missing or invalid PageDimensions for page index %d.', $pageIndex));
		}
		return (float)$pageHeight;
	}
}
