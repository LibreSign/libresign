<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\FooterStampUnavailableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCP\Files\File;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

final class FooterStamper {
	public function __construct(
		private FooterHandler $footerHandler,
		private FooterPolicyResolver $footerPolicies,
		private Pdf $pdf,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<SignRequest> $signers
	 * @throws LibresignException
	 */
	public function stamp(string $pdfContent, File $originalFile, FileEntity $document, array $signers): string {
		$metadata = $this->footerHandler->getMetadata($originalFile, $document);
		$this->footerHandler->setPolicyValue($this->footerPolicies->valueFor($document));
		$footer = $this->footerHandler
			->setTemplateVar('uuid', $document->getUuid())
			->setTemplateVar('signers', array_map(static fn (SignRequest $signer): array => [
				'displayName' => $signer->getDisplayName(),
				'signed' => $signer->getSigned()?->format(\DateTimeInterface::ATOM),
			], $signers))
			->getFooter($metadata['d']);
		if ($footer === '') {
			return $pdfContent;
		}
		$stamp = $this->tempManager->getTemporaryFile('stamp.pdf');
		file_put_contents($stamp, $footer);
		$input = $this->tempManager->getTemporaryFile('input.pdf');
		file_put_contents($input, $pdfContent);

		try {
			return $this->pdf->applyStamp($input, $stamp);
		} catch (FooterStampUnavailableException $exception) {
			$this->logger->warning('Using original PDF because footer stamping is unavailable.', [
				'exception' => $exception,
			]);
			return $pdfContent;
		} catch (\RuntimeException|LibresignException $exception) {
			throw new LibresignException($exception->getMessage(), previous: $exception);
		}
	}
}
