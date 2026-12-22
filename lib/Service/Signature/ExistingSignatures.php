<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;

final class ExistingSignatures {
	public static function areIn(string $pdfContent): bool {
		$inventory = (new PdfSignatureInventoryReader())->readFromString($pdfContent);
		if ($inventory->isConclusive) {
			return $inventory->activeSignatureCount > 0;
		}
		return (bool)preg_match('/\/ByteRange\s*\[|\/Type\s*\/Sig\b|\/DocMDP\b|\/Perms\b/', $pdfContent);
	}
}
