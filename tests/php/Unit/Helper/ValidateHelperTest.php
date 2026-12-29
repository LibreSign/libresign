<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Helper;

use OC\User\NoUserException;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\FileTypeMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod as IdentifyMethodEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Db\UserElementMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Helper\ValidateHelper;
use OCA\Libresign\Service\DocMdp\Validator as DocMdpValidator;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\IdDocsPolicyService;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\RuntimeRequirementValidator;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\AbstractSignatureMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\RequestSignAuthorizationService;
use OCA\Libresign\Service\SequentialSigningService;
use OCA\Libresign\Service\SignerElementsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class ValidateHelperTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IL10N&MockObject $l10n;
	private SignRequestMapper&MockObject $signRequestMapper;
	private FileMapper&MockObject $fileMapper;
	private FileTypeMapper&MockObject $fileTypeMapper;
	private FileElementMapper&MockObject $fileElementMapper;
	private IdDocsMapper&MockObject $idDocsMapper;
	private UserElementMapper&MockObject $userElementMapper;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private SequentialSigningService&MockObject $sequentialSigningService;
	private SignerElementsService&MockObject $signerElementsService;
	private IMimeTypeDetector $mimeTypeDetector;
	private IdDocsPolicyService&MockObject $idDocsPolicyService;
	private IUserManager&MockObject $userManager;
	private IRootFolder&MockObject $root;
	private DocMdpValidator&MockObject $docMdpValidator;
	private RequestSignAuthorizationService&MockObject $requestSignAuthorizationService;
	private RuntimeRequirementValidator&MockObject $runtimeRequirementValidator;

	#[\Override]
	public function setUp(): void {
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->fileTypeMapper = $this->createMock(FileTypeMapper::class);
		$this->fileElementMapper = $this->createMock(FileElementMapper::class);
		$this->idDocsMapper = $this->createMock(IdDocsMapper::class);
		$this->userElementMapper = $this->createMock(UserElementMapper::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->sequentialSigningService = $this->createMock(SequentialSigningService::class);
		$this->signerElementsService = $this->createMock(SignerElementsService::class);
		$this->mimeTypeDetector = \OCP\Server::get(IMimeTypeDetector::class);
		$this->idDocsPolicyService = $this->createMock(IdDocsPolicyService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->docMdpValidator = $this->createMock(DocMdpValidator::class);
		$this->requestSignAuthorizationService = $this->createMock(RequestSignAuthorizationService::class);
		$this->runtimeRequirementValidator = $this->createMock(RuntimeRequirementValidator::class);
	}

	private function getValidateHelper(): ValidateHelper {
		$validateHelper = new ValidateHelper(
			$this->l10n,
			$this->signRequestMapper,
			$this->fileMapper,
			$this->fileTypeMapper,
			$this->fileElementMapper,
			$this->idDocsMapper,
			$this->userElementMapper,
			$this->identifyMethodService,
			$this->sequentialSigningService,
			$this->signerElementsService,
			$this->mimeTypeDetector,
			$this->idDocsPolicyService,
			$this->userManager,
			$this->root,
			$this->docMdpValidator,
			$this->requestSignAuthorizationService,
			$this->runtimeRequirementValidator,
		);
		return $validateHelper;
	}

	#[DataProvider('signatureMethodWithStoredCodeCases')]
	public function testValidateCredentialsUsesStoredIdentifyMethodForSignatureMethod(
		string $signatureMethod,
		string $identifyMethod,
		string $storedValue,
		string $givenValue,
	): void {
		$storedEntity = new IdentifyMethodEntity();
		$storedEntity->setIdentifierValue($storedValue);
		$stored = $this->createMock(IIdentifyMethod::class);
		$stored->method('getEntity')->willReturn($storedEntity);
		$stored->expects($this->once())->method('setCodeSentByUser')->with('123456');
		$stored->expects($this->once())->method('validateToSign');

		$newEntity = new IdentifyMethodEntity();
		$newEntity->setIdentifierValue($givenValue);
		$withoutStoredCode = $this->createMock(IIdentifyMethod::class);
		$withoutStoredCode->method('getEntity')->willReturn($newEntity);
		$withoutStoredCode->method('validateToSign')
			->willThrowException(new LibresignException('Invalid code.'));

		$this->identifyMethodService->method('exists')->willReturn(true);
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([$identifyMethod => [$stored]]);
		$this->identifyMethodService->method('getSignMethodsOfIdentifiedFactors')
			->willReturn([$signatureMethod => ['identifyMethod' => $identifyMethod]]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($withoutStoredCode);

		$signRequest = new SignRequest();
		$signRequest->setId(1);
		$this->getValidateHelper()->validateCredentials($signRequest, $signatureMethod, $givenValue, '123456');
	}

	public static function signatureMethodWithStoredCodeCases(): array {
		return [
			'email token with identify value' => ['emailToken', 'email', 'alice@example.com', 'alice@example.com'],
			'email token without identify value' => ['emailToken', 'email', 'alice@example.com', ''],
			'sms token with identify value' => ['smsToken', 'sms', '+5511999999999', '+5511999999999'],
		];
	}

	#[DataProvider('sharedSignatureMethodOwnerCases')]
	public function testValidateCredentialsResolvesSharedSignatureMethodOwner(
		array $factorOrder,
		string $selectedFactor,
		bool $selectedFactorEnabled,
		string $token,
		bool $shouldSucceed,
	): void {
		$values = ['account' => 'alice', 'email' => 'alice@example.com'];
		$methods = [];
		$catalogOwner = null;
		foreach ($factorOrder as $factor) {
			$entity = new IdentifyMethodEntity();
			$entity->setIdentifierKey($factor);
			$entity->setIdentifierValue($values[$factor]);
			$enabled = $factor !== $selectedFactor || $selectedFactorEnabled;

			$signatureMethod = $this->createMock(AbstractSignatureMethod::class);
			$signatureMethod->method('getName')->willReturn('emailToken');
			$signatureMethod->method('isEnabled')->willReturn($enabled);
			$stored = $this->createMock(IIdentifyMethod::class);
			$stored->method('getEntity')->willReturn($entity);
			$stored->method('getSignatureMethods')->willReturn([$signatureMethod]);
			$selectedAndEnabled = $factor === $selectedFactor && $enabled;
			$stored->expects($selectedAndEnabled ? $this->once() : $this->never())
				->method('setCodeSentByUser')->with($token);
			$stored->expects($selectedAndEnabled ? $this->once() : $this->never())
				->method('validateToSign')->willReturnCallback(static function () use ($token): void {
					if ($token !== '123456') {
						throw new LibresignException('Invalid code.');
					}
				});
			$methods[$factor] = [$stored];
			if ($enabled) {
				$catalogOwner = $factor;
			}
		}

		$fallbackEntity = new IdentifyMethodEntity();
		$fallbackEntity->setIdentifierValue($values[$selectedFactor]);
		$withoutStoredCode = $this->createMock(IIdentifyMethod::class);
		$withoutStoredCode->method('getEntity')->willReturn($fallbackEntity);
		$withoutStoredCode->method('validateToSign')
			->willThrowException(new LibresignException('Invalid code.'));

		$this->identifyMethodService->method('exists')->willReturn(true);
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturn($methods);
		$this->identifyMethodService->method('getSignMethodsOfIdentifiedFactors')
			->willReturn(['emailToken' => ['identifyMethod' => $catalogOwner]]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($withoutStoredCode);

		$signRequest = new SignRequest();
		$signRequest->setId(1);
		if (!$shouldSucceed) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('Invalid code.');
		}
		$this->getValidateHelper()->validateCredentials(
			$signRequest, 'emailToken', $values[$selectedFactor], $token,
		);
	}

	public static function sharedSignatureMethodOwnerCases(): array {
		return [
			'account owner overwritten by email' => [['account', 'email'], 'account', true, '123456', true],
			'email owner is last' => [['account', 'email'], 'email', true, '123456', true],
			'email owner overwritten by account' => [['email', 'account'], 'email', true, '123456', true],
			'account owner is last' => [['email', 'account'], 'account', true, '123456', true],
			'account email token disabled' => [['account', 'email'], 'account', false, '123456', false],
			'email email token disabled' => [['email', 'account'], 'email', false, '123456', false],
			'invalid token on selected account' => [['account', 'email'], 'account', true, '000000', false],
		];
	}

	public function testValidateCredentialsKeepsMethodWithoutIdentifyOwner(): void {
		$instance = $this->createMock(IIdentifyMethod::class);
		$instance->expects($this->once())->method('setCodeSentByUser')->with('secret');
		$instance->expects($this->once())->method('validateToSign');
		$account = $this->createMock(IIdentifyMethod::class);
		$account->expects($this->never())->method('validateToSign');
		$this->identifyMethodService->method('exists')->willReturn(true);
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturn(['account' => [$account]]);
		$this->identifyMethodService->method('getSignMethodsOfIdentifiedFactors')
			->willReturn(['password' => ['label' => 'Password']]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->expects($this->once())->method('getInstanceOfIdentifyMethod')
			->with('password', '')->willReturn($instance);

		$signRequest = new SignRequest();
		$signRequest->setId(1);
		$this->getValidateHelper()->validateCredentials($signRequest, 'password', '', 'secret');
	}

	private function createSignRequestEntity(
		int $id,
		int $fileId,
		SignRequestStatus $status = SignRequestStatus::ABLE_TO_SIGN,
		?int $signingOrder = null,
	): \OCA\Libresign\Db\SignRequest {
		$signRequest = new \OCA\Libresign\Db\SignRequest();
		$signRequest->setId($id);
		$signRequest->setFileId($fileId);
		$signRequest->setStatusEnum($status);
		if ($signingOrder !== null) {
			$signRequest->setSigningOrder($signingOrder);
		}
		return $signRequest;
	}

	private function createLibresignFile(
		?int $id = null,
		string $nodeType = 'file',
		?string $userId = null,
	): \OCA\Libresign\Db\File {
		$file = new \OCA\Libresign\Db\File();
		if ($id !== null) {
			$file->setId($id);
		}
		$file->setNodeType($nodeType);
		if ($userId !== null) {
			$file->setUserId($userId);
		}
		return $file;
	}

	private function createFileElementEntity(
		int $id,
		?int $signRequestId = null,
		?int $fileId = null,
		?string $type = null,
	): \OCA\Libresign\Db\FileElement {
		$fileElement = new \OCA\Libresign\Db\FileElement();
		$fileElement->setId($id);
		if ($signRequestId !== null) {
			$fileElement->setSignRequestId($signRequestId);
		}
		if ($fileId !== null) {
			$fileElement->setFileId($fileId);
		}
		if ($type !== null) {
			$fileElement->setType($type);
		}
		return $fileElement;
	}

	private function createUserMock(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function mockIdentifyMethodWithSignatureMethods(array $signatureMethods = []): void {
		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getSignatureMethods')->willReturn($signatureMethods);
		$identifyMethod->method('validateToRequest');

		$this->identifyMethodService
			->method('getInstanceOfIdentifyMethod')
			->willReturn($identifyMethod);
	}

	private function mockSignRequestByUuid(string $uuid, \OCA\Libresign\Db\SignRequest $signRequest, ?\OCA\Libresign\Db\File $file = null): void {
		$this->signRequestMapper
			->method('getByUuid')
			->with($uuid)
			->willReturn($signRequest);
		if ($file !== null) {
			$this->fileMapper
				->method('getById')
				->willReturn($file);
		}
	}

	#[DataProvider('provideRawVisibleElementContent')]
	public function testValidateContentForVisibleElement(
		string $content,
		?string $detectedMime,
		?string $expectedException,
	): void {
		$mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$mimeTypeDetector->method('detectString')->with($content)->willReturn($detectedMime);
		$this->mimeTypeDetector = $mimeTypeDetector;

		if ($expectedException !== null) {
			$this->expectException($expectedException);
		}

		$this->getValidateHelper()->validateContent($content, ValidateHelper::TYPE_VISIBLE_ELEMENT_USER);

		if ($expectedException === null) {
			$this->addToAssertionCount(1);
		}
	}

	public static function provideRawVisibleElementContent(): array {
		return [
			'valid PNG' => ["\x89PNG\r\n\x1a\ncontent", 'image/png', null],
			'non-PNG content' => ['<html>not an image</html>', 'text/html', LibresignException::class],
			'oversized PNG' => [str_repeat('x', 5000 * 1024 + 1), 'image/png', \InvalidArgumentException::class],
		];
	}

	public function testValidateIdentifySignersCallsDocMdpValidator(): void {
		$signatureMethod = $this->createMock(ISignatureMethod::class);
		$this->mockIdentifyMethodWithSignatureMethods([$signatureMethod]);

		$file = $this->createMock(\OCA\Libresign\Db\File::class);
		$this->fileMapper
			->method('getByUuid')
			->with('uuid-123')
			->willReturn($file);

		$data = [
			'uuid' => 'uuid-123',
			'signers' => [
				['identifyMethods' => [['method' => 'account', 'value' => 'user@example.com']]],
			],
		];

		$this->docMdpValidator
			->expects($this->once())
			->method('validateSignersCount')
			->with($data);
		$this->docMdpValidator
			->expects($this->once())
			->method('validatePdfRestrictions')
			->with($file);

		$validateHelper = $this->getValidateHelper();
		$validateHelper->validateIdentifySigners($data);
	}

	public function testValidateIdentifySignersSkipsPdfValidationWithoutUuid(): void {
		$signatureMethod = $this->createMock(ISignatureMethod::class);
		$this->mockIdentifyMethodWithSignatureMethods([$signatureMethod]);

		$data = [
			'signers' => [
				['identifyMethods' => [['method' => 'account', 'value' => 'user@example.com']]],
			],
		];

		$this->docMdpValidator
			->expects($this->once())
			->method('validateSignersCount')
			->with($data);
		$this->docMdpValidator
			->expects($this->never())
			->method('validatePdfRestrictions');

		$validateHelper = $this->getValidateHelper();
		$validateHelper->validateIdentifySigners($data);
	}

	#[DataProvider('validateSignerLowerOrderScenarios')]
	public function testValidateSignerBlocksWhenLowerOrderPending(
		bool $isOrderedFlow,
		bool $hasPendingLowerOrder,
		bool $expectsBlock,
	): void {
		$uuid = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
		$signRequest = $this->createSignRequestEntity(99, 10, SignRequestStatus::ABLE_TO_SIGN, 3);
		$file = $this->createLibresignFile();

		$this->mockSignRequestByUuid($uuid, $signRequest, $file);

		$this->identifyMethodService
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([]);

		$this->sequentialSigningService
			->expects($this->once())
			->method('setFile')
			->with($file);
		$this->sequentialSigningService
			->method('isOrderedNumericFlow')
			->willReturn($isOrderedFlow);
		$this->sequentialSigningService
			->method('hasPendingLowerOrderSigners')
			->with(10, 3)
			->willReturn($hasPendingLowerOrder);

		if ($expectsBlock) {
			$this->expectException(LibresignException::class);
		}

		$this->getValidateHelper()->validateSigner($uuid);
		if (!$expectsBlock) {
			$this->assertTrue(true);
		}
	}

	public static function validateSignerLowerOrderScenarios(): array {
		return [
			'ordered_pending' => [true, true, true],
			'ordered_no_pending' => [true, false, false],
			'parallel_pending' => [false, true, false],
		];
	}

	public function testValidateSignerAllowsDraftWhenFileHasIdDocs(): void {
		$uuid = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
		$signRequest = $this->createSignRequestEntity(10, 20, SignRequestStatus::DRAFT);
		$file = $this->createLibresignFile();

		$this->mockSignRequestByUuid($uuid, $signRequest, $file);

		$idDocs = new IdDocs();
		$this->idDocsMapper->method('getByFileId')
			->with(20)
			->willReturn($idDocs);

		$this->identifyMethodService
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([]);

		$this->getValidateHelper()->validateSigner($uuid);
		$this->assertTrue(true);
	}

	public function testValidateSignerBlocksDraftWhenFileHasNoIdDocs(): void {
		$uuid = 'cccccccc-cccc-cccc-cccc-cccccccccccc';
		$signRequest = $this->createSignRequestEntity(11, 21, SignRequestStatus::DRAFT);
		$file = $this->createLibresignFile();

		$this->mockSignRequestByUuid($uuid, $signRequest, $file);

		$this->idDocsMapper->method('getByFileId')
			->with(21)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not found'));

		$this->expectException(LibresignException::class);

		$this->getValidateHelper()->validateSigner($uuid);
	}

	public function testValidateFileWithoutAllNecessaryData():void {
		$this->expectExceptionMessageMatches('/File type: %s. Specify a/');
		$this->getValidateHelper()->validateFile([
			'file' => ['invalid'],
			'name' => 'test'
		]);
	}

	public function testValidateFileWithInvalidFileId():void {
		$this->expectExceptionMessageMatches('/Specify a URL, Base64 string, path or a fileID/');
		$this->getValidateHelper()->validateFile([
			'file' => ['fileId' => 'invalid'],
			'name' => 'test'
		]);
	}

	public function testValidateNewFileUsingFileIdWithoutNodeIdFails():void {
		$this->expectExceptionMessageMatches('/Specify a URL, Base64 string, path or a fileID/');
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('john.doe');
		$this->getValidateHelper()->validateNewFile([
			'file' => ['fileId' => 123],
			'name' => 'test',
			'userManager' => $user,
		]);
	}

	public function testValidateNewFileUsingNodeIdWithSuccess():void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file
			->method('getMimeType')
			->willReturn('application/pdf');
		$this->root
			->method('getUserFolder')
			->willReturn($this->root);
		$this->root
			->method('getFirstNodeById')
			->willReturn($file);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('john.doe');
		$actual = $this->getValidateHelper()->validateNewFile([
			'file' => ['nodeId' => 35523],
			'name' => 'test',
			'userManager' => $user,
		]);
		$this->assertNull($actual);
	}

	public function testValidateFileWithInvalidNodeId():void {
		$this->expectExceptionMessage('Invalid fileID');
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('john.doe');
		$this->getValidateHelper()->validateFile([
			'file' => ['nodeId' => 'invalid'],
			'name' => 'test',
			'userManager' => $user,
		]);
	}

	public function testValidateFileWithNodeIdWithoutUser():void {
		$this->expectExceptionMessage('User not found');
		$this->getValidateHelper()->validateFile([
			'file' => ['nodeId' => 35523],
			'name' => 'test',
		]);
	}

	public function testValidateNotRequestedSignWhenAlreadyAskedToSignThisDocument():void {
		$this->signRequestMapper->method('getByNodeId')->willReturn('exists');
		$this->expectExceptionMessage('Already asked to sign this document');
		$this->getValidateHelper()->validateNotRequestedSign(1);
	}

	public function testValidateNotRequestedSignWithSuccessWhenNotFound():void {
		$this->signRequestMapper->method('getByNodeId')->willReturnCallback(function ():void {
			throw new \Exception('not found');
		});
		$actual = $this->getValidateHelper()->validateNotRequestedSign(1);
		$this->assertNull($actual);
	}

	/**
	 * @dataProvider dataValidateMimeTypeAcceptedByNodeId
	 */
	public function testValidateMimeTypeAcceptedByNodeId(string $mimetype, int $destination, string $exception):void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file
			->method('getMimeType')
			->willReturn($mimetype);
		$this->root
			->method('getUserFolder')
			->willReturn($this->root);
		$this->root
			->method('getFirstNodeById')
			->willReturn($file);
		if ($exception) {
			$this->expectExceptionMessage($exception);
		}
		$actual = $this->getValidateHelper()->validateMimeTypeAcceptedByNodeId(171, '', $destination);
		if (!$exception) {
			$this->assertNull($actual);
		}
	}

	public static function dataValidateMimeTypeAcceptedByNodeId():array {
		return [
			['invalid',         ValidateHelper::TYPE_TO_SIGN,             'Must be a fileID of %s format'],
			['application/pdf', ValidateHelper::TYPE_TO_SIGN,             ''],
			['invalid',         ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF, 'Must be a fileID of %s format'],
			['image/png',       ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF, ''],
		];
	}

	public function testValidateMimeTypeAcceptedByNodeIdWhenSuccess():void {
		$libresignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libresignFile->method('getUserId')->willReturn('user1');
		$this->fileMapper
			->method('getByNodeId')
			->willReturn($libresignFile);
		$file = $this->createMock(\OCP\Files\File::class);
		$file
			->method('getMimeType')
			->willReturn('application/pdf');
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder
			->method('getFirstNodeById')
			->willReturn($file);
		$this->root
			->method('getUserFolder')
			->with('user1')
			->willReturn($folder);
		$actual = $this->getValidateHelper()->validateMimeTypeAcceptedByNodeId(1);
		$this->assertNull($actual);
	}

	public function testCanRequestSignWithoutUserManager():void {
		$this->expectExceptionMessage('You are not allowed to create signature requests');

		$user = $this->createMock(\OCP\IUser::class);
		$this->requestSignAuthorizationService
			->expects($this->once())
			->method('canRequestSign')
			->with($user)
			->willReturn(false);

		$this->getValidateHelper()->canRequestSign($user);
	}

	public function testCanRequestSignWithoutPermission():void {
		$this->expectExceptionMessage('You are not allowed to create signature requests');

		$user = $this->createMock(\OCP\IUser::class);
		$this->requestSignAuthorizationService
			->expects($this->once())
			->method('canRequestSign')
			->with($user)
			->willReturn(false);

		$this->getValidateHelper()->canRequestSign($user);
	}

	public function testValidateFileWithEmptyFile():void {
		$this->expectExceptionMessage('Empty file');

		$this->getValidateHelper()->validateFile([
			'file' => []
		]);
	}

	public function testValidateInvalidBase64File():void {
		$this->expectExceptionMessage('Invalid Base64 file');

		$user = $this->createMock(\OCP\IUser::class);
		$this->getValidateHelper()->validateFile([
			'file' => ['base64' => 'qwert'],
			'name' => 'test',
			'userManager' => $user
		]);
	}

	/**
	 * @dataProvider dataValidateBase64
	 */
	public function testValidateBase64($base64, $type, $valid):void {
		if (!$valid) {
			$this->expectExceptionMessage('Invalid Base64 file');
		}
		$return = $this->getValidateHelper()->validateBase64($base64, $type);
		$this->assertNull($return);
	}

	public static function dataValidateBase64(): array {
		return [
			[
				'invalid',
				ValidateHelper::TYPE_TO_SIGN,
				false
			],
			[
				base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf')),
				ValidateHelper::TYPE_TO_SIGN,
				true
			],
			[
				'data:application/pdf;base63,' . base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf')),
				ValidateHelper::TYPE_TO_SIGN,
				false
			],
			[
				'data:application/bla;base64,' . base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf')),
				ValidateHelper::TYPE_TO_SIGN,
				false
			],
			[
				'data:application/pdf;base64,' . base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf')),
				ValidateHelper::TYPE_TO_SIGN,
				true
			],
			[
				'data:application/pdf;base64,invalid',
				ValidateHelper::TYPE_TO_SIGN,
				false
			],
		];
	}

	public function testIRequestedSignThisFileWithInvalidRequester():void {
		$this->expectExceptionMessage('You do not have permission for this action.');
		$libresignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libresignFile
			->method('__call')
			->willReturn('user1');
		$this->fileMapper
			->method('getById')
			->willReturn($libresignFile);
		$user = $this->createMock(\OCP\IUser::class);
		$user
			->method('getUID')
			->willReturn('user2');
		$this->getValidateHelper()->iRequestedSignThisFile($user, 171);
	}

	/**
	 * @dataProvider dataProviderHaveValidMail
	 */
	public function testHaveValidMailWithDataProvider($data, $errorMessage):void {
		$this->expectExceptionMessage($errorMessage);
		$this->getValidateHelper()->haveValidMail($data, ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF);
	}

	public static function dataProviderHaveValidMail():array {
		return [
			[[], 'No user data'],
			[[''], 'Email required'],
			[['email' => 'invalid'], 'Invalid email']
		];
	}

	public function testHaveValidMailAcceptsAnAccountWithoutEmail(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getEMailAddress')->willReturn(null);
		$this->userManager->method('get')->with('jane')->willReturn($user);
		$this->getValidateHelper()->haveValidMail(['uid' => 'jane']);
		$this->addToAssertionCount(1);
	}

	public function testHaveValidMailRefusesAnUnknownAccount(): void {
		$this->userManager->method('get')->with('ghost')->willReturn(null);
		$this->expectException(LibresignException::class);
		$this->getValidateHelper()->haveValidMail(['uid' => 'ghost']);
	}

	public function testValidateIfNodeIdExistsWhenUserNotFound():void {
		$this->expectExceptionMessage('User not found');
		$userFolder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->method('getFirstNodeById')->willThrowException(new NoUserException());
		$this->root->method('getUserFolder')->willReturn($userFolder);
		$this->getValidateHelper()->validateIfNodeIdExists(171);
	}

	public function testValidateIfNodeIdExistsWhenNotPermission():void {
		$this->expectExceptionMessage('You do not have permission');
		$userFolder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->method('getFirstNodeById')->willThrowException(new NotPermittedException());
		$this->root->method('getUserFolder')->willReturn($userFolder);
		$this->getValidateHelper()->validateIfNodeIdExists(171);
	}

	public function testValidateIfNodeIdExistsWhenNotFound():void {
		$this->expectExceptionMessage('Invalid fileID');
		$userFolder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->method('getFirstNodeById')->willReturn(null);
		$this->root->method('getUserFolder')->willReturn($userFolder);
		$this->getValidateHelper()->validateIfNodeIdExists(171);
	}

	public function testValidateIfNodeIdExistsWithSuccess():void {
		$this->root
			->method('getUserFolder')
			->willReturn($this->root);
		$this->root
			->method('getFirstNodeById')
			->willReturn($this->createMock(\OCP\Files\File::class));
		$actual = $this->getValidateHelper()->validateIfNodeIdExists(171);
		$this->assertNull($actual);
	}

	public function testValidateFileUuidWithInvalidUuid():void {
		$this->expectExceptionMessage('Invalid UUID file');
		$this->fileMapper->method('getByUuid')->willReturnCallback(function ():void {
			throw new \Exception('not found');
		});
		$this->getValidateHelper()->validateFileUuid(['uuid' => 'invalid']);
	}

	public function testValidateFileUuidWithValidUuid():void {
		$file = $this->createMock(\OCA\Libresign\Db\File::class);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$actual = $this->getValidateHelper()->validateFileUuid(['uuid' => 'valid']);
		$this->assertNull($actual);
	}

	public function testInvalidFileType():void {
		$this->expectExceptionMessage('Invalid file type.');
		$this->fileTypeMapper
			->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);
		$this->getValidateHelper()->validateFileTypeExists('0');
	}

	public function testValidFileType():void {
		$this->fileTypeMapper
			->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);
		$actual = $this->getValidateHelper()->validateFileTypeExists('IDENTIFICATION');
		$this->assertNull($actual);
	}

	public function testUserHasFileWithType():void {
		$this->expectExceptionMessage('A file of this type has been associated.');
		$file = $this->createMock(IdDocs::class);
		$this->idDocsMapper
			->method('getByUserAndType')
			->willReturn($file);
		$this->getValidateHelper()->validateUserHasNoFileWithThisType('username', (string)ValidateHelper::TYPE_TO_SIGN);
	}

	public function testUserHasNoFileWithThisType():void {
		$this->idDocsMapper
			->method('getByUserAndType')
			->willReturn(null);
		$actual = $this->getValidateHelper()->validateUserHasNoFileWithThisType('username', (string)ValidateHelper::TYPE_TO_SIGN);
		$this->assertNull($actual);
	}

	public function testIsSignerOfFile():void {
		$actual = $this->getValidateHelper()->validateIsSignerOfFile(1, 1);
		$this->assertNull($actual);
	}

	public function testNotASignerOfFile():void {
		$this->expectExceptionMessage('Signer not associated to this file');
		$this->signRequestMapper->method('getByFileIdAndSignRequestId')->willReturnCallback(function ():void {
			throw new \Exception('not found');
		});
		$this->getValidateHelper()->validateIsSignerOfFile(1, 1);
	}

	#[DataProvider('providerValidateVisibleElements')]
	public function testValidateVisibleElements(bool $isSignElementsAvailable, ?array $elements, int $type, string $expectedException):void {
		$this->signerElementsService->method('isSignElementsAvailable')->willReturn($isSignElementsAvailable);
		if ($expectedException) {
			$this->expectExceptionMessage($expectedException);
		}
		$this->assertNull($this->getValidateHelper()->validateVisibleElements($elements, $type));
	}

	public static function providerValidateVisibleElements(): array {
		$validElement = [
			'type' => 'signature',
			'file' => [
				'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))
			]
		];
		return [
			'rejects a non array value' => [
				true,
				null,
				ValidateHelper::TYPE_TO_SIGN,
				'Visible elements need to be an array',
			],
			'accepts a valid element' => [
				true,
				[$validElement],
				ValidateHelper::TYPE_TO_SIGN,
				'',
			],
			'validates every element of the list' => [
				true,
				[$validElement, ['type' => 'INVALID']],
				ValidateHelper::TYPE_TO_SIGN,
				'Invalid element type',
			],
			'accepts an empty list when available' => [
				true,
				[],
				ValidateHelper::TYPE_TO_SIGN,
				'',
			],
			'rejects document elements when the feature is unavailable' => [
				false,
				[['type' => 'signature']],
				ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF,
				'Visible elements are disabled.',
			],
			'rejects profile elements when the feature is unavailable' => [
				false,
				[['type' => 'signature']],
				ValidateHelper::TYPE_VISIBLE_ELEMENT_USER,
				'Visible elements are disabled.',
			],
			'accepts an empty list when the feature is unavailable' => [
				false,
				[],
				ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF,
				'',
			],
		];
	}

	public function testValidateElementSignRequestIdRequiresAssociation(): void {
		$this->expectExceptionMessage('Element must be associated with a user');

		$validateHelper = $this->getValidateHelper();
		$validateHelper->validateElementSignRequestId(
			['type' => 'signature'],
			ValidateHelper::TYPE_VISIBLE_ELEMENT_PDF,
		);
	}

	public function testValidateFileWithPathNotFound(): void {
		$this->expectExceptionMessage('Invalid data to validate file');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('john.doe');

		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('get')->willThrowException(new \OCP\Files\NotFoundException());
		$this->root->method('getUserFolder')->willReturn($folder);

		$this->getValidateHelper()->validateFile([
			'file' => ['path' => '/missing.pdf'],
			'userManager' => $user,
		]);
	}

	/**
	 * @dataProvider dataElementType
	 */
	public function testValidateElementType(array $element, string $exception):void {
		if ($exception) {
			$this->expectExceptionMessage($exception);
		}
		$actual = $this->getValidateHelper()->validateElementType($element);
		$this->assertNull($actual);
	}

	public static function dataElementType():array {
		return [
			[['type' => 'signature'], ''],
			[['type' => 'initial'], ''],
			[['type' => 'date'], ''],
			[['type' => 'datetime'], ''],
			[['type' => 'text'], ''],
			[['type' => 'INVALID'], 'Invalid element type'],
			[['file' => []], 'Element needs a type']
		];
	}

	/**
	 * @dataProvider dataValidateElementCoordinates
	 */
	public function testValidateElementCoordinates(array $element):void {
		$actual = $this->getValidateHelper()->validateElementCoordinates($element);
		$this->assertNull($actual);
	}

	public static function dataValidateElementCoordinates():array {
		return [
			[[]],
			[['coordinates' => ['page' => 1]]]
		];
	}

	/**
	 * @dataProvider dataValidateElementPage
	 */
	public function testValidateElementPage(array $element, string $exception):void {
		if ($exception) {
			$this->expectExceptionMessage($exception);
		}
		$actual = $this->getValidateHelper()->validateElementPage($element);
		$this->assertNull($actual);
	}

	public static function dataValidateElementPage():array {
		return [
			[['coordinates' => ['page' => '']], 'Page number must be an integer'],
			[['coordinates' => ['page' => 0]], 'Page must be equal to or greater than 1']
		];
	}

	public static function dataValidateVisibleElementsRelation(): array {
		return [
			'requires documentElementId when canCreateSignature is true' => [
				'canCreateSignature' => true,
				'visibleElements' => [['profileNodeId' => 1]],
				'hasUser' => true,
				'signRequestId' => 10,
				'fileElement' => null,
				'userElementExists' => true,
				'fileElements' => [],
				'expectedException' => 'Field %s not found',
			],
			'requires profileNodeId when canCreateSignature is true' => [
				'canCreateSignature' => true,
				'visibleElements' => [['documentElementId' => 99]],
				'hasUser' => true,
				'signRequestId' => 10,
				'fileElement' => null,
				'userElementExists' => true,
				'fileElements' => [],
				'expectedException' => 'Field %s not found',
			],
			'rejects not owned documentElement' => [
				'canCreateSignature' => false,
				'visibleElements' => [['documentElementId' => 99]],
				'hasUser' => false,
				'signRequestId' => 10,
				'fileElement' => ['id' => 99, 'signRequestId' => 11],
				'userElementExists' => true,
				'fileElements' => [['id' => 99, 'signRequestId' => 11]],
				'expectedException' => 'Invalid data to sign file',
			],
			'rejects profileNode not owned by user' => [
				'canCreateSignature' => true,
				'visibleElements' => [['documentElementId' => 99, 'profileNodeId' => 123]],
				'hasUser' => true,
				'signRequestId' => 10,
				'fileElement' => ['id' => 99, 'signRequestId' => 10],
				'userElementExists' => false,
				'fileElements' => [],
				'expectedException' => 'does not belong to user',
			],
			'requires userElement when missing' => [
				'canCreateSignature' => true,
				'visibleElements' => [],
				'hasUser' => true,
				'signRequestId' => 10,
				'fileElement' => null,
				'userElementExists' => false,
				'fileElements' => [['id' => 99, 'type' => 'signature']],
				'expectedException' => 'You need to define a visible signature or initials to sign this document.',
			],
		];
	}

	#[DataProvider('dataValidateVisibleElementsRelation')]
	public function testValidateVisibleElementsRelation(
		bool $canCreateSignature,
		array $visibleElements,
		bool $hasUser,
		int $signRequestId,
		?array $fileElement,
		bool $userElementExists,
		array $fileElements,
		string $expectedException,
	): void {
		$this->expectExceptionMessage($expectedException);

		$this->signerElementsService
			->method('canCreateSignature')
			->willReturn($canCreateSignature);

		$signRequest = $this->createSignRequestEntity($signRequestId, 20);

		$nonEnvelopeFile = $this->createLibresignFile(nodeType: 'file');
		$this->fileMapper->method('getById')->willReturn($nonEnvelopeFile);

		if ($fileElement !== null) {
			$fileElementEntity = $this->createFileElementEntity(
				$fileElement['id'],
				$fileElement['signRequestId'],
			);
			$this->fileElementMapper->method('getById')->willReturn($fileElementEntity);
		}

		if (!empty($fileElements)) {
			$fileElementEntities = [];
			foreach ($fileElements as $fe) {
				$fileElementEntities[] = $this->createFileElementEntity(
					$fe['id'],
					$fe['signRequestId'] ?? null,
					null,
					$fe['type'] ?? null,
				);
			}
			$this->fileElementMapper->method('getByFileIdAndSignRequestId')->willReturn($fileElementEntities);
		}

		if (!$userElementExists) {
			if (empty($fileElements)) {
				$this->userElementMapper->method('findOne')->willThrowException(new DoesNotExistException('not found'));
			} else {
				$this->userElementMapper->method('findMany')->willThrowException(new \Exception('missing'));
			}
		}

		$user = $hasUser ? $this->createUserMock('user1') : null;

		$this->getValidateHelper()->validateVisibleElementsRelation($visibleElements, $signRequest, $user);
	}

	public function testValidateVisibleElementsRelationAcceptsEnvelopeChildElements(): void {
		$envelopeSignRequest = $this->createSignRequestEntity(898, 831);
		$childSignRequest = $this->createSignRequestEntity(899, 832);
		$envelopeFile = $this->createLibresignFile(831, 'envelope');
		$this->fileMapper->method('getById')->willReturn($envelopeFile);

		$this->signRequestMapper
			->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(831, 898)
			->willReturn([$childSignRequest]);

		$fileElement = $this->createFileElementEntity(224, 899, 832, 'signature');
		$this->fileElementMapper->method('getById')->willReturn($fileElement);

		$this->fileElementMapper
			->method('getByFileIdAndSignRequestId')
			->willReturnCallback(function (int $fileId, ?int $signRequestId) use ($fileElement): array {
				if ($fileId === 832 && $signRequestId === 899) {
					return [$fileElement];
				}
				return [];
			});

		$this->signerElementsService
			->method('canCreateSignature')
			->willReturn(false);

		$visibleElements = [
			['documentElementId' => 224, 'profileNodeId' => 11623],
		];

		$this->getValidateHelper()->validateVisibleElementsRelation($visibleElements, $envelopeSignRequest, null);
		$this->assertTrue(true);
	}

	private function prepareVisibleSignatureRelation(): \OCA\Libresign\Db\SignRequest {
		$signRequest = new \OCA\Libresign\Db\SignRequest();
		$signRequest->setId(47);
		$signRequest->setFileId(22);
		$file = new \OCA\Libresign\Db\File();
		$file->setNodeType('file');
		$this->fileMapper->method('getById')->with(22)->willReturn($file);
		$element = new \OCA\Libresign\Db\FileElement();
		$element->setId(5);
		$element->setSignRequestId(47);
		$element->setType('signature');
		$this->fileElementMapper->method('getById')->with(5)->willReturn($element);
		$this->fileElementMapper->method('getByFileIdAndSignRequestId')->with(22, 47)->willReturn([$element]);
		$this->signerElementsService->method('canCreateSignature')->willReturn(true);
		return $signRequest;
	}

	public function testGuestCanSignWithElementFromCurrentSession(): void {
		$this->signerElementsService->expects($this->once())
			->method('getElementFromSessionByNodeId')
			->with(101)->willReturn($this->createMock(\OCP\Files\File::class));

		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => 101]],
			$this->prepareVisibleSignatureRelation(),
			null,
		);
		$this->addToAssertionCount(1);
	}

	public function testGuestCannotSignWithElementOutsideSession(): void {
		$this->signerElementsService->method('getElementFromSessionByNodeId')
			->willThrowException(new DoesNotExistException('not in session'));

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Field %s does not belong to user');
		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => 102]],
			$this->prepareVisibleSignatureRelation(),
			null,
		);
	}

	#[DataProvider('invalidGuestProfileNodeCases')]
	public function testGuestRejectsInvalidNodeIdWithoutLookup(mixed $nodeId): void {
		$this->signerElementsService->expects($this->never())->method('getElementFromSessionByNodeId');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Field %s must be an integer');
		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => $nodeId]],
			$this->prepareVisibleSignatureRelation(),
			null,
		);
	}

	public static function invalidGuestProfileNodeCases(): array {
		return [
			'node string' => ['101'],
			'node null' => [null],
			'node array' => [[101]],
		];
	}

	public function testGuestLookupFailureIsNotDisguisedAsOwnershipError(): void {
		$this->signerElementsService->method('getElementFromSessionByNodeId')
			->willThrowException(new \RuntimeException('Storage unavailable'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Storage unavailable');
		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => 101]],
			$this->prepareVisibleSignatureRelation(),
			null,
		);
	}

	public function testAuthenticatedSignerCanUseOwnedSignatureElement(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userElementMapper->expects($this->once())->method('findOne')
			->with(['node_id' => 101, 'user_id' => 'alice'])
			->willReturn(new \OCA\Libresign\Db\UserElement());

		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => 101]],
			$this->prepareVisibleSignatureRelation(),
			$user,
		);
		$this->addToAssertionCount(1);
	}

	public function testAuthenticatedSignerUnexpectedLookupFailurePropagates(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userElementMapper->method('findOne')
			->willThrowException(new \RuntimeException('Database unavailable'));
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Database unavailable');
		$this->getValidateHelper()->validateVisibleElementsRelation(
			[['documentElementId' => 5, 'profileNodeId' => 101]],
			$this->prepareVisibleSignatureRelation(),
			$user,
		);
	}

	public static function dataValidateAuthenticatedUserIsOwnerOfPdfVisibleElement(): array {
		return [
			'validates owner successfully' => [
				'fileElementId' => 77,
				'signRequestId' => 55,
				'fileId' => 33,
				'fileOwner' => 'owner',
				'authenticatedUser' => 'owner',
				'shouldThrowException' => false,
			],
			'rejects different owner' => [
				'fileElementId' => 77,
				'signRequestId' => 55,
				'fileId' => 33,
				'fileOwner' => 'owner',
				'authenticatedUser' => 'other',
				'shouldThrowException' => true,
			],
		];
	}

	#[DataProvider('dataValidateAuthenticatedUserIsOwnerOfPdfVisibleElement')]
	public function testValidateAuthenticatedUserIsOwnerOfPdfVisibleElement(
		int $fileElementId,
		int $signRequestId,
		int $fileId,
		string $fileOwner,
		string $authenticatedUser,
		bool $shouldThrowException,
	): void {
		if ($shouldThrowException) {
			$this->expectExceptionMessage('does not belong to user');
		}

		$fileElement = $this->createFileElementEntity($fileElementId, $signRequestId);
		$this->fileElementMapper->method('getById')->willReturn($fileElement);

		$signRequest = $this->createSignRequestEntity($signRequestId, $fileId);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);

		$file = $this->createLibresignFile($fileId, 'file', $fileOwner);
		$this->fileMapper->method('getById')->willReturn($file);

		$this->getValidateHelper()->validateAuthenticatedUserIsOwnerOfPdfVisibleElement($fileElementId, $authenticatedUser);
		if (!$shouldThrowException) {
			$this->assertTrue(true);
		}
	}

	/**
	 * @dataProvider dataValidateExistingFile
	 */
	public function testValidateExistingFile($dataFile, $uuid, $exception):void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('fake_user');
		$data = [
			'userManager' => $user
		];
		$libresignFile = $this->createMock(\OCA\Libresign\Db\File::class);

		$this->fileMapper = $this->createMock(FileMapper::class);

		if (!empty($uuid)) {
			$libresignFile->method('__call')
				->willReturnCallback(fn ($method)
					=> match ($method) {
						'getNodeId' => 1,
						'getId' => 1,
					}
				);
			$libresignFile->method('getUserId')
				->willReturn('fake_user');
			$this->fileMapper->method('getByUuid')->willReturn($libresignFile);
			$this->fileMapper->method('getById')->willReturn($libresignFile);

			$data['uuid'] = $uuid;
		} elseif (!empty($dataFile)) {
			$libresignFile->method('getUserId')
				->willReturn('fake_user');
			$this->fileMapper->method('getById')->willReturn($libresignFile);

			$file = $this->createMock(\OCP\Files\File::class);
			$file
				->method('getMimeType')
				->willReturn('application/pdf');
			$folder = $this->createMock(\OCP\Files\Folder::class);
			$folder
				->method('getById')
				->willReturn([$file]);
			$this->root
				->method('getUserFolder')
				->willReturn($folder);
			$data['file'] = $dataFile['file'];
		}
		if ($exception) {
			$this->expectExceptionMessage($exception);
		}

		$actual = $this->getValidateHelper()->validateExistingFile($data);
		$this->assertNull($actual);
	}

	public static function dataValidateExistingFile():array {
		return [
			[[],                            'uuid', ''],
			[['file' => []],                '',     'Invalid fileID'],
			[[],                            [],     'Please provide either UUID or File objec'],
			[['file' => ['fileId' => 171]], '',     ''],
		];
	}

	/**
	 * @dataProvider datavalidateIfIdentifyMethodExists
	 */
	public function testValidateIfIdentifyMethodExists(string $identifyMethod, bool $throwException): void {
		$this->identifyMethodService
			->method('exists')
			->willReturn(!$throwException);
		if ($throwException) {
			$this->expectException(LibresignException::class);
		}
		$return = $this->getValidateHelper()->validateIfIdentifyMethodExists($identifyMethod);
		$this->assertNull($return);
	}

	public static function datavalidateIfIdentifyMethodExists(): array {
		return [
			['', true],
			['invalid', true],
			['password', false],
			['account', false],
			['email', false],
			['sms', false],
			['signal', false],
			['telegram', false],
		];
	}

	public function testValidateIdentifyMethodForRequestWithNoSignatureMethods(): void {
		$this->mockIdentifyMethodWithSignatureMethods([]);

		$validateHelper = $this->getValidateHelper();

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('No signature methods for identify method account');

		$method = new \ReflectionMethod($validateHelper, 'validateIdentifyMethodForRequest');
		$method->invoke($validateHelper, 'account', 'user@example.com');
	}

	public function testValidateIdentifyMethodForRequestWithValidSignatureMethods(): void {
		$signatureMethod = $this->createMock(ISignatureMethod::class);
		$this->mockIdentifyMethodWithSignatureMethods([$signatureMethod]);

		$validateHelper = $this->getValidateHelper();

		$method = new \ReflectionMethod($validateHelper, 'validateIdentifyMethodForRequest');
		$result = $method->invoke($validateHelper, 'account', 'user@example.com');

		$this->assertNull($result);
	}

	public function testValidateIdentifySignersIntegration(): void {
		$signatureMethod = $this->createMock(ISignatureMethod::class);
		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getSignatureMethods')->willReturn([$signatureMethod]);
		$identifyMethod->method('validateToRequest');

		$this->identifyMethodService
			->method('getInstanceOfIdentifyMethod')
			->willReturn($identifyMethod);

		$data = [
			'signers' => [
				['identifyMethods' => [['method' => 'account', 'value' => 'user@example.com']]]
			]
		];

		$validateHelper = $this->getValidateHelper();
		$result = $validateHelper->validateIdentifySigners($data);

		$this->assertNull($result);
	}

	public function testNormalizeRequestSignersReturnsCanonicalIdentifyMethods(): void {
		$validateHelper = $this->getValidateHelper();

		$actual = $validateHelper->normalizeRequestSigners([[
			'displayName' => 'John Doe',
			'description' => 'Needs review',
			'notify' => 0,
			'identifyMethods' => [
				['method' => 'email', 'value' => 'john@example.com', 'mandatory' => 0],
				['method' => 'account', 'value' => 'john', 'mandatory' => 1],
			],
		]]);

		$this->assertSame([[
			'displayName' => 'John Doe',
			'description' => 'Needs review',
			'notify' => 0,
			'identifyMethods' => [
				['method' => 'email', 'value' => 'john@example.com'],
				['method' => 'account', 'value' => 'john'],
			],
		]], $actual);
	}

	#[DataProvider('providerValidateIdentifySigners')]
	public function testValidateIdentifySigners(array $data, bool $shouldThrow = false, string $expectedMessage = ''): void {
		// Mock signature method for valid cases
		$signatureMethod = $this->createMock(ISignatureMethod::class);
		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getSignatureMethods')->willReturn([$signatureMethod]);
		$identifyMethod->method('validateToRequest');

		$this->identifyMethodService
			->method('getInstanceOfIdentifyMethod')
			->willReturn($identifyMethod);

		$validateHelper = $this->getValidateHelper();

		if ($shouldThrow) {
			$this->expectException(LibresignException::class);
			if ($expectedMessage) {
				$this->expectExceptionMessage($expectedMessage);
			}
		}

		$validateHelper->validateIdentifySigners($data);

		if (!$shouldThrow) {
			$this->addToAssertionCount(1); // If we get here without exception, test passed
		}
	}

	public static function providerValidateIdentifySigners(): array {
		return [
			'valid data with identifyMethods structure single method' => [
				[
					'signers' => [
						[
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com']
							]
						]
					]
				],
				false, // should not throw
			],
			'valid data with identifyMethods structure multiple methods' => [
				[
					'signers' => [
						[
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com'],
								['method' => 'email', 'value' => 'user@example.com']
							]
						]
					]
				],
				false, // should not throw
			],
			'empty data structure' => [
				[],
				false, // should not throw
				''
			],
			'missing signers key' => [
				['someOtherKey' => 'value'],
				false, // should not throw
				''
			],
			'empty signers array' => [
				['signers' => []],
				false, // should not throw
				''
			],
			'signers not array' => [
				['signers' => 'not-an-array'],
				true, // should throw
				'No signers'
			],
			'empty signer' => [
				['signers' => [[]]],
				true, // should throw
				'No signers'
			],
			'signer not array' => [
				['signers' => ['not-an-array']],
				true, // should throw
				'No signers'
			],
			'signer without identify methods' => [
				['signers' => [['someKey' => 'value']]],
				true, // should throw
				'No identify methods for signer'
			],
			'signer with empty identifyMethods' => [
				['signers' => [['identifyMethods' => []]]],
				true, // should throw
				'No identify methods for signer'
			],
			'invalid identifyMethods structure - missing method' => [
				[
					'signers' => [
						[
							'identifyMethods' => [
								['value' => 'user@example.com'] // missing 'method'
							]
						]
					]
				],
				true, // should throw
				'Invalid identify method structure'
			],
			'invalid identifyMethods structure - missing value' => [
				[
					'signers' => [
						[
							'identifyMethods' => [
								['method' => 'email'] // missing 'value'
							]
						]
					]
				],
				true, // should throw
				'Invalid identify method structure'
			],
			'valid displayName within 64 characters' => [
				[
					'signers' => [
						[
							'displayName' => 'Valid Display Name',
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com']
							]
						]
					]
				],
				false, // should not throw
			],
			'displayName exactly 64 characters' => [
				[
					'signers' => [
						[
							'displayName' => str_repeat('A', 64),
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com']
							]
						]
					]
				],
				false, // should not throw
			],
			'displayName too long - 65 characters' => [
				[
					'signers' => [
						[
							'displayName' => str_repeat('A', 65),
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com']
							]
						]
					]
				],
				true, // should throw
				'Display name must not be longer than 64 characters'
			],
			'displayName too long - 100 characters' => [
				[
					'signers' => [
						[
							'displayName' => str_repeat('B', 100),
							'identifyMethods' => [
								['method' => 'account', 'value' => 'user@example.com']
							]
						]
					]
				],
				true, // should throw
				'Display name must not be longer than 64 characters'
			],
		];
	}

	public static function canSignWithIdentificationDocumentStatusProvider(): array {
		return [
			'disabled identification documents allows signing' => [
				'status' => FileService::IDENTIFICATION_DOCUMENTS_DISABLED,
				'canSign' => true,
			],
			'approved identification documents allows signing' => [
				'status' => FileService::IDENTIFICATION_DOCUMENTS_APPROVED,
				'canSign' => true,
			],
			'need send identification documents blocks signing with correct error code' => [
				'status' => FileService::IDENTIFICATION_DOCUMENTS_NEED_SEND,
				'canSign' => false,
				'expectedCode' => JSActions::ACTION_SIGN_ID_DOC,
			],
			'need approval identification documents blocks signing with correct error code' => [
				'status' => FileService::IDENTIFICATION_DOCUMENTS_NEED_APPROVAL,
				'canSign' => false,
				'expectedCode' => JSActions::ACTION_SIGN_ID_DOC,
			],
		];
	}

	#[DataProvider('canSignWithIdentificationDocumentStatusProvider')]
	public function testCanSignWithIdentificationDocumentStatus(
		int $status,
		bool $canSign,
		?int $expectedCode = null,
	): void {
		$user = $this->createMock(IUser::class);
		$validateHelper = $this->getValidateHelper();

		if ($canSign) {
			try {
				$validateHelper->canSignWithIdentificationDocumentStatus($user, $status);
				$this->assertTrue(true, 'Expected no exception when can sign');
			} catch (LibresignException $e) {
				$this->fail(sprintf('Unexpected exception when user can sign: %s', $e->getMessage()));
			}
		} else {
			try {
				$validateHelper->canSignWithIdentificationDocumentStatus($user, $status);
				$this->fail('Expected LibresignException for pending identification document status');
			} catch (LibresignException $e) {
				$this->assertSame(
					$expectedCode,
					$e->getCode(),
					sprintf(
						'Expected error code %d but got %d: %s',
						$expectedCode,
						$e->getCode(),
						$e->getMessage(),
					),
				);
			}
		}
	}

	public function testCanSignWithIdentificationDocumentStatusThrowsWithCorrectMessage(): void {
		$user = $this->createMock(IUser::class);
		$validateHelper = $this->getValidateHelper();

		try {
			$validateHelper->canSignWithIdentificationDocumentStatus($user, FileService::IDENTIFICATION_DOCUMENTS_NEED_APPROVAL);
			$this->fail('Expected LibresignException');
		} catch (LibresignException $e) {
			$this->assertStringContainsString(
				'approved identification document',
				$e->getMessage(),
				'Error message should mention identification document requirement'
			);
		}
	}

	public static function providerValidateIdDocBelongsToSignRequest(): array {
		return [
			'success - document belongs to sign request' => [
				'nodeId' => 123,
				'signRequestId' => 456,
				'exception' => null,
				'shouldThrow' => false,
			],
			'throws when document not found' => [
				'nodeId' => 123,
				'signRequestId' => 456,
				'exception' => new DoesNotExistException('Not found'),
				'shouldThrow' => true,
			],
			'throws on any database error' => [
				'nodeId' => 123,
				'signRequestId' => 456,
				'exception' => new \Exception('Database error'),
				'shouldThrow' => true,
			],
		];
	}

	#[DataProvider('providerValidateIdDocBelongsToSignRequest')]
	public function testValidateIdDocBelongsToSignRequest(
		int $nodeId,
		int $signRequestId,
		?\Throwable $exception,
		bool $shouldThrow,
	): void {
		if ($exception === null) {
			$idDoc = new IdDocs();
			$idDoc->setFileId($nodeId);
			$idDoc->setSignRequestId($signRequestId);

			$this->idDocsMapper
				->expects($this->once())
				->method('getBySignRequestIdAndNodeId')
				->with($signRequestId, $nodeId)
				->willReturn($idDoc);
		} else {
			$this->idDocsMapper
				->expects($this->once())
				->method('getBySignRequestIdAndNodeId')
				->with($signRequestId, $nodeId)
				->willThrowException($exception);
		}

		$validateHelper = $this->getValidateHelper();

		if ($shouldThrow) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('Not allowed');
		}

		$validateHelper->validateIdDocBelongsToSignRequest($nodeId, $signRequestId);

		if (!$shouldThrow) {
			$this->assertTrue(true);
		}
	}

	#[DataProvider('parentCases')]
	public function testDocumentOfADeletedEnvelopeCannotBeSigned(?int $parentId, bool $parentExists, bool $valid): void {
		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setParentFileId($parentId);
		if (!$parentExists) {
			$this->fileMapper->method('getById')->willThrowException(new DoesNotExistException(''));
		}

		if ($valid) {
			$this->expectNotToPerformAssertions();
		} else {
			$this->expectException(LibresignException::class);
		}

		$this->getValidateHelper()->fileCanBeSigned($file);
	}

	public static function parentCases(): array {
		return [
			'without envelope' => [null, false, true],
			'envelope exists' => [9, true, true],
			'envelope was deleted' => [9, false, false],
		];
	}
}
