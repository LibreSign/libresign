<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OC\AppFramework\Utility\TimeFactory;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\FileTypeMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\FileProcessingValidationException;
use OCA\Libresign\Exception\IdDocsUploadValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdDoc\IdDocsService;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionNotifier;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

/**
 * @internal
 */
final class IdDocsServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IL10N&MockObject $l10n;
	private FileTypeMapper&MockObject $fileTypeMapper;
	private IdDocsMapper&MockObject $idDocsMapper;
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodMapper&Stub $identifyMethodMapper;
	private FileInputValidator&MockObject $fileInputValidator;
	private IdentityDocumentValidator&MockObject $identityDocumentValidator;
	private RequestSignatureService&MockObject $requestSignatureService;
	private TimeFactory&Stub $timeFactory;
	private IAppConfig&Stub $appConfig;
	private IUserManager&MockObject $userManager;
	private IdDocSubmissionNotifier&MockObject $submissionNotifier;

	protected function setUp(): void {
		parent::setUp();
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->fileTypeMapper = $this->createMock(FileTypeMapper::class);
		$this->idDocsMapper = $this->createMock(IdDocsMapper::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodMapper = $this->createStub(IdentifyMethodMapper::class);
		$this->fileInputValidator = $this->createMock(FileInputValidator::class);
		$this->identityDocumentValidator = $this->createMock(IdentityDocumentValidator::class);
		$this->requestSignatureService = $this->createMock(RequestSignatureService::class);
		$this->timeFactory = $this->createStub(TimeFactory::class);
		$this->appConfig = $this->createStub(IAppConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->submissionNotifier = $this->createMock(IdDocSubmissionNotifier::class);
	}

	private function getIdDocsService(bool $mockStorage = true): IdDocsService {
		if ($mockStorage) {
			$this->requestSignatureService->method('prepareStorageForSave')->willReturnArgument(0);
		}
		return new IdDocsService(
			$this->l10n,
			$this->fileTypeMapper,
			$this->fileInputValidator,
			$this->identityDocumentValidator,
			$this->requestSignatureService,
			$this->idDocsMapper,
			$this->fileMapper,
			$this->signRequestMapper,
			$this->identifyMethodMapper,
			$this->timeFactory,
			$this->appConfig,
			$this->userManager,
			$this->createStub(IDBConnection::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
			$this->submissionNotifier,
		);
	}

	#[DataProvider('batchSigners')]
	public function testCA01CA02CA06QueuesOneNoticePerDocumentAndFlushesAfterwards(bool $authenticated): void {
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => [], 'ADDRESS' => []]);
		$nextFileId = 31;
		$this->requestSignatureService->method('saveFile')->willReturnCallback(
			static function () use (&$nextFileId): \OCA\Libresign\Db\File {
				$saved = new \OCA\Libresign\Db\File();
				$saved->setId($nextFileId++);
				return $saved;
			},
		);
		$nextRequestId = 90;
		$this->signRequestMapper->method('insert')->willReturnCallback(static function (SignRequest $request) use (&$nextRequestId): SignRequest {
			$request->setId($nextRequestId++);
			return $request;
		});
		$this->idDocsMapper->method('save')->willReturnCallback(
			static function (int $fileId, int $signRequestId, ?string $uid, string $type): IdDocs {
				$document = new IdDocs();
				$document->setFileId($fileId);
				$document->setSignRequestId($signRequestId);
				$document->setFileType($type);
				return $document;
			},
		);
		$calls = [];
		$this->submissionNotifier->method('queue')->willReturnCallback(
			function (IdDocs $document, $file, SignRequest $request, ?string $uploader) use (&$calls): void {
				$calls[] = sprintf(
					'queue:%s:%s:file%d:doc%d:request%d:doc%d',
					$uploader ?? 'guest', $document->getFileType(), $file->getId(), $document->getFileId(),
					$request->getId(), $document->getSignRequestId(),
				);
			},
		);
		$this->submissionNotifier->method('flushCommitted')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'flush';
		});

		$this->upload($authenticated, [['type' => 'IDENTIFICATION'], ['type' => 'ADDRESS']]);

		// Account uploads get one new sign request per file; a guest upload
		// reuses the sign request it was given.
		[$first, $second] = $authenticated ? [90, 91] : [55, 55];
		$uploader = $authenticated ? 'maria' : 'guest';
		$this->assertSame([
			"queue:$uploader:IDENTIFICATION:file31:doc31:request$first:doc$first",
			"queue:$uploader:ADDRESS:file32:doc32:request$second:doc$second",
			'flush',
		], $calls);
	}

	#[DataProvider('batchSigners')]
	public function testCA05FailedUploadDoesNotNotify(bool $authenticated): void {
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->requestSignatureService->method('saveFile')->willThrowException(new \RuntimeException('Synthetic failure'));
		$this->submissionNotifier->expects($this->never())->method('queue');
		$this->submissionNotifier->expects($this->never())->method('flushCommitted');

		$this->expectException(\RuntimeException::class);
		$this->upload($authenticated, [['type' => 'IDENTIFICATION']]);
	}

	private function upload(bool $authenticated, array $files): void {
		if ($authenticated) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('maria');
			$user->method('getDisplayName')->willReturn('Maria');
			$this->getIdDocsService()->addIdDocs($files, $user);
			return;
		}
		$request = new SignRequest();
		$request->setId(55);
		$this->getIdDocsService()->addFilesToDocumentFolder($files, $request);
	}

	public function testValidateIdDocsUsesFocusedValidators(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('user1');
		$file = [
			'type' => 'IDENTIFICATION',
			'file' => ['base64' => 'encoded'],
		];

		$this->fileTypeMapper->method('getTypes')->willReturn([
			'IDENTIFICATION' => [],
		]);
		$this->identityDocumentValidator->expects($this->once())
			->method('validateFileTypeExists')
			->with('IDENTIFICATION');
		$this->fileInputValidator->expects($this->once())
			->method('validateNewFile')
			->with($file, FileInputValidator::TYPE_ACCOUNT_DOCUMENT, $user);
		$this->identityDocumentValidator->expects($this->once())
			->method('validateUserHasNoFileWithThisType')
			->with('user1', 'IDENTIFICATION');

		$this->getIdDocsService()->validateIdDocs([$file], $user);
	}

	public function testDeleteIdDocAsApproverBypassesOwnershipCheck(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('approver1');

		$this->identityDocumentValidator->method('userCanApproveValidationDocuments')
			->with($user, false)
			->willReturn(true);

		$idDocs = new \OCA\Libresign\Db\IdDocs();
		$idDocs->setFileId(10);

		$this->idDocsMapper->method('getByNodeId')
			->with(123)
			->willReturn($idDocs);

		$file = new \OCA\Libresign\Db\File();
		$this->fileMapper->method('lockForIdDocDecision')
			->with(10)
			->willReturn($file);

		$this->idDocsMapper->expects($this->once())->method('deleteIfUnrejected')->with($idDocs)->willReturn(true);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$service = $this->getIdDocsService();
		$service->deleteIdDoc(123, $user);
	}

	public function testDeleteIdDocAsNonApproverValidatesOwnership(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('user1');

		$this->identityDocumentValidator->method('userCanApproveValidationDocuments')
			->with($user, false)
			->willReturn(false);

		$this->identityDocumentValidator->expects($this->once())
			->method('validateIdDocIsOwnedByUser')
			->with(123, 'user1');

		$idDocs = new \OCA\Libresign\Db\IdDocs();
		$idDocs->setFileId(10);

		$this->idDocsMapper->method('getByUserIdAndNodeId')
			->with('user1', 123)
			->willReturn($idDocs);

		$file = new \OCA\Libresign\Db\File();
		$this->fileMapper->method('lockForIdDocDecision')
			->with(10)
			->willReturn($file);

		$service = $this->getIdDocsService();
		$this->idDocsMapper->expects($this->once())->method('deleteIfUnrejected')->with($idDocs)->willReturn(true);
		$service->deleteIdDoc(123, $user);
	}

	#[DataProvider('rejectedAccountDocumentActors')]
	public function testRejectedAccountDocumentCannotBeDeletedEvenByReviewer(bool $isReviewer): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($isReviewer ? 'reviewer-1' : 'signer-1');
		$this->identityDocumentValidator->method('userCanApproveValidationDocuments')
			->with($user, false)->willReturn($isReviewer);
		$document = new IdDocs();
		$document->setFileId(10);
		$document->setRejectedAt(new \DateTime('2026-11-20T00:00:00Z'));
		$document->setRejectedBy('reviewer-1');
		$document->setRejectionReason('Expired identification document');
		if ($isReviewer) {
			$this->idDocsMapper->expects($this->once())->method('getByNodeId')
				->with(123)->willReturn($document);
		} else {
			$this->identityDocumentValidator->expects($this->once())
				->method('validateIdDocIsOwnedByUser')->with(123, 'signer-1');
			$this->idDocsMapper->expects($this->once())->method('getByUserIdAndNodeId')
				->with('signer-1', 123)->willReturn($document);
		}
		$this->idDocsMapper->expects($this->never())->method('deleteIfUnrejected');
		$this->fileMapper->expects($this->never())->method('delete');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Rejected documents are retained for audit purposes.');
		$this->getIdDocsService()->deleteIdDoc(123, $user);
	}

	public static function rejectedAccountDocumentActors(): array {
		return [
			'authorized reviewer cannot erase audit history' => [true],
			'document owner cannot erase audit history' => [false],
		];
	}

	public function testRejectedGuestDocumentCannotBeDeletedUsingItsOriginalSignRequest(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$document = new IdDocs();
		$document->setFileId(10);
		$document->setRejectedAt(new \DateTime('2026-11-20T00:00:00Z'));
		$document->setRejectionReason('Unreadable scan');
		$this->identityDocumentValidator->expects($this->once())
			->method('validateIdDocBelongsToSignRequest')->with(123, 55);
		$this->idDocsMapper->expects($this->once())
			->method('getBySignRequestIdAndNodeId')->with(55, 123)->willReturn($document);
		$this->idDocsMapper->expects($this->never())->method('deleteIfUnrejected');
		$this->fileMapper->expects($this->never())->method('delete');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Rejected documents are retained for audit purposes.');
		$this->getIdDocsService()->deleteIdDocBySignRequest(123, $signRequest);
	}

	public function testDeleteIdDocBySignRequestValidatesAndDeletes(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);

		$this->identityDocumentValidator->expects($this->once())
			->method('validateIdDocBelongsToSignRequest')
			->with(123, 55);

		$idDocs = new \OCA\Libresign\Db\IdDocs();
		$idDocs->setFileId(10);

		$this->idDocsMapper->method('getBySignRequestIdAndNodeId')
			->with(55, 123)
			->willReturn($idDocs);

		$file = new \OCA\Libresign\Db\File();
		$this->fileMapper->method('lockForIdDocDecision')
			->with(10)
			->willReturn($file);

		$this->idDocsMapper->expects($this->once())->method('deleteIfUnrejected')->with($idDocs)->willReturn(true);
		$this->fileMapper->expects($this->once())->method('delete')->with($file);

		$service = $this->getIdDocsService();
		$service->deleteIdDocBySignRequest(123, $signRequest);
	}

	#[DataProvider('deletionRoutes')]
	public function testConcurrentRejectionDoesNotDeleteTheFile(bool $account): void {
		$doc = new IdDocs();
		$doc->setId(17);
		$doc->setFileId(10);
		$file = new \OCA\Libresign\Db\File();
		$this->fileMapper->method('lockForIdDocDecision')->with(10)->willReturn($file);
		$this->idDocsMapper->expects($this->once())->method('deleteIfUnrejected')->with($doc)->willReturn(false);
		$this->fileMapper->expects($this->never())->method('delete');
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Rejected documents are retained for audit purposes.');
		if ($account) {
			$user = $this->createMock(IUser::class);
			$this->identityDocumentValidator->method('userCanApproveValidationDocuments')->willReturn(true);
			$this->idDocsMapper->method('getByNodeId')->willReturn($doc);
			$this->getIdDocsService()->deleteIdDoc(123, $user);
		} else {
			$request = new SignRequest();
			$request->setId(55);
			$this->idDocsMapper->method('getBySignRequestIdAndNodeId')->willReturn($doc);
			$this->getIdDocsService()->deleteIdDocBySignRequest(123, $request);
		}
	}

	public static function deletionRoutes(): array {
		return ['account or reviewer' => [true], 'linked external signer' => [false]];
	}

	public function testDeleteIdDocBySignRequestThrowsOnInvalidDoc(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);

		$this->identityDocumentValidator->method('validateIdDocBelongsToSignRequest')
			->with(123, 55)
			->willThrowException(new \OCA\Libresign\Exception\LibresignException('Not allowed'));

		$this->expectException(\OCA\Libresign\Exception\LibresignException::class);
		$this->expectExceptionMessage('Not allowed');

		$service = $this->getIdDocsService();
		$service->deleteIdDocBySignRequest(123, $signRequest);
	}
	public function testAddFilesToDocumentFolderStoresFilesUnderTheOwnerOfTheSignedFile(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$signRequest->setFileId(10);

		$signedFile = new \OCA\Libresign\Db\File();
		$signedFile->setUserId('owner');
		$this->fileMapper->method('getById')
			->with(10)
			->willReturn($signedFile);

		$owner = $this->createMock(IUser::class);
		$this->userManager->method('get')
			->with('owner')
			->willReturn($owner);

		$this->fileTypeMapper->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);

		$savedFile = new \OCA\Libresign\Db\File();
		$savedFile->setId(77);
		$this->requestSignatureService->expects($this->once())
			->method('saveFile')
			->willReturnCallback(function (array $data) use ($owner, $signRequest, $savedFile): \OCA\Libresign\Db\File {
				$this->assertSame($owner, $data['userManager']);
				$this->assertSame($signRequest, $data['signRequest']);
				$this->assertSame('id-front.pdf', $data['name']);
				return $savedFile;
			});

		$this->idDocsMapper->expects($this->once())
			->method('save')
			->with(77, 55, null, 'IDENTIFICATION');

		$service = $this->getIdDocsService();
		$service->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'name' => 'id-front.pdf', 'base64' => 'ZmFrZQ==']],
			$signRequest,
		);
	}

	/**
	 * The `file` entry is the same HTTP payload as the signature request's,
	 * so its node id is normalized at this boundary too and reaches
	 * saveFile() as an int.
	 */
	public function testAddFilesToDocumentFolderNormalizesTheNodeIdOfEachFile(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$signRequest->setFileId(10);
		$this->fileMapper->method('getById')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('no'));
		$this->fileTypeMapper->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);
		$this->fileInputValidator->expects($this->once())
			->method('normalizeNodeId')
			->with(['nodeId' => '9007199254740993'], FileInputValidator::TYPE_ACCOUNT_DOCUMENT)
			->willReturn(['nodeId' => 9007199254740993]);

		$savedFile = new \OCA\Libresign\Db\File();
		$savedFile->setId(77);
		$this->requestSignatureService->expects($this->once())
			->method('saveFile')
			->willReturnCallback(function (array $data) use ($savedFile): \OCA\Libresign\Db\File {
				$this->assertSame(9007199254740993, $data['file']['nodeId']);
				return $savedFile;
			});

		$service = $this->getIdDocsService();
		$service->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'name' => 'id-front.pdf', 'file' => ['nodeId' => '9007199254740993']]],
			$signRequest,
		);
	}

	public function testAddIdDocsReportsAnInvalidNodeIdWithTheIndexOfTheFile(): void {
		$user = $this->createMock(IUser::class);
		$this->fileInputValidator->expects($this->exactly(2))
			->method('normalizeNodeId')
			->with($this->anything(), FileInputValidator::TYPE_ACCOUNT_DOCUMENT)
			->willReturnCallback(static function (array $file): array {
				if (($file['nodeId'] ?? null) === 'temp-node') {
					throw new LibresignException('File type: Account document. Invalid fileID.');
				}
				return $file;
			});
		$this->requestSignatureService->expects($this->never())->method('saveFile');

		$service = $this->getIdDocsService();
		try {
			$service->addIdDocs(
				[
					['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']],
					['type' => 'IDENTIFICATION', 'file' => ['nodeId' => 'temp-node']],
				],
				$user,
			);
			$this->fail('An invalid node id must be rejected');
		} catch (LibresignException $e) {
			$this->assertSame(
				['type' => 'danger', 'file' => 1, 'message' => 'File type: Account document. Invalid fileID.'],
				json_decode($e->getMessage(), true),
			);
		}
	}

	public function testAddFilesToDocumentFolderWithoutResolvableOwnerKeepsCurrentBehaviour(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$signRequest->setFileId(10);

		$signedFile = new \OCA\Libresign\Db\File();
		$signedFile->setUserId('deleted-owner');
		$this->fileMapper->method('getById')
			->with(10)
			->willReturn($signedFile);

		$this->userManager->method('get')
			->with('deleted-owner')
			->willReturn(null);

		$this->fileTypeMapper->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);

		$savedFile = new \OCA\Libresign\Db\File();
		$savedFile->setId(77);
		$this->requestSignatureService->expects($this->once())
			->method('saveFile')
			->willReturnCallback(function (array $data) use ($savedFile): \OCA\Libresign\Db\File {
				$this->assertArrayNotHasKey('userManager', $data);
				return $savedFile;
			});

		$this->idDocsMapper->expects($this->once())
			->method('save')
			->with(77, 55, null, 'IDENTIFICATION');

		$service = $this->getIdDocsService();
		$service->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'base64' => 'ZmFrZQ==']],
			$signRequest,
		);
	}

	public function testAddFilesToDocumentFolderWithoutSignedFileRowKeepsCurrentBehaviour(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$signRequest->setFileId(10);

		$this->fileMapper->method('getById')
			->with(10)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('missing'));

		$this->userManager->expects($this->never())
			->method('get');

		$this->fileTypeMapper->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);

		$savedFile = new \OCA\Libresign\Db\File();
		$savedFile->setId(77);
		$this->requestSignatureService->expects($this->once())
			->method('saveFile')
			->willReturnCallback(function (array $data) use ($savedFile): \OCA\Libresign\Db\File {
				$this->assertArrayNotHasKey('userManager', $data);
				return $savedFile;
			});

		$service = $this->getIdDocsService();
		$service->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'base64' => 'ZmFrZQ==']],
			$signRequest,
		);
	}

	public function testAddFilesToDocumentFolderDoesNotHideUnexpectedFailuresWhenResolvingTheOwner(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$signRequest->setFileId(10);

		$this->fileMapper->method('getById')
			->with(10)
			->willThrowException(new \RuntimeException('database unavailable'));

		$this->fileTypeMapper->method('getTypes')
			->willReturn(['IDENTIFICATION' => ['type' => 'IDENTIFICATION']]);

		$this->requestSignatureService->expects($this->never())
			->method('saveFile');

		$service = $this->getIdDocsService();
		$this->expectException(\RuntimeException::class);
		$service->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'base64' => 'ZmFrZQ==']],
			$signRequest,
		);
	}

	/**
	 * An upload batch cannot contain two active identity documents of the same
	 * type even if the database has none before the request starts.
	 * This protects the one-active-document invariant before any file is saved.
	 */
	#[DataProvider('batchSigners')]
	public function testDuplicateDocumentTypeInSameUploadBatchIsRejectedBeforePersistence(bool $authenticated): void {
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$this->requestSignatureService->expects($this->never())->method('saveFile');
		$this->idDocsMapper->expects($this->never())->method('save');

		$files = [
			0 => ['type' => 'IDENTIFICATION', 'file' => ['base64' => 'Zmlyc3Q=']],
			1 => ['type' => 'IDENTIFICATION', 'file' => ['base64' => 'c2Vjb25k']],
		];

		try {
			if ($authenticated) {
				$user = $this->createMock(IUser::class);
				$user->method('getUID')->willReturn('synthetic-user');
				$this->getIdDocsService()->addIdDocs($files, $user);
			} else {
				$signRequest = new SignRequest();
				$signRequest->setId(55);
				$this->getIdDocsService()->addFilesToDocumentFolder($files, $signRequest);
			}
			$this->fail('Duplicate document types in one request must not be saved');
		} catch (IdDocsUploadValidationException $exception) {
			$this->assertSame(
				['type' => 'danger', 'file' => 1, 'message' => 'A file of this type has been associated.'],
				json_decode($exception->getMessage(), true),
			);
		}
	}

	/**
	 * An external signer must see which file is blocked by an existing active
	 * document, rather than a generic upload failure.
	 */
	public function testExternalReplacementIsRejectedWithIndexedBusinessErrorWhenActiveDocumentExists(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$this->identityDocumentValidator->method('validateSignRequestHasNoActiveFileWithType')
			->with(55, 'IDENTIFICATION')
			->willThrowException(new LibresignException('A file of this type has been associated.'));
		$this->requestSignatureService->expects($this->never())->method('saveFile');

		try {
			$this->getIdDocsService()->addFilesToDocumentFolder(
				[2 => ['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']]],
				$signRequest,
			);
			$this->fail('An existing active document must block a replacement');
		} catch (IdDocsUploadValidationException $exception) {
			$this->assertSame(
				['type' => 'danger', 'file' => 2, 'message' => 'A file of this type has been associated.'],
				json_decode($exception->getMessage(), true),
			);
		}
	}

	public function testExternalValidationPreservesUnexpectedStorageFailureForController(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(55);
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$this->identityDocumentValidator->method('validateSignRequestHasNoActiveFileWithType')
			->willThrowException(new \RuntimeException('Synthetic database error'));
		$this->requestSignatureService->expects($this->never())->method('saveFile');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Synthetic database error');
		$this->getIdDocsService()->addFilesToDocumentFolder(
			[['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']]],
			$signRequest,
		);
	}

	public function testExternalUploadChecksActiveDocumentsAfterTakingParentLock(): void {
		$request = new SignRequest();
		$request->setId(55);
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$locked = false;
		$this->signRequestMapper->expects($this->once())->method('lockForIdDocUpload')->with(55)
			->willReturnCallback(static function () use (&$locked): void {
				$locked = true;
			});
		$this->identityDocumentValidator->expects($this->once())->method('validateSignRequestHasNoActiveFileWithType')
			->with(55, 'IDENTIFICATION')->willReturnCallback(function () use (&$locked): never {
				$this->assertTrue($locked);
				throw new LibresignException('A file of this type has been associated.');
			});
		$this->requestSignatureService->expects($this->never())->method('saveFile');
		$this->expectException(IdDocsUploadValidationException::class);
		$this->getIdDocsService()->addFilesToDocumentFolder([['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']]], $request);
	}

	public function testAccountUploadRechecksActiveDocumentUnderLock(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$locked = false;
		$this->idDocsMapper->expects($this->once())->method('prepareAccountUploadLock')->with('user1')->willReturn(7);
		$this->idDocsMapper->expects($this->once())->method('lockForAccountUpload')->with(7)
			->willReturnCallback(static function () use (&$locked): void {
				$locked = true;
			});
		$checks = 0;
		$this->identityDocumentValidator->expects($this->exactly(2))->method('validateUserHasNoFileWithThisType')
			->with('user1', 'IDENTIFICATION')->willReturnCallback(function () use (&$locked, &$checks): void {
				if (++$checks === 2) {
					$this->assertTrue($locked);
					throw new LibresignException('Another upload already associated this document type');
				}
				$this->assertFalse($locked);
			});
		$this->requestSignatureService->expects($this->never())->method('saveFile');
		$this->expectException(IdDocsUploadValidationException::class);
		$this->getIdDocsService()->addIdDocs([['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']]], $user);
	}

	public function testFailedExternalBatchRemovesOnlyNewStorageNodes(): void {
		$request = new SignRequest();
		$request->setId(55);
		$this->fileTypeMapper->method('getTypes')->willReturn(['FIRST' => [], 'SECOND' => [], 'THIRD' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);
		$first = $this->createMock(\OCP\Files\Node::class);
		$existing = $this->createMock(\OCP\Files\Node::class);
		$last = $this->createMock(\OCP\Files\Node::class);
		$first->expects($this->once())->method('delete');
		$existing->expects($this->never())->method('delete');
		$last->expects($this->once())->method('delete');
		$this->requestSignatureService->expects($this->exactly(3))->method('prepareStorageForSave')
			->willReturnCallback(static function (array $data, callable $track) use ($first, $existing, $last): array {
				$node = match ($data['type']) {
					'FIRST' => $first,
					'SECOND' => $existing,
					'THIRD' => $last,
				};
				if ($data['type'] !== 'SECOND') {
					$track($node);
				}
				$data['file']['fileNode'] = $node;
				return $data;
			});
		$saved = new \OCA\Libresign\Db\File();
		$saved->setId(77);
		$old = new \OCA\Libresign\Db\File();
		$old->setId(78);
		$this->requestSignatureService->expects($this->exactly(3))->method('saveFile')
			->willReturnCallback(static fn (array $data): File => match ($data['type']) {
				'FIRST' => $saved,
				'SECOND' => $old,
				'THIRD' => throw new \RuntimeException('Third document persistence failed'),
			});
		$this->idDocsMapper->expects($this->exactly(2))->method('save');
		$this->fileMapper->expects($this->exactly(2))->method('invalidateCachedEntity');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Third document persistence failed');
		$this->getIdDocsService(false)->addFilesToDocumentFolder([
			['type' => 'FIRST', 'file' => ['base64' => 'ZmFrZQ==']],
			['type' => 'SECOND', 'file' => ['nodeId' => 123]],
			['type' => 'THIRD', 'file' => ['base64' => 'ZmFrZQ==']],
		], $request);
	}

	public function testDistinctDocumentTypesInSameBatchAreAcceptedForValidation(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('synthetic-user');
		$this->fileTypeMapper->method('getTypes')->willReturn([
			'IDENTIFICATION' => [],
			'PROOF_OF_ADDRESS' => [],
		]);
		$types = [];
		$validatedFiles = [];
		$this->identityDocumentValidator->expects($this->exactly(2))->method('validateFileTypeExists')
			->willReturnCallback(static function (string $type) use (&$types): void {
				$types[] = $type;
			});
		$this->fileInputValidator->expects($this->exactly(2))->method('validateNewFile')
			->willReturnCallback(static function (array $file, int $type, ?IUser $owner) use (&$validatedFiles): void {
				$validatedFiles[] = [$file, $type, $owner];
			});

		$files = [
			['type' => 'IDENTIFICATION', 'file' => ['base64' => 'Zmlyc3Q=']],
			['type' => 'PROOF_OF_ADDRESS', 'file' => ['base64' => 'c2Vjb25k']],
		];
		$this->getIdDocsService()->validateIdDocs($files, $user);
		$this->assertSame(['IDENTIFICATION', 'PROOF_OF_ADDRESS'], $types);
		$this->assertSame([
			[$files[0], FileInputValidator::TYPE_ACCOUNT_DOCUMENT, $user],
			[$files[1], FileInputValidator::TYPE_ACCOUNT_DOCUMENT, $user],
		], $validatedFiles);
	}

	public static function batchSigners(): array {
		return [
			'authenticated account document batch' => [true],
			'external signer document batch' => [false],
		];
	}

	public function testValidateIdDocsPreservesExpectedValidationMessageAndFileIndex(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('synthetic-user');
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('validateNewFile')
			->willThrowException(new LibresignException('Invalid fileID.'));

		try {
			$this->getIdDocsService()->validateIdDocs(
				[['type' => 'IDENTIFICATION', 'file' => ['nodeId' => 12]]],
				$user,
			);
			$this->fail('Expected a file-indexed validation error');
		} catch (IdDocsUploadValidationException $exception) {
			$this->assertSame(
				['type' => 'danger', 'file' => 0, 'message' => 'Invalid fileID.'],
				json_decode($exception->getMessage(), true),
			);
		}
	}

	public function testValidateIdDocsDoesNotReclassifyUnexpectedInfrastructureFailure(): void {
		$user = $this->createMock(IUser::class);
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('validateNewFile')
			->willThrowException(new \RuntimeException('internal-canary-123'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('internal-canary-123');

		$this->getIdDocsService()->validateIdDocs(
			[['type' => 'IDENTIFICATION', 'file' => ['nodeId' => 12]]],
			$user,
		);
	}

	public static function saveFileErrorCases(): array {
		return [
			'authenticated: classified file validation' => [true, true],
			'external signer: classified file validation' => [false, true],
			'authenticated: unclassified LibresignException' => [true, false],
			'external signer: unclassified LibresignException' => [false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('saveFileErrorCases')]
	public function testSaveFileOnlyExposesExplicitlyClassifiedErrors(bool $authenticated, bool $safe): void {
		$files = [2 => ['type' => 'IDENTIFICATION', 'file' => ['base64' => 'ZmFrZQ==']]];
		$this->fileTypeMapper->method('getTypes')->willReturn(['IDENTIFICATION' => []]);
		$this->fileInputValidator->method('normalizeNodeId')->willReturnArgument(0);

		$exception = $safe
			? new FileProcessingValidationException('Invalid URL file')
			: new LibresignException('internal-canary-123: unexpected storage failure');
		$this->requestSignatureService->expects($this->once())
			->method('saveFile')
			->willThrowException($exception);

		$service = $this->getIdDocsService();
		try {
			if ($authenticated) {
				$service->addIdDocs($files, $this->createMock(IUser::class));
			} else {
				$signRequest = new SignRequest();
				$signRequest->setId(55);
				$service->addFilesToDocumentFolder($files, $signRequest);
			}
			$this->fail('Expected a failed upload');
		} catch (IdDocsUploadValidationException $e) {
			$this->assertTrue($safe, 'Unclassified failures must not become user-visible validation errors');
			$this->assertSame(
				['type' => 'danger', 'file' => 2, 'message' => 'Invalid URL file'],
				json_decode($e->getMessage(), true),
			);
			$this->assertSame($exception, $e->getPrevious());
		} catch (LibresignException $e) {
			$this->assertFalse($safe, 'Classified errors must retain their file-indexed details');
			$this->assertSame($exception, $e);
		}
	}

}
