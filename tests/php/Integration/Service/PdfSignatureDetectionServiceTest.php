<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Handler\SignEngine\SignEngineFactory;
use OCA\Libresign\Service\PdfSignatureDetectionService;
use OCA\Libresign\Tests\Fixtures\PdfFixture;
use OCA\Libresign\Tests\Fixtures\PdfFixtureCatalog;
use OCA\Libresign\Tests\Fixtures\PdfGenerator;
use OCA\Libresign\Tests\Integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

class PdfSignatureDetectionServiceTest extends TestCase {
	private function getService(): PdfSignatureDetectionService {
		return new PdfSignatureDetectionService(
			\OCP\Server::get(SignEngineFactory::class),
			\OCP\Server::get(LoggerInterface::class)
		);
	}

	public static function pdfContentProvider(): array {
		$catalog = new PdfFixtureCatalog();

		$signedFixture = $catalog->getByFilename('small_valid-signed.pdf');
		$signedPdf = $signedFixture instanceof PdfFixture ? file_get_contents($signedFixture->getFilePath()) : '';

		$unsignedFixture = $catalog->getByFilename('small_valid.pdf');
		$unsignedPdf = $unsignedFixture instanceof PdfFixture ? file_get_contents($unsignedFixture->getFilePath()) : '';

		return [
			'signed PDF from catalog' => [fn (): string|false => $signedPdf, true],
			'unsigned PDF from catalog' => [fn (): string|false => $unsignedPdf, false],
			'synthetic PDF with DocMDP level 1' => [fn (): string => PdfGenerator::createPdfWithDocMdp(1), false],
			'synthetic PDF with DocMDP level 2' => [fn (): string => PdfGenerator::createPdfWithDocMdp(2), false],
			'synthetic PDF with DocMDP level 3' => [fn (): string => PdfGenerator::createPdfWithDocMdp(3), false],
			'synthetic minimal PDF unsigned' => [PdfGenerator::createMinimalPdf(...), false],
			'empty string' => [fn (): string => '', false],
			'invalid content' => [fn (): string => 'not a valid pdf content', false],
		];
	}

	#[DataProvider('pdfContentProvider')]
	public function testHasSignatures(callable $pdfProvider, bool $expected): void {
		$result = $this->getService()->hasSignatures($pdfProvider());
		$this->assertSame($expected, $result);
	}
}
