<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningHoldException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCA\Libresign\Service\QueuedSigningJobs;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\Signing\External\NativeSigningHold;
use OCA\Libresign\Service\SigningAttemptGuard;
use OCA\Libresign\Service\SignJobCoordinator;
use OCA\Libresign\Service\SignRequest\Error\SignRequestErrorReporter;
use OCA\Libresign\Service\SignRequest\ProgressService;
use OCA\Libresign\Service\SignRequest\StatusCacheService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class SignJobCoordinatorTest extends TestCase {
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private SignFileService&MockObject $signFileService;
	private FolderService&MockObject $folderService;
	private IUserManager&MockObject $userManager;
	private ICredentialsManager&MockObject $credentialsManager;
	private ProgressService&MockObject $progressService;
	private IDBConnection&MockObject $db;
	private LoggerInterface&MockObject $logger;
	private NativeSigningHold&MockObject $nativeSigningHold;
	private SigningWorkflowStatusResolver&MockObject $statusResolver;
	private SigningAttemptGuard&MockObject $attemptGuard;
	private QueuedSigningJobs&MockObject $queuedJobs;
	private IdDocApprovalGuard&MockObject $idDocApprovalGuard;
	private SignJobCoordinator $coordinator;

	protected function setUp(): void {
		parent::setUp();
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->signFileService = $this->createMock(SignFileService::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->credentialsManager = $this->createMock(ICredentialsManager::class);
		$this->progressService = $this->createMock(ProgressService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->nativeSigningHold = $this->createMock(NativeSigningHold::class);
		$this->statusResolver = $this->createMock(SigningWorkflowStatusResolver::class);
		$this->db = $this->createMock(IDBConnection::class);
		$errorReporter = new SignRequestErrorReporter(
			$this->progressService,
			$this->logger,
		);
		$this->attemptGuard = $this->createMock(SigningAttemptGuard::class);
		$this->queuedJobs = $this->createMock(QueuedSigningJobs::class);
		$this->idDocApprovalGuard = $this->createMock(IdDocApprovalGuard::class);
		$this->coordinator = new SignJobCoordinator(
			$this->fileMapper,
			$this->signRequestMapper,
			$this->signFileService,
			$this->folderService,
			$this->userManager,
			$this->credentialsManager,
			$this->progressService,
			$errorReporter,
			$this->logger,
			new FileStatusService($this->fileMapper, $this->createStub(StatusCacheService::class)),
			$this->db,
			$this->idDocApprovalGuard,
			$this->nativeSigningHold,
			$this->statusResolver,
			$this->attemptGuard,
			$this->queuedJobs,
		);
	}

	/** @return array<string, array{FileStatus|null, FileStatus}> */
	public static function statusesBeforeTheQueuedSigning(): array {
		return [
			'nobody signed yet' => [null, FileStatus::ABLE_TO_SIGN],
			'another signer already signed' => [FileStatus::PARTIAL_SIGNED, FileStatus::PARTIAL_SIGNED],
		];
	}

	#[DataProvider('statusesBeforeTheQueuedSigning')]
	public function testAQueuedSigningRefusedForAnExternalSignatureGivesTheDocumentBackItsStatus(?FileStatus $resolved, FileStatus $restored): void {
		[$file, $signRequest] = $this->heldSigning(FileStatus::SIGNING_IN_PROGRESS);
		$signers = [$signRequest];
		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn($signers);
		$this->statusResolver->method('resolve')->with($file, $signers)->willReturn($resolved);
		$this->fileMapper->expects($this->once())->method('update')
			->with($this->callback(function (File $updated) use ($restored): bool {
				$this->assertSame($restored->value, $updated->getStatus());
				return true;
			}));
		$this->signFileService->expects($this->never())->method('sign');
		$this->progressService->expects($this->once())->method('setSignRequestError')
			->with('held-sign-request-uuid', $this->arrayHasKey('message'));

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
	}

	public function testAParallelSigningRefusedForAnExternalSignatureNeverMarksTheDocumentInProgress(): void {
		[, $signRequest] = $this->heldSigning(FileStatus::ABLE_TO_SIGN);
		$this->signRequestMapper->method('getByFileId')->willReturn([$signRequest]);
		$this->fileMapper->expects($this->never())->method('update');
		$this->signFileService->expects($this->never())->method('signSingleFile');

		$this->assertFalse($this->coordinator->runSignSingleFile($this->heldJobArguments()));
	}

	public function testASigningRefusedForAnExternalSignatureCanBeRequestedAgain(): void {
		$this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->attemptGuard->expects($this->once())->method('releaseRefusedAttempt')->with(20);

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
	}

	public function testAQueuedSigningRefusedByTheSigningServiceGivesTheDocumentBackItsStatus(): void {
		[$file, $signRequest] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$signRequest->setMetadata([SigningAttemptGuard::METADATA_KEY => ['jobId' => '6', 'phase' => 'running']]);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->fileMapper->expects($this->once())->method('update')
			->with($this->callback(function (File $updated): bool {
				$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $updated->getStatus());
				return true;
			}));

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
	}

	public function testAParallelSigningRefusedByTheSigningServiceGivesTheDocumentBackItsStatus(): void {
		[$file] = $this->signingRefusedOnlyByTheSigningService(FileStatus::ABLE_TO_SIGN);
		$this->signFileService->method('signSingleFile')
			->willThrowException(new ExternalSigningHoldException('unavailable', NativeSigningHold::CHECK_UNAVAILABLE));

		$this->assertFalse($this->coordinator->runSignSingleFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
	}

	public function testARefusedSigningLeavesTheDocumentInProgressWhileAnotherSignerIsBeingSigned(): void {
		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::SIGNING_IN_PROGRESS->value);
		$heldSigner = new SignRequest();
		$heldSigner->setId(20);
		$heldSigner->setFileId(10);
		$heldSigner->setUuid('held-sign-request-uuid');
		$signerBeingSigned = new SignRequest();
		$signerBeingSigned->setId(21);
		$signerBeingSigned->setFileId(10);
		$signerBeingSigned->setMetadata([SigningAttemptGuard::METADATA_KEY => ['jobId' => '7', 'phase' => 'running']]);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($heldSigner);
		$this->signRequestMapper->method('getByFileId')->willReturn([$heldSigner, $signerBeingSigned]);
		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		$this->nativeSigningHold->method('assertNativeSigningAllowed')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->fileMapper->expects($this->never())->method('update');

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $file->getStatus());
	}

	public function testARefusedSigningLeavesTheDocumentInProgressWhileAnotherSignerWaitsInTheQueue(): void {
		[$file] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->queuedJobs->method('forFile')->with(10)->willReturn([['id' => 5, 'signRequestId' => 21]]);
		$this->fileMapper->expects($this->never())->method('update');

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $file->getStatus());
	}

	public function testAQueuedIdentificationDocumentRefusedForAnExternalSignatureIsReleasedBeforeItsAttemptFails(): void {
		[$file, $signRequest] = $this->heldSigning(FileStatus::SIGNING_IN_PROGRESS);
		$this->signRequestMapper->method('getByFileId')->willReturn([$signRequest]);
		$calls = [];
		$this->idDocApprovalGuard->expects($this->once())->method('releaseQueuedBeforeSigning')
			->with($file, $signRequest)
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'reservation';
			});
		$this->attemptGuard->expects($this->once())->method('releaseRefusedAttempt')->with(20)
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'attempt';
			});

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(['reservation', 'attempt'], $calls);
	}

	public function testARefusalRaisedInsideTheSigningServiceStillReleasesTheIdentificationDocument(): void {
		[$file, $signRequest] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->idDocApprovalGuard->expects($this->once())->method('releaseQueuedBeforeSigning')
			->with($file, $signRequest);

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
	}

	public function testARefusedSigningGivesTheStatusBackWhenTheOtherSignerWasRefusedAtTheSameTime(): void {
		[$file, $held] = $this->heldSigning(FileStatus::SIGNING_IN_PROGRESS);
		$refused = new SignRequest();
		$refused->setId(21);
		$refused->setFileId(10);
		$refused->setMetadata([SigningAttemptGuard::METADATA_KEY => ['jobId' => '8', 'phase' => 'failed']]);
		$this->signRequestMapper->method('getByFileId')->willReturn([$held, $refused]);
		$this->queuedJobs->method('forFile')->with(10)->willReturn([['id' => 8, 'signRequestId' => 21]]);

		$this->assertFalse($this->coordinator->runSignSingleFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
	}

	public function testAQueuedJobOfAnotherSignerKeepsTheDocumentInProgressWhateverItsClass(): void {
		[$file] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->queuedJobs->method('forFile')->with(10)->willReturn([['id' => 6, 'signRequestId' => 21]]);
		$this->fileMapper->expects($this->never())->method('update');

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $file->getStatus());
	}

	public function testARefusedSigningGivesTheStatusBackWhenOnlyItsOwnJobIsQueued(): void {
		[$file] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->queuedJobs->method('forFile')->with(10)->willReturn([['id' => 4, 'signRequestId' => 20]]);

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $file->getStatus());
	}

	public function testARefusedSigningIsStillReportedWhenItsStatusCannotBeGivenBack(): void {
		$this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')
			->willThrowException(new ExternalSigningHoldException('unavailable', NativeSigningHold::CHECK_UNAVAILABLE));
		$this->fileMapper->method('update')->willThrowException(new \RuntimeException('database is down'));
		$this->progressService->expects($this->once())->method('setSignRequestError')
			->with('held-sign-request-uuid', $this->anything(), $this->anything());

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
	}

	public function testAnotherSigningFailureKeepsTheDocumentInProgressForReview(): void {
		[$file] = $this->signingRefusedOnlyByTheSigningService(FileStatus::SIGNING_IN_PROGRESS);
		$this->signFileService->method('sign')->willThrowException(new LibresignException('engine failed', 409));
		$this->fileMapper->expects($this->never())->method('update');
		$this->attemptGuard->expects($this->never())->method('releaseRefusedAttempt');

		$this->assertFalse($this->coordinator->runSignFile($this->heldJobArguments()));
		$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $file->getStatus());
	}

	/** @return array{File, SignRequest} */
	private function signingRefusedOnlyByTheSigningService(FileStatus $status): array {
		$file = new File();
		$file->setId(10);
		$file->setStatus($status->value);
		$file->setUuid('held-file-uuid');
		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setUuid('held-sign-request-uuid');
		$this->fileMapper->method('getById')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->willReturnCallback(static fn (): File => clone $file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);
		$this->signRequestMapper->method('getByFileId')->willReturn([$signRequest]);
		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		return [$file, $signRequest];
	}

	/** @return array{File, SignRequest} */
	private function heldSigning(FileStatus $status): array {
		$file = new File();
		$file->setId(10);
		$file->setStatus($status->value);
		$file->setUuid('held-file-uuid');
		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setUuid('held-sign-request-uuid');
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);
		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		$this->nativeSigningHold->method('assertNativeSigningAllowed')->with($signRequest)
			->willThrowException(new ExternalSigningHoldException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		return [$file, $signRequest];
	}

	/** @return array<string, mixed> */
	private function heldJobArguments(): array {
		return [
			'fileId' => 10,
			'signRequestId' => 20,
			'userId' => '',
			'isExternalSigner' => true,
			'metadata' => [],
			'visibleElements' => [],
		];
	}

	public function testAnonymousCredentialsAreDeletedAfterJobCompletion(): void {
		$this->credentialsManager->expects($this->once())->method('delete')->with('', 'anonymous-cred');
		$this->coordinator->discardJobCredentials(['userId' => '', 'credentialsId' => 'anonymous-cred']);
	}

	public function testExternalSignerCredentialsAreRemovedFromGuestStore(): void {
		$this->credentialsManager->expects($this->once())->method('delete')->with('', 'external-credentials');
		$this->coordinator->discardJobCredentials([
			'userId' => 'document-owner',
			'isExternalSigner' => true,
			'credentialsId' => 'external-credentials',
		]);
	}

	public function testCredentialDeleteFailureDoesNotFailSigning(): void {
		$this->credentialsManager->method('delete')->willThrowException(new \RuntimeException('Temporary store unavailable'));
		$this->logger->expects($this->once())->method('warning');
		$this->coordinator->discardJobCredentials(['userId' => 'user-1', 'credentialsId' => 'cred']);
	}

	public static function jobsStartingLate(): array {
		return [
			'a document queued 30 minutes ago' => ['runSignFile', FileStatus::SIGNING_IN_PROGRESS, 'sign'],
			'a document of an envelope' => ['runSignSingleFile', FileStatus::ABLE_TO_SIGN, 'signSingleFile'],
			'a document of an envelope already marked' => ['runSignSingleFile', FileStatus::SIGNING_IN_PROGRESS, 'signSingleFile'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('jobsStartingLate')]
	public function testTheSigningTimeStartsWhenTheWorkerStarts(string $job, FileStatus $status, string $signMethod): void {
		$file = new File();
		$file->setId(10);
		$file->setStatusEnum($status);
		$file->setMetadata(['status_changed_at' => (new \DateTime('-30 minutes'))->format(\DateTimeInterface::ATOM), 'filesCount' => 3]);
		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setUuid('sign-request-uuid');
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);
		$this->signFileService->method($this->logicalNot($this->equalTo($signMethod)))->willReturnSelf();

		$file->setNodeType('envelope');
		$current = clone $file;
		$current->setUuid('file-uuid');
		$current->setMetadata(['filesCount' => 2]);
		$events = [];
		$this->db->expects($this->once())->method('beginTransaction')->willReturnCallback(function () use (&$events): void {
			$events[] = 'begin';
		});
		$this->fileMapper->expects($this->once())->method('getByIdForUpdate')->with(10)->willReturnCallback(function () use (&$events, $current): File {
			$events[] = 'lock';
			return $current;
		});
		$this->db->expects($this->once())->method('commit')->willReturnCallback(function () use (&$events): void {
			$events[] = 'commit';
		});
		$this->fileMapper->expects($this->once())->method('invalidateEntityCache')->with($current)->willReturnCallback(function () use (&$events): void {
			$events[] = 'invalidate';
		});
		$this->fileMapper->expects($this->once())->method('updateWithoutCache')->willReturnCallback(function (File $updated) use (&$events): File {
			$events[] = 'write';
			$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $updated->getStatus());
			$this->assertGreaterThan(new \DateTime('-1 minute'), new \DateTime($updated->getMetadata()['status_changed_at']));
			$this->assertSame(2, $updated->getMetadata()['filesCount']);
			return $updated;
		});
		$this->signFileService->expects($this->once())->method($signMethod)->willReturnCallback(function () use (&$events, $file): null {
			$this->assertSame(['begin', 'lock', 'write', 'commit', 'invalidate'], $events);
			$this->assertSame(2, $file->getMetadata()['filesCount']);
			return null;
		});

		$this->assertTrue($this->coordinator->{$job}(['fileId' => 10, 'signRequestId' => 20, 'userId' => '', 'isExternalSigner' => true]));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('jobsStartingLate')]
	public function testAFileDeletedWhileTheJobWaitedIsNotSignedNorCachedAgain(string $job, FileStatus $status, string $signMethod): void {
		$file = new File();
		$file->setId(10);
		$file->setStatusEnum($status);
		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setUuid('sign-request-uuid');
		$this->fileMapper->method('getById')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->with(10)->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('deleted'));
		$this->fileMapper->expects($this->once())->method('invalidateCachedEntity')->with($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);
		$this->signFileService->method($this->logicalNot($this->equalTo($signMethod)))->willReturnSelf();
		$this->db->expects($this->once())->method('rollBack');
		$this->fileMapper->expects($this->never())->method('update');
		$this->fileMapper->expects($this->never())->method('updateWithoutCache');
		$this->signFileService->expects($this->never())->method($signMethod);

		$this->assertFalse($this->coordinator->{$job}(['fileId' => 10, 'signRequestId' => 20, 'userId' => '', 'isExternalSigner' => true]));
	}

	public function testRunSignSingleFileMarksInProgressAndDeletesCredentialsOnSuccess(): void {
		$file = new File();
		$file->setId(10);
		$file->setUserId('user1');
		$file->setStatus(FileStatus::DRAFT->value);

		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId($file->getId());
		$signRequest->setUuid('sign-request-uuid-1');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->userManager->expects($this->once())
			->method('get')
			->with('user1')
			->willReturn($user);

		$this->folderService->expects($this->once())
			->method('setUserId')
			->with('user1');

		$file->setUuid('file-uuid');
		$this->fileMapper->method('getByIdForUpdate')->willReturn(clone $file);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);

		$this->progressService->expects($this->once())
			->method('clearSignRequestError')
			->with('sign-request-uuid-1');

		$this->credentialsManager->expects($this->once())
			->method('retrieve')
			->with('user1', 'cred-1')
			->willReturn(['password' => 'pw']);

		$this->signFileService->expects($this->once())
			->method('setPassword')
			->with('pw')
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('setLibreSignFile')
			->with($file)
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('setSignRequest')
			->with($signRequest)
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('setCurrentUser')
			->with($user)
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('storeUserMetadata')
			->with([])
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('setVisibleElements')
			->with([])
			->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('signSingleFile');

		$this->fileMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (File $updated): bool {
				$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $updated->getStatus());
				return true;
			}))
			->willReturnArgument(0);

		$this->credentialsManager->expects($this->once())
			->method('delete')
			->with('user1', 'cred-1');

		$this->assertTrue($this->coordinator->runSignSingleFile([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequest->getId(),
			'userId' => 'user1',
			'isExternalSigner' => false,
			'userUniqueIdentifier' => 'account:user1',
			'friendlyName' => 'User 1',
			'signatureMethod' => 'clickToSign',
			'credentialsId' => 'cred-1',
			'metadata' => [],
			'visibleElements' => [],
		]));
	}

	public function testRunSignSingleFileDeletesCredentialsWhenSigningFails(): void {
		$file = new File();
		$file->setId(30);
		$file->setUserId('user2');
		$file->setStatus(FileStatus::DRAFT->value);

		$signRequest = new SignRequest();
		$signRequest->setId(40);
		$signRequest->setFileId($file->getId());
		$signRequest->setUuid('sign-request-uuid-2');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user2');
		$this->userManager->method('get')->willReturn($user);
		$this->folderService->method('setUserId');

		$file->setUuid('file-uuid');
		$this->fileMapper->method('getByIdForUpdate')->willReturn(clone $file);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);

		$this->progressService->method('clearSignRequestError');

		$this->credentialsManager->method('retrieve')->willReturn(['password' => 'pw2']);

		$this->signFileService->method('setPassword')->willReturnSelf();
		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		$this->signFileService->method('setVisibleElements')->willReturnSelf();
		$this->signFileService->expects($this->once())
			->method('signSingleFile')
			->willThrowException(new \RuntimeException('failure'));

		$this->fileMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (File $updated): bool {
				$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $updated->getStatus());
				return true;
			}))
			->willReturnArgument(0);

		$this->credentialsManager->expects($this->once())
			->method('delete')
			->with('user2', 'cred-2');

		$this->coordinator->runSignSingleFile([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequest->getId(),
			'userId' => 'user2',
			'isExternalSigner' => false,
			'userUniqueIdentifier' => 'account:user2',
			'friendlyName' => 'User 2',
			'signatureMethod' => 'clickToSign',
			'credentialsId' => 'cred-2',
			'metadata' => [],
			'visibleElements' => [],
		]);
	}

	public function testRunSignFileStoresErrorInProgressService(): void {
		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::DRAFT->value);

		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId($file->getId());
		$signRequest->setUuid('sign-request-uuid');

		$file->setUuid('file-uuid');
		$this->fileMapper->method('getByIdForUpdate')->willReturn(clone $file);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);

		$this->progressService->expects($this->once())
			->method('clearSignRequestError')
			->with('sign-request-uuid');
		$this->progressService->expects($this->once())
			->method('setSignRequestError')
			->with('sign-request-uuid', $this->arrayHasKey('message'));
		$this->progressService->expects($this->once())
			->method('setFileError')
			->with('sign-request-uuid', $file->getId(), $this->arrayHasKey('message'));

		$exception = new \Exception('Certificate validation failed', 422);
		$this->signFileService->expects($this->once())
			->method('sign')
			->willThrowException($exception);

		$this->assertFalse($this->coordinator->runSignFile([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequest->getId(),
			'userId' => '',
			'isExternalSigner' => true,
			'userUniqueIdentifier' => 'account:external',
			'friendlyName' => '',
			'signatureMethod' => null,
			'credentialsId' => null,
			'metadata' => [],
			'visibleElements' => [],
		]));
	}

	public function testRunSignSingleFileStoresErrorWhenValidationFails(): void {
		$file = new File();
		$file->setId(50);
		$file->setUserId('user3');
		$file->setStatus(FileStatus::DRAFT->value);

		$signRequest = new SignRequest();
		$signRequest->setId(60);
		$signRequest->setFileId($file->getId());
		$signRequest->setUuid('single-sign-uuid');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user3');
		$this->userManager->method('get')->willReturn($user);
		$this->folderService->method('setUserId');

		$file->setUuid('file-uuid');
		$this->fileMapper->method('getByIdForUpdate')->willReturn(clone $file);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);

		$this->credentialsManager->method('retrieve')->willReturn(null);

		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		$this->signFileService->method('setVisibleElements')->willReturnSelf();

		$this->progressService->expects($this->once())
			->method('clearSignRequestError')
			->with('single-sign-uuid');
		$this->progressService->expects($this->once())
			->method('setSignRequestError')
			->with('single-sign-uuid', $this->arrayHasKey('message'));
		$this->progressService->expects($this->once())
			->method('setFileError')
			->with('single-sign-uuid', $file->getId(), $this->arrayHasKey('message'));

		$exception = new \InvalidArgumentException('Invalid parameters', 400);
		$this->signFileService->method('signSingleFile')->willThrowException($exception);

		$this->fileMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (File $updated): bool {
				$this->assertSame(FileStatus::SIGNING_IN_PROGRESS->value, $updated->getStatus());
				return true;
			}))
			->willReturnArgument(0);

		$this->coordinator->runSignSingleFile([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequest->getId(),
			'userId' => 'user3',
			'isExternalSigner' => false,
			'userUniqueIdentifier' => 'account:user3',
			'friendlyName' => 'User 3',
			'signatureMethod' => 'clickToSign',
			'credentialsId' => null,
			'metadata' => [],
			'visibleElements' => [],
		]);
	}

	public function testRunSignFileWithoutSignRequestId(): void {
		$this->logger->expects($this->once())
			->method('error');

		$this->coordinator->runSignFile([
			'fileId' => 123,
			'userId' => '',
			'isExternalSigner' => true,
			'userUniqueIdentifier' => 'account:test',
			'friendlyName' => '',
			'signatureMethod' => null,
			'credentialsId' => null,
			'metadata' => [],
			'visibleElements' => [],
		]);
	}

	public function testRunSignFileWithEmptyArgumentDoesNotDeleteCredentials(): void {
		$this->credentialsManager->expects($this->never())
			->method('delete');

		$this->coordinator->runSignFile([]);
		$this->addToAssertionCount(1);
	}

	public function testRunSignSingleFileWithEmptyArgumentDoesNotDeleteCredentials(): void {
		$this->credentialsManager->expects($this->never())
			->method('delete');

		$this->coordinator->runSignSingleFile([]);
		$this->addToAssertionCount(1);
	}

	public function testExternalJobUsesItsCapturedStorageContextAndNextJobClearsIt(): void {
		$file = new File();
		$file->setId(10);
		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setUuid('request-uuid');
		$file->setUuid('file-uuid');
		$this->fileMapper->method('getByIdForUpdate')->willReturn(clone $file);
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signRequestMapper->method('getById')->willReturn($signRequest);
		$this->signFileService->method('setLibreSignFile')->willReturnSelf();
		$this->signFileService->method('setSignRequest')->willReturnSelf();
		$this->signFileService->method('setCurrentUser')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		$contexts = [];
		$this->signFileService->expects($this->exactly(2))->method('setSignatureSessionId')
			->willReturnCallback(function (?string $sessionId) use (&$contexts): SignFileService {
				$contexts[] = $sessionId;
				return $this->signFileService;
			});
		$argument = ['fileId' => 10, 'signRequestId' => 20, 'userId' => '', 'isExternalSigner' => true, 'signatureSessionId' => 'browser-request-storage'];

		$this->assertTrue($this->coordinator->runSignFile($argument));
		$argument['isExternalSigner'] = false;
		$this->assertTrue($this->coordinator->runSignFile($argument));
		$this->assertSame(['browser-request-storage', null], $contexts);
	}
}
