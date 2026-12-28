<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureMissingException;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureOutdatedException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\Signature\SignatureImage;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\Signing\External\AuthorizedRequest;
use OCA\Libresign\Service\Signing\External\VisibleSignature;
use OCA\Libresign\Service\TemporarySignatureImageService;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File as NextcloudFile;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class VisibleSignatureTest extends TestCase {
	private const int FILE_ELEMENT_ID = 31;
	private const int IMAGE_NODE_ID = 42;

	private VisibleElementValidator&MockObject $validator;
	private SignerElementsService&MockObject $signerElements;
	private FolderService&MockObject $folders;
	private SessionService&MockObject $session;
	private string $temporaryPath;
	private bool $hasField = true;
	private bool $drawsSignature = true;

	#[\Override]
	protected function setUp(): void {
		$this->validator = $this->createMock(VisibleElementValidator::class);
		$this->signerElements = $this->createMock(SignerElementsService::class);
		$this->folders = $this->createMock(FolderService::class);
		$this->session = $this->createMock(SessionService::class);
		$this->temporaryPath = (string)tempnam(sys_get_temp_dir(), 'ls-visible-');
	}

	#[\Override]
	protected function tearDown(): void {
		@unlink($this->temporaryPath);
	}

	public function testASignerWithoutAFieldHasNoVisibleSignature(): void {
		$this->hasField = false;

		self::assertNull($this->select([]));
	}

	public function testTheDrawnSignatureIsBoundToItsField(): void {
		$image = $this->createMock(NextcloudFile::class);
		$image->method('getContent')->willReturn('drawn-signature');
		$this->folders->method('getFileByNodeId')->with(self::IMAGE_NODE_ID)->willReturn($image);
		$this->validator->expects($this->once())->method('validateVisibleElementsRelation');

		$selected = $this->select([['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID]]);

		self::assertSame(self::FILE_ELEMENT_ID, $selected?->getFileElement()->getId());
		self::assertStringEqualsFile($selected?->getTempFile(), 'drawn-signature');
	}

	public function testTheDrawingIsReadFromTheRequestBeingSignedEvenIfTheBrowserOpenedAnotherOneLater(): void {
		$requestInTheBrowser = 'request-opened-later';
		$this->session->method('followSignRequest')->willReturnCallback(function (string $uuid) use (&$requestInTheBrowser): void {
			$requestInTheBrowser = $uuid;
		});
		$this->validator->expects($this->once())->method('validateVisibleElementsRelation')
			->willReturnCallback(function () use (&$requestInTheBrowser): void {
				self::assertSame('request-being-signed', $requestInTheBrowser);
			});
		$image = $this->createMock(NextcloudFile::class);
		$image->method('getContent')->willReturn('drawn-signature');
		$this->folders->method('getFileByNodeId')->willReturn($image);

		$this->select([['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID]]);
	}

	public function testMovingTheSameFieldBeforePreparationInvalidatesTheDisplayedPosition(): void {
		$this->expectException(ExternalSigningVisibleSignatureOutdatedException::class);
		$this->select([['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID]], self::FILE_ELEMENT_ID . ':1:10:20:30:40');
	}

	public function testAnUnexpectedTextOnlyFieldIsRejected(): void {
		$this->drawsSignature = false;
		$this->expectException(ExternalSigningVisibleSignatureOutdatedException::class);
		$this->select([], '');
	}

	public function testAStampWithoutADrawingNeedsNothingFromTheSigner(): void {
		$this->drawsSignature = false;

		$selected = $this->select([]);

		self::assertSame(self::FILE_ELEMENT_ID, $selected?->getFileElement()->getId());
		self::assertSame('', $selected?->getTempFile());
	}

	public function testTheDrawingIsAskedWhenTheSignerSentNone(): void {
		$this->folders->expects($this->never())->method('getFileByNodeId');

		$this->expectException(ExternalSigningVisibleSignatureMissingException::class);
		$this->select([]);
	}

	public function testADrawingThatNoLongerExistsIsAskedAgain(): void {
		$this->folders->method('getFileByNodeId')->willThrowException(new \RuntimeException());
		$this->signerElements->method('getElementsFromSession')->willReturn([]);

		$this->expectException(ExternalSigningVisibleSignatureMissingException::class);
		$this->select([['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID]]);
	}

	/** @return array<string, array{array<array-key, mixed>}> */
	public static function malformedElements(): array {
		return [
			'not a list of elements' => [['documentElementId' => self::FILE_ELEMENT_ID]],
			'text as the field' => [[['documentElementId' => '31', 'profileNodeId' => self::IMAGE_NODE_ID]]],
			'no field' => [[['profileNodeId' => self::IMAGE_NODE_ID]]],
			'text as the drawing' => [[['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => '42']]],
			'more than one element' => [[
				['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID],
				['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => 43],
			]],
		];
	}

	/** @param array<array-key, mixed> $elements */
	#[DataProvider('malformedElements')]
	public function testMalformedElementsAreRefusedBeforeReadingAnyFile(array $elements): void {
		$this->folders->expects($this->never())->method('getFileByNodeId');

		$this->expectException(\InvalidArgumentException::class);
		$this->select($elements);
	}

	/** @return array<string, array{bool}> */
	public static function fieldsChangedAfterThePageWasOpened(): array {
		return [
			'replaced by another field' => [true],
			'removed' => [false],
		];
	}

	#[DataProvider('fieldsChangedAfterThePageWasOpened')]
	public function testAFieldThatIsNoLongerInTheDocumentIsReportedAsOutdated(bool $hasField): void {
		$this->hasField = $hasField;
		$this->folders->expects($this->never())->method('getFileByNodeId');

		$this->expectException(ExternalSigningVisibleSignatureOutdatedException::class);
		$this->select([['documentElementId' => 99, 'profileNodeId' => self::IMAGE_NODE_ID]]);
	}

	/** @return array<string, array{\Exception}> */
	public static function refusals(): array {
		return [
			'drawing of someone else' => [new LibresignException('Field does not belong to user')],
			'unknown field' => [new DoesNotExistException('')],
		];
	}

	#[DataProvider('refusals')]
	public function testADrawingTheUsualFlowRefusesIsAskedAgainWithoutReadingTheImage(\Exception $refusal): void {
		$this->validator->method('validateVisibleElementsRelation')->willThrowException($refusal);
		$this->folders->expects($this->never())->method('getFileByNodeId');

		$this->expectException(ExternalSigningVisibleSignatureMissingException::class);
		$this->select([['documentElementId' => self::FILE_ELEMENT_ID, 'profileNodeId' => self::IMAGE_NODE_ID]]);
	}

	/** @param array<array-key, mixed> $elements */
	private function select(array $elements, ?string $placement = null): ?\OCA\Libresign\DataObjects\VisibleElementAssoc {
		$fileElement = new FileElement();
		$fileElement->setId(self::FILE_ELEMENT_ID);
		$fileElements = $this->createMock(FileElementMapper::class);
		$fileElements->method('getByFileIdAndSignRequestId')->with(7, 171)->willReturn($this->hasField ? [$fileElement] : []);
		$this->signerElements->method('canCreateSignature')->willReturn($this->drawsSignature);
		$temporaryFiles = $this->createMock(ITempManager::class);
		$temporaryFiles->method('getTemporaryFile')->willReturn($this->temporaryPath);
		$translations = $this->createMock(IL10N::class);
		$translations->method('t')->willReturnArgument(0);
		$file = new File();
		$file->setId(7);
		$signRequest = new SignRequest();
		$signRequest->setId(171);
		$signRequest->setUuid('request-being-signed');
		return (new VisibleSignature(
			$fileElements,
			$this->validator,
			$this->signerElements,
			new SignatureImage($this->folders, $this->signerElements, new TemporarySignatureImageService($temporaryFiles, $translations), $translations, new NullLogger()),
			$this->createMock(IUserSession::class),
			$this->session,
		))->select(new AuthorizedRequest($file, $signRequest, 'sign-request:171'), $elements, $placement ?? ($this->hasField ? self::FILE_ELEMENT_ID . ':0:0:0:0:0' : ''));
	}
}
