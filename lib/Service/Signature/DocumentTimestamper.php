<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Exception\ExternalSigningTimestampNotReadyException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Signature\Exception\ExternalSigningException;
use OCA\Libresign\Service\TsaValidationService;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Model\ActiveSignature;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Exception\PdfCoreException;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Service\DocumentTimestampObjectAssembler;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\Service\PdfDocumentPreparer;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\DocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\ProcessRunnerInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\DocumentTimestampApplier;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\OpenSslRfc3161TimestampTokenValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\ShellProcessRunner;

final class DocumentTimestamper {
	private const int HASH_BYTES = 32;

	public function __construct(
		private TimestampOptionsFactory $timestampOptions,
		private TsaValidationService $configuration,
		private DocumentTimestampApplierInterface $applier = new DocumentTimestampApplier(),
		private ProcessRunnerInterface $processRunner = new ShellProcessRunner(),
	) {
	}

	/**
	 * @throws ExternalSigningTimestampNotReadyException
	 * @throws ExternalSigningTimestampUnsupportedException
	 */
	public function assertReadyFor(#[\SensitiveParameter] string $pdf): void {
		if (!$this->timestampOptions->create() instanceof \OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto) {
			return;
		}
		try {
			$this->configuration->validateConfiguration();
		} catch (LibresignException $exception) {
			throw new ExternalSigningTimestampNotReadyException('The timestamp service is not ready', 0, $exception);
		}
		if (!$this->canRunOpenssl()) {
			throw new ExternalSigningTimestampNotReadyException('The server cannot run the openssl program');
		}
		$this->assertCanBeTimestamped($pdf);
	}

	private function canRunOpenssl(): bool {
		try {
			return $this->processRunner->run('openssl version')->succeeded();
		} catch (\Error) {
			return false;
		}
	}

	/** @throws ExternalSigningTimestampUnsupportedException */
	private function assertCanBeTimestamped(string $pdf): void {
		try {
			(new DocumentTimestampObjectAssembler())->assemble((new PdfDocumentPreparer())->prepare($pdf));
		} catch (SignerException|PdfCoreException $exception) {
			throw new ExternalSigningTimestampUnsupportedException('The document cannot be timestamped', 0, $exception);
		}
		if (!(new PdfSignatureInventoryReader())->readFromString($pdf)->isConclusive) {
			throw new ExternalSigningTimestampUnsupportedException('The signatures of the document cannot be read');
		}
	}

	/**
	 * @throws ExternalSigningTimestampUnavailableException
	 * @throws ExternalSigningTimestampUnsupportedException
	 */
	public function request(#[\SensitiveParameter] string $signedPdf): ?string {
		$options = $this->timestampOptions->create();
		if (!$options instanceof \OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto) {
			return null;
		}
		$this->assertCanBeTimestamped($signedPdf);
		try {
			$stampedPdf = $this->applier->apply($signedPdf, $options);
			if (!str_starts_with($stampedPdf, $signedPdf)) {
				throw new ExternalSigningException('The timestamp changed the signed document');
			}
			$this->assertAddsOneTimestamp($signedPdf, $stampedPdf);
			return hash('sha256', $stampedPdf, true) . substr($stampedPdf, strlen($signedPdf));
		} catch (SignerException|PdfCoreException|ExternalSigningException $exception) {
			throw new ExternalSigningTimestampUnavailableException('The document timestamp could not be obtained', 0, $exception);
		}
	}

	/** @throws ExternalSigningException */
	public function append(#[\SensitiveParameter] string $signedPdf, #[\SensitiveParameter] string $documentTimestamp): string {
		$stampedPdf = $signedPdf . substr($documentTimestamp, self::HASH_BYTES);
		if (!hash_equals(hash('sha256', $stampedPdf, true), substr($documentTimestamp, 0, self::HASH_BYTES))) {
			throw new ExternalSigningException('The stored timestamp does not belong to the signed document');
		}
		return $stampedPdf;
	}

	private function assertAddsOneTimestamp(string $signedPdf, string $stampedPdf): void {
		$inventoryReader = new PdfSignatureInventoryReader();
		$previous = $inventoryReader->readFromString($signedPdf);
		$current = $inventoryReader->readFromString($stampedPdf);
		$added = $current->activeSignatures[$previous->activeSignatureCount] ?? null;
		if (!$previous->isConclusive || !$current->isConclusive
			|| $current->activeSignatureCount !== $previous->activeSignatureCount + 1
			|| $this->ranges(array_slice($current->activeSignatures, 0, -1)) !== $this->ranges($previous->activeSignatures)
			|| $added === null || !$added->isDocumentTimestamp) {
			throw new ExternalSigningException('Expected exactly one new document timestamp after the existing signatures');
		}
		$this->assertCoversTheDocument($added, $stampedPdf);
	}

	/**
	 * @param list<ActiveSignature> $signatures
	 * @return list<list<array{offset:int,length:int}>>
	 */
	private function ranges(array $signatures): array {
		return array_map(static fn (ActiveSignature $signature): array => $signature->byteRanges, $signatures);
	}

	private function assertCoversTheDocument(ActiveSignature $timestamp, string $stampedPdf): void {
		[$before, $after] = [...$timestamp->byteRanges, null, null];
		if ($before === null || $after === null || count($timestamp->byteRanges) !== 2
			|| $before['offset'] !== 0 || strlen($stampedPdf) !== $after['offset'] + $after['length']) {
			throw new ExternalSigningException('The timestamp does not cover the whole document');
		}
		$paddedToken = trim(substr($stampedPdf, $before['length'], $after['offset'] - $before['length']), "<> \r\n\t");
		$token = ctype_xdigit($paddedToken) && strlen($paddedToken) % 2 === 0 ? (string)hex2bin($paddedToken) : '';
		try {
			(new OpenSslRfc3161TimestampTokenValidator())->assertValid(
				$this->withoutPadding($token),
				substr($stampedPdf, 0, $before['length']) . substr($stampedPdf, $after['offset']),
			);
		} catch (SignerException $exception) {
			throw new ExternalSigningException('The timestamp token does not match the document', 0, $exception);
		}
	}

	private function withoutPadding(string $paddedToken): string {
		$lengthOctets = ord($paddedToken[1] ?? "\0") - 0x80;
		if ($lengthOctets < 1 || $lengthOctets > 4 || strlen($paddedToken) < 2 + $lengthOctets) {
			throw new ExternalSigningException('The timestamp token is malformed');
		}
		return substr($paddedToken, 0, 2 + $lengthOctets + (int)hexdec(bin2hex(substr($paddedToken, 2, $lengthOctets))));
	}
}
