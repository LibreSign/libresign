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

	/** @return array{pdf: string, description: string} */
	public function prepare(DocumentRevision $source, FileEntity $document): array {
		[$description, $signers] = $this->snapshot($source, $document);
		if ($description === '') {
			return ['pdf' => $source->pdf, 'description' => ''];
		}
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
		return ['pdf' => $pdfWithFooter, 'description' => $description];
	}

	public function describe(DocumentRevision $source, FileEntity $document): string {
		return $this->snapshot($source, $document)[0];
	}

	/** @return array{string, array<SignRequest>} */
	private function snapshot(DocumentRevision $source, FileEntity $document): array {
		$footerPolicy = $this->footerPolicies->valueFor($document);
		if (!FooterPolicyValue::isEnabled($footerPolicy) || !$this->receivesFooter($source, $document)) {
			return ['', []];
		}
		$signers = $this->signRequests->getByFileId((int)$document->getId());
		$signerIds = array_map(static fn (SignRequest $signer): int => (int)$signer->getId(), $signers);
		sort($signerIds);
		return [hash('sha256', json_encode([$footerPolicy, $signerIds], JSON_THROW_ON_ERROR)), $signers];
	}

	private function receivesFooter(DocumentRevision $source, FileEntity $document): bool {
		return !$document->getSignedNodeId() && !ExistingSignatures::areIn($source->pdf);
	}
}
