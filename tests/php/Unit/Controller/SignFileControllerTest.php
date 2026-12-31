<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OCA\Libresign\Controller\SignFileController;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\SigningErrorHandler;
use OCA\Libresign\Service\AsyncSigningService;
use OCA\Libresign\Service\EmailSignerElementsService;
use OCA\Libresign\Service\IdentifyMethod\AbstractIdentifyMethod;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionService;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\Signing\External\NativeSigningHold;
use OCA\Libresign\Service\Signing\SigningPreparationService;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Worker\WorkerConfiguration;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SignFileControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private IL10N&MockObject $l10n;
	private SignRequestMapper&MockObject $signRequestMapper;
	private IUserSession&MockObject $userSession;
	private SigningRequestValidator&Stub $signingRequestValidator;
	private SignFileService&MockObject $signFileService;
	private LoggerInterface&MockObject $logger;
	private EmailSignerElementsService&MockObject $emailSignerElementsService;
	private SigningPreparationService&MockObject $signingPreparationService;
	private WorkerConfiguration&MockObject $workerConfiguration;
	private AsyncSigningService&MockObject $asyncSigningService;
	private NativeSigningHold&MockObject $nativeSigningHold;
	private SigningErrorHandler $errorHandler;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->signingRequestValidator = $this->createStub(SigningRequestValidator::class);
		$this->signFileService = $this->createMock(SignFileService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->emailSignerElementsService = $this->createMock(EmailSignerElementsService::class);
		$this->signingPreparationService = $this->createMock(SigningPreparationService::class);
		$this->signingPreparationService->method('prepare')->willReturn(['userIdentifier' => 'test-uid', 'metadata' => []]);
		$this->workerConfiguration = $this->createMock(WorkerConfiguration::class);
		$this->asyncSigningService = $this->createMock(AsyncSigningService::class);
		$this->nativeSigningHold = $this->createMock(NativeSigningHold::class);
		$this->errorHandler = $this->createMock(SigningErrorHandler::class);
	}

	public function testSignerCodeRequestAllowsOmittedOptionalMethods(): void {
		$this->signRequestMapper->method('getBySignerUuidAndUserId')
			->willThrowException(new \RuntimeException('not found'));
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid data to sign file');
		$this->getController()->requestCodeBySignerUuid('missing-uuid');
	}

	public function testFileCodeRequestAllowsOmittedOptionalMethods(): void {
		$this->signRequestMapper->method('getByFileIdAndUserId')
			->willThrowException(new \RuntimeException('not found'));
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid data to sign file');
		$this->getController()->requestCodeByFileId(123);
	}

	private function getController(): SignFileController {
		return new SignFileController(
			$this->request,
			$this->l10n,
			$this->signRequestMapper,
			$this->userSession,
			$this->signingRequestValidator,
			$this->signFileService,
			$this->signingPreparationService,
			$this->workerConfiguration,
			$this->asyncSigningService,
			$this->errorHandler,
			$this->createStub(SignatureRejectionService::class),
			$this->emailSignerElementsService,
			$this->logger,
			$this->nativeSigningHold,
		);
	}

	/**
	 * Regression for #8365: the approver requests the code with the uuid of
	 * the identification document, not with a signer uuid. The code must go
	 * to the approver's own sign request, resolved the same way sign() does.
	 */
	public static function idDocApprovalSources(): array {
		return [
			'query string' => [null, 'true'],
			'JSON body' => ['true', null],
		];
	}

	#[DataProvider('idDocApprovalSources')]
	public function testRequestCodeBySignerUuidInIdDocApprovalContextUsesTheApproverSignRequest(?string $bodyValue, ?string $queryValue): void {
		$approver = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($approver);
		$this->request->method('getParam')->with('idDocApproval')->willReturn($queryValue);

		$idDoc = new FileEntity();
		$idDoc->setId(10);
		$approverSignRequest = new SignRequest();
		$approverSignRequest->setId(77);
		$approverSignRequest->setFileId(10);

		$this->signFileService->expects($this->once())
			->method('getFileByUuid')
			->with('file-uuid')
			->willReturn($idDoc);
		$this->signFileService->expects($this->once())
			->method('getSignRequestToSign')
			->with($idDoc, null, $approver)
			->willReturn($approverSignRequest);
		// The uploader's sign request is never used to pick where the code goes.
		$this->signRequestMapper->expects($this->never())
			->method('getBySignerUuidAndUserId');
		$this->signFileService->method('getFile')->with(10)->willReturn($idDoc);
		$this->signFileService->expects($this->once())
			->method('requestCode')
			->with($approverSignRequest, 'account', 'emailToken');

		$response = $this->getController()->requestCodeBySignerUuid('file-uuid', 'account', 'emailToken', $bodyValue);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Verification code sent.', $response->getData()['message']);
	}

	public function testRequestCodeBySignerUuidWithoutIdDocApprovalKeepsTheSignerLookup(): void {
		$this->request->expects($this->atLeast(1))->method('getParam')->willReturnMap([
			['idDocApproval', null, null],
		]);

		$signRequest = new SignRequest();
		$signRequest->setId(5);
		$signRequest->setFileId(3);
		$file = new FileEntity();
		$file->setId(3);

		$this->signRequestMapper->expects($this->once())
			->method('getBySignerUuidAndUserId')
			->with('signer-uuid')
			->willReturn($signRequest);
		$this->signFileService->expects($this->never())->method('getFileByUuid');
		$this->signFileService->expects($this->never())->method('getSignRequestToSign');
		$this->signFileService->method('getFile')->with(3)->willReturn($file);
		$this->signFileService->expects($this->once())
			->method('requestCode')
			->with($signRequest, 'email', 'emailToken');

		$response = $this->getController()->requestCodeBySignerUuid('signer-uuid', 'email', 'emailToken');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testRequestCodeEndpointsDoNotExposeIdentifyDestinationParameter(): void {
		$uuidMethod = new \ReflectionMethod(
			SignFileController::class,
			'requestCodeBySignerUuid',
		);
		$fileIdMethod = new \ReflectionMethod(
			SignFileController::class,
			'requestCodeByFileId',
		);

		$this->assertSame(
			['uuid', 'identifyMethod', 'signMethod', 'idDocApproval'],
			array_map(
				static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
				$uuidMethod->getParameters(),
			),
		);

		$this->assertSame(
			['fileId', 'identifyMethod', 'signMethod'],
			array_map(
				static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
				$fileIdMethod->getParameters(),
			),
		);
	}

	public function testRequestCodeDoesNotExposeInternalExceptionMessage(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(5);
		$signRequest->setFileId(3);

		$file = new FileEntity();
		$file->setId(3);

		$this->signRequestMapper
			->method('getByFileIdAndUserId')
			->with(3)
			->willReturn($signRequest);

		$this->signFileService
			->method('getFile')
			->with(3)
			->willReturn($file);

		$internalException = new \RuntimeException(
			'SMTP authentication failed: password=super-secret'
		);

		$this->signFileService
			->expects($this->once())
			->method('requestCode')
			->with($signRequest, 'email', 'emailToken')
			->willThrowException($internalException);

		$this->logger
			->expects($this->once())
			->method('error')
			->with(
				'Unable to send verification code.',
				['exception' => $internalException],
			);

		$response = $this->getController()->requestCodeByFileId(
			3,
			'email',
			'emailToken',
		);

		$this->assertSame(
			Http::STATUS_UNPROCESSABLE_ENTITY,
			$response->getStatus(),
		);
		$this->assertSame(
			'Unable to send verification code.',
			$response->getData()['message'],
		);
		$this->assertStringNotContainsString(
			'super-secret',
			$response->getData()['message'],
		);
	}
	private function prepareSigning(bool $prepareSignature = true): SignRequest {
		if ($prepareSignature) {
			$this->emailSignerElementsService->method('prepareSignature')
				->willReturn(['key' => 'email-key', 'elements' => ['signature' => 'image']]);
		}
		$file = new FileEntity();
		$file->setId(3);
		$file->setUuid('file-uuid');
		$signRequest = new SignRequest();
		$signRequest->setId(7);
		$signRequest->setFileId(3);
		$signRequest->setDisplayName('External signer');
		$this->signFileService->method('getLibresignFile')->willReturn($file);
		$this->signFileService->method('getSignRequestToSign')->willReturn($signRequest);
		$this->signFileService->method('setVisibleElements')->willReturnSelf();
		$this->signFileService->method('storeUserMetadata')->willReturnSelf();
		return $signRequest;
	}

	public static function nativeSigningModes(): array {
		return [
			'synchronous' => [false],
			'asynchronous' => [true],
		];
	}

	#[DataProvider('nativeSigningModes')]
	public function testSignerHeldByExternalSigningIsRefusedBeforeSigningOrQueueing(bool $async): void {
		$signRequest = $this->prepareSigning();
		$this->workerConfiguration->method('isAsyncSigningEnabled')->willReturn(true);
		$this->errorHandler = new SigningErrorHandler($this->l10n, $this->request, $this->logger);
		$this->nativeSigningHold->expects($this->once())->method('assertNativeSigningAllowed')->with($signRequest)
			->willThrowException(new LibresignException('An external signature of this document is still pending.', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING));
		$this->signFileService->expects($this->never())->method('sign');
		$this->asyncSigningService->expects($this->never())->method('enqueueSigningJob');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'emailToken', token: '123456', async: $async);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(
			[['message' => 'An external signature of this document is still pending.', 'code' => NativeSigningHold::HELD_BY_EXTERNAL_SIGNING]],
			$response->getData()['errors'],
		);
	}

	public function testAWrongCodeIsRefusedWithoutTellingWhetherAnExternalSignatureIsPending(): void {
		$this->prepareSigning();
		$this->errorHandler = new SigningErrorHandler($this->l10n, $this->request, $this->logger);
		$this->signingPreparationService = $this->createMock(SigningPreparationService::class);
		$this->signingPreparationService->method('prepare')->willThrowException(new LibresignException('Invalid code.'));
		$this->nativeSigningHold->expects($this->never())->method('assertNativeSigningAllowed');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'emailToken', token: 'wrong');

		$this->assertSame([['message' => 'Invalid code.', 'code' => 0]], $response->getData()['errors']);
	}

	public function testSigningWithoutConsentDoesNotSaveEmailSignature(): void {
		$this->prepareSigning();
		$this->emailSignerElementsService->expects($this->never())->method('prepareSignature');
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testExplicitConsentSavesOnlyAfterSuccessfulSigning(): void {
		$signRequest = $this->prepareSigning(false);
		$signed = false;
		$this->signFileService->expects($this->once())->method('sign')
			->willReturnCallback(static function () use (&$signed): void {
				$signed = true;
			});
		$elements = [['documentElementId' => 1, 'profileNodeId' => 10]];
		$this->emailSignerElementsService->expects($this->once())->method('prepareSignature')
			->with($signRequest, '123456', $elements, true)
			->willReturnCallback(function () use (&$signed): array {
				$this->assertFalse($signed);
				return ['key' => 'email-key', 'elements' => ['signature' => 'image']];
			});
		$this->emailSignerElementsService->expects($this->once())->method('saveSignature')
			->with(['key' => 'email-key', 'elements' => ['signature' => 'image']])
			->willReturnCallback(function () use (&$signed): void {
				$this->assertTrue($signed);
			});

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', $elements, token: '123456', saveSignature: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('saved', $response->getData()['signatureSaveStatus']);
	}

	public function testFailedSigningDoesNotSaveEvenWithConsent(): void {
		$this->prepareSigning();
		$this->signFileService->method('sign')->willThrowException(new \RuntimeException('Signing failed'));
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', saveSignature: true);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	public function testInvalidCredentialsDoNotSaveEvenWithConsent(): void {
		$this->prepareSigning();
		$this->signingPreparationService = $this->createMock(SigningPreparationService::class);
		$this->signingPreparationService->expects($this->once())->method('prepare')->willThrowException(new LibresignException('Invalid code', AbstractIdentifyMethod::CODE_INVALID_TOKEN));
		$this->emailSignerElementsService->expects($this->never())->method('prepareSignature');
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', saveSignature: true);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertTrue($response->isThrottled(), 'Every wrong code has to slow down the next request');
	}

	public function testAccountSignersDoNotUseEmailSignatureStorage(): void {
		$this->prepareSigning();
		$this->userSession->method('getUser')->willReturn($this->createStub(IUser::class));
		$this->emailSignerElementsService->expects($this->never())->method('prepareSignature');
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', saveSignature: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testFailureToRememberSignatureDoesNotUndoSuccessfulSigning(): void {
		$this->prepareSigning();
		$this->emailSignerElementsService->method('saveSignature')->willThrowException(new \RuntimeException('Storage failed'));
		$this->logger->expects($this->once())->method('warning');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', saveSignature: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('failed', $response->getData()['signatureSaveStatus']);
	}

	public function testAsyncSigningCanSaveWithExplicitConsent(): void {
		$this->prepareSigning();
		$this->workerConfiguration->method('isAsyncSigningEnabled')->willReturn(true);
		$this->emailSignerElementsService->expects($this->once())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', async: true, saveSignature: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('SIGNING_IN_PROGRESS', $response->getData()['job']['status']);
	}

	public function testFailedAsyncEnqueueDoesNotSaveEmailSignature(): void {
		$this->prepareSigning();
		$this->workerConfiguration->method('isAsyncSigningEnabled')->willReturn(true);
		$this->asyncSigningService->method('enqueueSigningJob')->willThrowException(new \RuntimeException('Queue unavailable'));
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', async: true, saveSignature: true);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	public function testPreparationFailureDoesNotBlockSigning(): void {
		$this->prepareSigning(false);
		$this->emailSignerElementsService->method('prepareSignature')->willThrowException(new \RuntimeException('Session storage unavailable'));
		$this->emailSignerElementsService->expects($this->never())->method('saveSignature');
		$this->logger->expects($this->once())->method('warning');
		$this->signFileService->expects($this->once())->method('sign');

		$response = $this->getController()->signBySignerUuid('signer-uuid', 'email', saveSignature: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('failed', $response->getData()['signatureSaveStatus']);
	}
}
