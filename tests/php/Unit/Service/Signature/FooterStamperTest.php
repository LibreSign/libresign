<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signature;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\FooterStampUnavailableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Signature\FooterStamper;
use OCP\Files\File;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FooterStamperTest extends TestCase {
	private const string DOCUMENT = '%PDF-document';
	private const string STORED_POLICY = '{"enabled":true}';

	private FooterHandler&MockObject $footerHandler;
	private Pdf&MockObject $pdf;
	private LoggerInterface&MockObject $logger;
	/** @var list<string> */
	private array $temporaryFiles = [];

	#[\Override]
	protected function setUp(): void {
		$this->footerHandler = $this->createMock(FooterHandler::class);
		$this->footerHandler->method('getMetadata')->willReturn(['d' => [['w' => 595, 'h' => 842]]]);
		$this->pdf = $this->createMock(Pdf::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	#[\Override]
	protected function tearDown(): void {
		array_map(unlink(...), $this->temporaryFiles);
	}

	public function testTheFooterOfTheRequestIsStampedOnTheDocument(): void {
		$templateVariables = [];
		$this->footerHandler->method('setTemplateVar')->willReturnCallback(function (string $name, mixed $value) use (&$templateVariables): FooterHandler {
			$templateVariables[$name] = $value;
			return $this->footerHandler;
		});
		$this->footerHandler->expects(self::once())->method('setPolicyValue')->with(self::STORED_POLICY)->willReturnSelf();
		$this->footerHandler->expects(self::once())->method('getFooter')->with([['w' => 595, 'h' => 842]])->willReturn('%PDF-footer');
		$this->pdf->expects(self::once())->method('applyStamp')->willReturnCallback(
			static fn (string $input, string $stamp): string => file_get_contents($input) . '+' . file_get_contents($stamp));

		self::assertSame('%PDF-document+%PDF-footer', $this->stamp());
		self::assertSame([
			'uuid' => 'document-uuid',
			'signers' => [
				['displayName' => 'Pending signer', 'signed' => null],
				['displayName' => 'Previous signer', 'signed' => '2026-12-01T10:00:00+00:00'],
			],
		], $templateVariables);
	}

	public function testADisabledFooterKeepsTheDocument(): void {
		$this->footerHandler->method('setTemplateVar')->willReturnSelf();
		$this->footerHandler->method('getFooter')->willReturn('');
		$this->pdf->expects(self::never())->method('applyStamp');

		self::assertSame(self::DOCUMENT, $this->stamp());
	}

	public function testAServerWithoutTheStampProgramKeepsTheDocumentAndWarns(): void {
		$this->failToStampWith(new FooterStampUnavailableException('PDFtk path not set.'));
		$this->logger->expects(self::once())->method('warning');

		self::assertSame(self::DOCUMENT, $this->stamp());
	}

	public function testAStampThatFailsIsReported(): void {
		$failure = new \RuntimeException('Failed to merge the PDF with the footer.');
		$this->failToStampWith($failure);

		try {
			$this->stamp();
			self::fail('A failed stamp must be reported');
		} catch (LibresignException $exception) {
			self::assertSame($failure->getMessage(), $exception->getMessage());
			self::assertSame($failure, $exception->getPrevious());
		}
	}

	private function failToStampWith(\Throwable $failure): void {
		$this->footerHandler->method('setTemplateVar')->willReturnSelf();
		$this->footerHandler->method('getFooter')->willReturn('%PDF-footer');
		$this->pdf->method('applyStamp')->willThrowException($failure);
	}

	private function stamp(): string {
		$temporaryFiles = $this->createMock(ITempManager::class);
		$temporaryFiles->method('getTemporaryFile')->willReturnCallback(
			fn (): string => $this->temporaryFiles[] = (string)tempnam(sys_get_temp_dir(), 'footer-stamper-'));
		$document = new FileEntity();
		$document->setUuid('document-uuid');
		$document->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$document->setMetadata(['policy_snapshot' => [FooterPolicy::KEY => ['effectiveValue' => self::STORED_POLICY]]]);
		$pendingSigner = new SignRequest();
		$pendingSigner->setDisplayName('Pending signer');
		$previousSigner = new SignRequest();
		$previousSigner->setDisplayName('Previous signer');
		$previousSigner->setSigned(new \DateTime('2026-12-01T10:00:00+00:00'));

		return (new FooterStamper(
			$this->footerHandler,
			new FooterPolicyResolver($this->createMock(FileMapper::class), $this->createMock(PolicyService::class)),
			$this->pdf,
			$temporaryFiles,
			$this->logger,
		))->stamp(self::DOCUMENT, $this->createMock(File::class), $document, [$pendingSigner, $previousSigner]);
	}
}
