<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signature;

use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Service\Signature\Exception\ExternalSigningException;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestampAuthority;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestamps;
use OCA\Libresign\Tests\Integration\TestCase;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\DocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\DocumentTimestampApplier;
use PHPUnit\Framework\Attributes\DataProvider;

final class DocumentTimestamperTest extends TestCase {
	use SyntheticTimestamps;

	private SyntheticTimestampAuthority $authority;
	private string $pdf;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->authority = new SyntheticTimestampAuthority();
		$this->pdf = (string)file_get_contents(dirname(__DIR__, 3) . '/fixtures/pdfs/small_valid.pdf');
	}

	public function testNothingIsRequestedWhileNoTimestampAuthorityIsConfigured(): void {
		self::assertNull($this->timestamper($this->authority)->request($this->pdf));
		self::assertSame(0, $this->authority->calls);
	}

	public function testTheTimestampCoversTheWholeSignedPdfWithoutChangingIt(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);

		$documentTimestamp = $timestamper->request($this->pdf);
		self::assertNotNull($documentTimestamp);
		$stamped = $timestamper->append($this->pdf, $documentTimestamp);

		self::assertTrue($stamped === $this->pdf . $documentTimestamp);
		$signatures = (new PdfSignatureInventoryReader())->readFromString($stamped)->activeSignatures;
		self::assertCount(1, $signatures);
		self::assertTrue($signatures[0]->isDocumentTimestamp);
		self::assertSame(strlen($stamped), $signatures[0]->signedRevisionEnd);
	}

	public function testAPdfThatAlreadyHasATimestampCanReceiveAnother(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$stamped = $this->pdf . $timestamper->request($this->pdf);

		$twiceStamped = $stamped . $timestamper->request($stamped);

		self::assertSame(2, (new PdfSignatureInventoryReader())->readFromString($twiceStamped)->activeSignatureCount);
	}

	public function testAnUnreachableAuthorityIsReportedAsUnavailable(): void {
		$this->timestampUrl = 'http://127.0.0.1:1';

		$this->expectException(ExternalSigningTimestampUnavailableException::class);
		$this->timestamper()->request($this->pdf);
	}

	public function testATokenForOtherContentIsNotAccepted(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$this->authority->stampsOtherContent = true;

		$this->expectException(ExternalSigningTimestampUnavailableException::class);
		$this->timestamper($this->authority)->request($this->pdf);
	}

	/** @return array<string, array{\Closure(string, string): string}> */
	public static function unacceptableResults(): array {
		return [
			'the signed PDF was rewritten' => [static fn (string $signedPdf, string $stampedPdf): string => '%PDF-1.7' . substr($stampedPdf, 8)],
			'no timestamp was added' => [static fn (string $signedPdf, string $stampedPdf): string => $signedPdf],
			'something follows the timestamp' => [static fn (string $signedPdf, string $stampedPdf): string => $stampedPdf . "\n%trailing"],
		];
	}

	#[DataProvider('unacceptableResults')]
	public function testAResultThatIsNotTheSignedPdfPlusOneTimestampIsNotAccepted(\Closure $alter): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$applier = new class(new DocumentTimestampApplier(timestampTokenProvider: $this->authority), $alter) implements DocumentTimestampApplierInterface {
			public function __construct(
				private DocumentTimestampApplier $applier,
				private \Closure $alter,
			) {
			}

			#[\Override]
			public function apply(string $signedPdfContent, TimestampOptionsDto $options): string {
				return ($this->alter)($signedPdfContent, $this->applier->apply($signedPdfContent, $options));
			}
		};

		$this->expectException(ExternalSigningTimestampUnavailableException::class);
		$this->timestamper(applier: $applier)->request($this->pdf);
	}

	public function testAStoredTimestampIsNotAppendedToAnotherPdf(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$documentTimestamp = (string)$timestamper->request($this->pdf);

		$this->expectException(ExternalSigningException::class);
		$timestamper->append(str_replace('%PDF-1.', '%PDF-2.', $this->pdf), $documentTimestamp);
	}
}
