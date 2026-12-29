<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningFooterFailedException;
use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Signature\FooterStamper;
use OCA\Libresign\Service\Signing\External\DocumentRevision;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Service\Signing\External\SourceFooter;
use OCP\Files\File;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SourceFooterTest extends TestCase {
	private const string FIXTURES = __DIR__ . '/../../../../fixtures/pdfs/';

	private FooterHandler&MockObject $footerHandler;
	/** @var array<string, mixed> */
	private array $templateVars = [];
	private Pdf&MockObject $pdf;
	private LoggerInterface&MockObject $logger;
	private FileEntity $document;
	/** @var list<string> */
	private array $temporaryFiles = [];

	#[\Override]
	protected function setUp(): void {
		$this->footerHandler = $this->createMock(FooterHandler::class);
		$this->footerHandler->method('getMetadata')->willReturn(['d' => [['w' => 595, 'h' => 842]]]);
		$this->footerHandler->method('setTemplateVar')->willReturnCallback(
			function (string $name, mixed $value): FooterHandler {
				$this->templateVars[$name] = $value;
				return $this->footerHandler;
			}
		);
		$this->pdf = $this->createMock(Pdf::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->document = new FileEntity();
		$this->document->setId(7);
		$this->document->setUuid('document-uuid');
		$this->document->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$this->storePolicy('{"enabled":true}');
	}

	#[\Override]
	protected function tearDown(): void {
		array_map(unlink(...), $this->temporaryFiles);
	}

	public function testTheFirstSignatureReceivesTheFooter(): void {
		$this->footerHandler->method('getFooter')->willReturn('%PDF-footer');
		$this->pdf->method('applyStamp')->willReturn('%PDF-with-footer');

		$source = $this->source('small_valid.pdf');
		$signers = [$this->signer(1, 'Ann')];
		$mapper = $this->createMock(SignRequestMapper::class);
		$mapper->expects(self::once())->method('getByFileId')->with(7)->willReturn($signers);
		$prepared = $this->footer(mapper: $mapper)->prepare($source, $this->document);

		self::assertSame([['displayName' => 'Ann', 'signed' => null]], $this->templateVars['signers']);
		self::assertSame('%PDF-with-footer', $prepared['pdf']);
		self::assertSame($this->footer($signers)->describe($source, $this->document), $prepared['description']);
	}

	public function testDisabledFooterSkipsSignerAndMetadataLookups(): void {
		$this->storePolicy('{"enabled":false}');
		$source = $this->source('small_valid.pdf');
		$mapper = $this->createMock(SignRequestMapper::class);
		$mapper->expects(self::never())->method('getByFileId');
		$this->footerHandler->expects(self::never())->method('getMetadata');

		self::assertSame(['pdf' => $source->pdf, 'description' => ''], $this->footer(mapper: $mapper)->prepare($source, $this->document));
	}

	public function testADocumentWithASignedFileKeepsTheFooterItAlreadyHas(): void {
		$this->document->setSignedNodeId(99);
		$this->footerHandler->expects(self::never())->method('getFooter');
		$source = $this->source('small_valid.pdf');

		self::assertSame(['pdf' => $source->pdf, 'description' => ''], $this->footer()->prepare($source, $this->document));
	}

	public function testAPdfThatArrivedSignedIsNotChanged(): void {
		$this->footerHandler->expects(self::never())->method('getFooter');
		$source = $this->source('small_valid-signed.pdf');

		self::assertSame(['pdf' => $source->pdf, 'description' => ''], $this->footer()->prepare($source, $this->document));
	}

	/** @return array<string, array{string, \Throwable}> */
	public static function failures(): array {
		return [
			'template refused' => ['getFooter', new LibresignException('The template is not supported')],
			'footer that could not be rendered' => ['getFooter', new \ErrorException('Rendering failed')],
			'PHP error while rendering' => ['getFooter', new \TypeError('A value of the footer is invalid')],
			'stamp that failed' => ['applyStamp', new \RuntimeException('Failed to merge the PDF with the footer.')],
		];
	}

	#[DataProvider('failures')]
	public function testAFooterThatFailsIsReportedWithItsCause(string $failingStep, \Throwable $failure): void {
		if ($failingStep === 'getFooter') {
			$this->footerHandler->method('getFooter')->willThrowException($failure);
		} else {
			$this->footerHandler->method('getFooter')->willReturn('%PDF-footer');
			$this->pdf->method('applyStamp')->willThrowException($failure);
		}

		try {
			$this->footer()->prepare($this->source('small_valid.pdf'), $this->document);
			self::fail('The document must not be prepared without its footer');
		} catch (ExternalSigningFooterFailedException $exception) {
			self::assertSame($failure->getMessage(), $exception->getPrevious()?->getMessage());
		}
	}

	public function testADocumentThatExceedsTheLimitWithTheFooterIsRefused(): void {
		$this->footerHandler->method('getFooter')->willReturn('%PDF-footer');
		$this->pdf->method('applyStamp')->willReturn(str_repeat('x', PreparedStateCodec::MAX_SOURCE_BYTES + 1));

		$source = $this->source('small_valid.pdf');
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('footer'), [
			'sourceBytes' => strlen($source->pdf),
			'bytesWithFooter' => PreparedStateCodec::MAX_SOURCE_BYTES + 1,
		]);

		$this->expectException(ExternalSigningPreparationTooLargeException::class);
		$this->footer()->prepare($source, $this->document);
	}

	public function testThePolicyIsDescribedOnlyWhenTheDocumentReceivesTheFooter(): void {
		$source = $this->source('small_valid.pdf');
		$enabled = $this->footer()->describe($source, $this->document);
		$this->storePolicy('{"enabled":true,"writeQrcodeOnFooter":false}');
		$changed = $this->footer()->describe($source, $this->document);
		$this->storePolicy('{"enabled":false}');
		$disabled = $this->footer()->describe($source, $this->document);
		$this->storePolicy('{"enabled":true}');

		self::assertNotSame('', $enabled);
		self::assertNotSame($enabled, $changed);
		self::assertSame('', $disabled);
		self::assertSame($enabled, $this->footer()->describe($source, $this->document));
		self::assertSame('', $this->footer()->describe($this->source('small_valid-signed.pdf'), $this->document));
		$this->document->setSignedNodeId(99);
		self::assertSame('', $this->footer()->describe($source, $this->document));
	}

	public function testAnotherSetOfSignersIsDescribedDifferently(): void {
		$source = $this->source('small_valid.pdf');
		$onlyAnn = $this->footer([$this->signer(1, 'Ann')])->describe($source, $this->document);

		self::assertNotSame($onlyAnn, $this->footer([$this->signer(1, 'Ann'), $this->signer(2, 'Bob')])->describe($source, $this->document));
		self::assertSame($onlyAnn, $this->footer([$this->signer(1, 'Ann Smith')])->describe($source, $this->document));
	}

	private function signer(int $id, string $displayName): SignRequest {
		$signer = new SignRequest();
		$signer->setId($id);
		$signer->setDisplayName($displayName);
		return $signer;
	}

	private function storePolicy(string $footerPolicy): void {
		$this->document->setMetadata(['policy_snapshot' => [FooterPolicy::KEY => ['effectiveValue' => $footerPolicy]]]);
	}

	private function source(string $fixture): DocumentRevision {
		return new DocumentRevision($this->createMock(File::class), (string)file_get_contents(self::FIXTURES . $fixture), 'revision');
	}

	/** @param list<SignRequest> $signers */
	private function footer(array $signers = [], ?SignRequestMapper $mapper = null): SourceFooter {
		$temporaryFiles = $this->createMock(ITempManager::class);
		$temporaryFiles->method('getTemporaryFile')->willReturnCallback(
			fn (): string => $this->temporaryFiles[] = (string)tempnam(sys_get_temp_dir(), 'source-footer-'));
		if (!$mapper instanceof SignRequestMapper) {
			$mapper = $this->createMock(SignRequestMapper::class);
			$mapper->method('getByFileId')->with(7)->willReturn($signers);
		}
		$footerPolicies = new FooterPolicyResolver($this->createMock(FileMapper::class), $this->createMock(PolicyService::class));

		return new SourceFooter(
			new FooterStamper($this->footerHandler, $footerPolicies, $this->pdf, $temporaryFiles, $this->createMock(LoggerInterface::class)),
			$mapper,
			$footerPolicies,
			$this->logger,
		);
	}
}
