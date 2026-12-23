<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\ExternalSigningFooterFailedException;
use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Signature\ExistingSignatures;
use OCA\Libresign\Service\Signature\FooterStamper;
use Psr\Log\LoggerInterface;

final class SourceFooter {
	public function __construct(
		private FooterStamper $footerStamper,
		private SignRequestMapper $signRequests,
		private FooterPolicyResolver $footerPolicies,
		private LoggerInterface $logger,
	) {
	}

	public function addTo(DocumentRevision $source, FileEntity $document): string {
		if (!$this->receivesFooter($source, $document)) {
			return $source->pdf;
		}
		$signers = $this->signRequests->getByFileId((int)$document->getId());
		try {
			$pdfWithFooter = $this->footerStamper->stamp($source->pdf, $source->node, $document, $signers);
		} catch (\Throwable $exception) {
			throw new ExternalSigningFooterFailedException('The footer could not be added', 0, $exception);
		}
		try {
			PreparedStateCodec::assertSourceSize(strlen($pdfWithFooter));
		} catch (ExternalSigningPreparationTooLargeException $exception) {
			$this->logger->warning('The document exceeds the external signing limit only after the footer is added', [
				'sourceBytes' => strlen($source->pdf),
				'bytesWithFooter' => strlen($pdfWithFooter),
			]);
			throw $exception;
		}
		return $pdfWithFooter;
	}

	public function describe(DocumentRevision $source, FileEntity $document): string {
		$footerPolicy = $this->footerPolicies->valueFor($document);
		if (!FooterPolicyValue::isEnabled($footerPolicy) || !$this->receivesFooter($source, $document)) {
			return '';
		}
		$signerIds = array_map(static fn (SignRequest $signer): int => (int)$signer->getId(),
			$this->signRequests->getByFileId((int)$document->getId()));
		sort($signerIds);
		return hash('sha256', json_encode([$footerPolicy, $signerIds], JSON_THROW_ON_ERROR));
	}

	private function receivesFooter(DocumentRevision $source, FileEntity $document): bool {
		return !$document->getSignedNodeId() && !ExistingSignatures::areIn($source->pdf);
	}
}
