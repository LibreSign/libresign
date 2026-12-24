<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Exception\UnsignedPdfException;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureExtractor;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;

final class ExistingSignatures {
	public static function areIn(string $pdfContent): bool {
		$inventory = (new PdfSignatureInventoryReader())->readFromString($pdfContent);
		if ($inventory->isConclusive) {
			return $inventory->activeSignatureCount > 0
				|| ($inventory->orphanedSignatureCount > 0 && self::anySignatureOfAFieldCoversTheDocument($pdfContent));
		}
		return (bool)preg_match('/\/ByteRange\s*\[|\/Type\s*\/Sig\b|\/DocMDP\b|\/Perms\b/', $pdfContent);
	}

	private static function anySignatureOfAFieldCoversTheDocument(string $pdfContent): bool {
		try {
			$signatures = (new PdfSignatureExtractor())->extractFromString($pdfContent);
		} catch (UnsignedPdfException) {
			return false;
		}
		foreach ($signatures as $signature) {
			$range = $signature->metadata->range;
			$contentsStart = $signature->metadata->contentsOffset - 1;
			if ($signature->metadata->field !== null && $range !== null && $range['offset1'] === 0 && $range['length1'] === $contentsStart
				&& $range['offset2'] === strpos($pdfContent, '>', $contentsStart) + 1
				&& $range['length2'] > $range['offset2'] && $range['length2'] <= strlen($pdfContent)) {
				return true;
			}
		}
		return false;
	}
}
