<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signature;

use OCA\Libresign\Exception\ExternalSigningTimestampNotReadyException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Service\Signature\Exception\ExternalSigningException;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestampAuthority;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestamps;
use OCA\Libresign\Tests\Integration\TestCase;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\DocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\ProcessRunnerInterface;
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

		self::assertTrue(str_starts_with($stamped, $this->pdf));
		$signatures = (new PdfSignatureInventoryReader())->readFromString($stamped)->activeSignatures;
		self::assertCount(1, $signatures);
		self::assertTrue($signatures[0]->isDocumentTimestamp);
		self::assertSame(strlen($stamped), $signatures[0]->signedRevisionEnd);
	}

	public function testAPdfThatAlreadyHasATimestampCanReceiveAnother(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$stamped = $timestamper->append($this->pdf, (string)$timestamper->request($this->pdf));

		$twiceStamped = $timestamper->append($stamped, (string)$timestamper->request($stamped));

		self::assertSame(2, (new PdfSignatureInventoryReader())->readFromString($twiceStamped)->activeSignatureCount);
	}

	public function testAnUnreachableAuthorityIsReportedAsUnavailable(): void {
		$this->timestampUrl = 'http://127.0.0.1:1';

		$this->expectException(ExternalSigningTimestampUnavailableException::class);
		$this->timestamper()->request($this->pdf);
	}

	public function testAWrongAuthorityAddressIsReportedBeforeAnythingIsSigned(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$this->timestampHostUnknown = true;

		$this->expectException(ExternalSigningTimestampNotReadyException::class);
		$this->timestamper($this->authority)->assertReadyFor($this->pdf);
	}

	/** @return array<string, array{string, string, string}> */
	public static function documentsThatCannotBeTimestamped(): array {
		return [
			'an annotation written inside the page' => ['', '/Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] >>]', '<< >>'],
			'signatures that cannot be read' => ['/Perms << /DocMDP 4 0 R >>', '', '<< /Type /Sig /Filter /Adobe.PPKLite /ByteRange [0 1] /Contents <00> >>'],
		];
	}

	#[DataProvider('documentsThatCannotBeTimestamped')]
	public function testADocumentThatCannotBeTimestampedIsReportedBeforeAnythingIsSigned(string $catalog, string $page, string $object): void {
		$pdf = $this->pdfWith($catalog, $page, $object);
		$this->timestamper($this->authority)->assertReadyFor($pdf);
		$this->timestampUrl = 'https://tsa.example.org';

		$this->expectException(ExternalSigningTimestampUnsupportedException::class);
		$this->timestamper($this->authority)->assertReadyFor($pdf);
	}

	public function testADocumentThatCanBeTimestampedIsAcceptedWithoutCallingTheAuthority(): void {
		$this->timestampUrl = 'https://tsa.example.org';

		$this->timestamper($this->authority)->assertReadyFor($this->pdf);
		$this->timestamper($this->authority)->assertReadyFor($this->pdfWith('', '', '<< >>'));

		self::assertSame(0, $this->authority->calls);
	}

	#[DataProvider('documentsThatCannotBeTimestamped')]
	public function testADocumentThatCannotBeTimestampedIsNotReportedAsAnUnavailableService(string $catalog, string $page, string $object): void {
		$this->timestampUrl = 'https://tsa.example.org';

		$this->expectException(ExternalSigningTimestampUnsupportedException::class);
		$this->timestamper($this->authority)->request($this->pdfWith($catalog, $page, $object));
	}

	public function testAServerWithoutTheOpensslProgramIsNotReady(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$path = (string)getenv('PATH');
		putenv('PATH=/nonexistent');
		try {
			$this->expectException(ExternalSigningTimestampNotReadyException::class);
			$timestamper->assertReadyFor($this->pdf);
		} finally {
			putenv('PATH=' . $path);
		}
	}

	public function testAServerThatCannotRunProgramsIsNotReady(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$processRunner = $this->createMock(ProcessRunnerInterface::class);
		$processRunner->method('run')->willThrowException(new \Error('Call to undefined function exec()'));

		$this->expectException(ExternalSigningTimestampNotReadyException::class);
		$this->timestamper($this->authority, processRunner: $processRunner)->assertReadyFor($this->pdf);
	}

	private function pdfWith(string $catalog, string $page, string $object): string {
		$bodies = ["<< /Type /Catalog /Pages 2 0 R $catalog >>", '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] $page >>", $object];
		$pdf = "%PDF-1.4\n";
		$entries = '';
		foreach ($bodies as $index => $body) {
			$entries .= sprintf("%010d 00000 n \n", strlen($pdf));
			$pdf .= ($index + 1) . " 0 obj\n$body\nendobj\n";
		}
		return $pdf . "xref\n0 5\n0000000000 65535 f \n{$entries}trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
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

	public function testAStoredTimestampIsAppendedWithoutRunningAnyProgram(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$documentTimestamp = (string)$timestamper->request($this->pdf);
		$path = (string)getenv('PATH');
		putenv('PATH=/nonexistent');
		try {
			$stamped = $timestamper->append($this->pdf, $documentTimestamp);
		} finally {
			putenv('PATH=' . $path);
		}

		self::assertSame(1, (new PdfSignatureInventoryReader())->readFromString($stamped)->activeSignatureCount);
	}

	public function testAStoredTimestampIsNotAppendedToAnotherPdf(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$timestamper = $this->timestamper($this->authority);
		$documentTimestamp = (string)$timestamper->request($this->pdf);

		$this->expectException(ExternalSigningException::class);
		$timestamper->append(str_replace('%PDF-1.', '%PDF-2.', $this->pdf), $documentTimestamp);
	}
}
