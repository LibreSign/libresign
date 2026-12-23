<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\ExternalSigningFooterFailedException;
use OCA\Libresign\Service\Signature\ExistingSignatures;
use OCA\Libresign\Service\Signature\FooterStamper;

final class SourceFooter {
	public function __construct(
		private FooterStamper $footerStamper,
		private SignRequestMapper $signRequests,
	) {
	}

	public function addTo(DocumentRevision $source, FileEntity $document): string {
		if (!$this->receivesFooter($source, $document)) {
			return $source->pdf;
		}
		$signers = $this->signRequests->getByFileId((int)$document->getId());
		try {
			$pdfWithFooter = $this->footerStamper->stamp($source->pdf, $source->node, $document, $signers);
		} catch (\Exception $exception) {
			throw new ExternalSigningFooterFailedException('The footer could not be added', 0, $exception);
		}
		PreparedStateCodec::assertSourceSize(strlen($pdfWithFooter));
		return $pdfWithFooter;
	}

	private function receivesFooter(DocumentRevision $source, FileEntity $document): bool {
		return !$document->getSignedNodeId() && !ExistingSignatures::areIn($source->pdf);
	}
}
