<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Service;

/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use DateTime;
use OCA\Libresign\BackgroundJob\SignSingleFileJob;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Db\UserElement;
use OCA\Libresign\Db\UserElementMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\FileStatus as FileStatusEnum;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureRejectionBehavior;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Events\SignedEventFactory;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Handler\SignEngine\Pkcs7Handler;
use OCA\Libresign\Handler\SignEngine\SignEngineFactory;
use OCA\Libresign\Handler\SignEngine\SignEngineHandler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\CertificateValidityPolicy;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\IdentifyMethod\Email as EmailIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\EmailToken;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\PdfSignatureDetectionService;
use OCA\Libresign\Service\PfxProvider;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Signature\FooterStamper;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Service\Signature\SignatureImage;
use OCA\Libresign\Service\Signature\SignatureStampContext;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionPolicyService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\Signing\External\NativeSigningHold;
use OCA\Libresign\Service\SigningCoordinatorService;
use OCA\Libresign\Service\SignRequest\SignRequestService;
use OCA\Libresign\Service\SignRequest\StatusService;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Service\TemporarySignatureImageService;
use OCA\Libresign\Service\TsaValidationService;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Webhook\NativeWebhookEventPublisher;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ICredentialsManager;
use OCP\Security\ISecureRandom;
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class SignFileServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IL10N&MockObject $l10n;
	private FooterHandler&MockObject $footerHandler;
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private \OCA\Libresign\Db\NotificationDeliveryMapper&MockObject $notificationDeliveries;
	private IdDocsMapper&MockObject $idDocsMapper;
	private FolderService&MockObject $folderService;
	private LoggerInterface&Stub $logger;
	private IAppConfig $appConfig;
	private IdentityDocumentValidator&MockObject $identityDocumentValidator;
	private SigningRequestValidator&MockObject $signingRequestValidator;
	private SignerValidator&MockObject $signerValidator;
	private SignerElementsService&MockObject $signerElementsService;
	private IUserSession&MockObject $userSession;
	private IDateTimeZone&MockObject $dateTimeZone;
	private FileElementMapper&MockObject $fileElementMapper;
	private UserElementMapper&MockObject $userElementMapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	private NativeWebhookEventPublisher&MockObject $webhooks;
	private ISecureRandom&MockObject $secureRandom;
	private IURLGenerator&MockObject $urlGenerator;
	private IdentifyMethodMapper&MockObject $identifyMethodMapper;
	private ITempManager|MockObject $tempManager;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private ITimeFactory&Stub $timeFactory;
	private SignEngineFactory&MockObject $signEngineFactory;
	private SignedEventFactory&MockObject $signedEventFactory;
	private Pdf&MockObject $pdf;
	private DocMdpHandler $docMdpHandler;
	private PdfSignatureDetectionService&MockObject $pdfSignatureDetectionService;
	private \OCA\Libresign\Service\SequentialSigningService&MockObject $sequentialSigningService;
	private FileStatusService&MockObject $fileStatusService;
	private SigningCoordinatorService&MockObject $signingCoordinatorService;
	private IJobList&MockObject $jobList;
	private ICredentialsManager&MockObject $credentialsManager;
	private StatusService&Stub $statusService;
	private EnvelopeStatusDeterminer&MockObject $envelopeStatusDeterminer;
	private TsaValidationService&MockObject $tsaValidationService;
	private PfxProvider $pfxProvider;
	private SubjectAlternativeNameService&MockObject $subjectAlternativeNameService;
	private SignRequestService&MockObject $signRequestService;
	private PolicyService&MockObject $policyService;
	private SignatureRejectionPolicyService&MockObject $signatureRejectionPolicyService;
	/** @var array<string, mixed> */
	private array $policyValues = [];
	/** @var list<string> */
	private array $resolvedPolicyKeys = [];

	private \OCA\Libresign\Service\IdDoc\IdDocApprovalGuard&MockObject $approvalGuard;
	private NativeSigningHold&MockObject $nativeSigningHold;

	protected function setUp(): void {
		$this->approvalGuard = $this->createMock(\OCA\Libresign\Service\IdDoc\IdDocApprovalGuard::class);
		$this->nativeSigningHold = $this->createMock(NativeSigningHold::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->notificationDeliveries = $this->createMock(\OCA\Libresign\Db\NotificationDeliveryMapper::class);
		$this->idDocsMapper = $this->createMock(IdDocsMapper::class);
		$this->footerHandler = $this->createMock(FooterHandler::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->logger = $this->createStub(LoggerInterface::class);
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->identityDocumentValidator = $this->createMock(IdentityDocumentValidator::class);
		$this->signingRequestValidator = $this->createMock(SigningRequestValidator::class);
		$this->signerValidator = $this->createMock(SignerValidator::class);
		$this->signerElementsService = $this->createMock(SignerElementsService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->dateTimeZone = $this->createMock(IDateTimeZone::class);
		$this->dateTimeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));
		$this->fileElementMapper = $this->createMock(FileElementMapper::class);
		$this->userElementMapper = $this->createMock(UserElementMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->webhooks = $this->createMock(NativeWebhookEventPublisher::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->secureRandom->method('generate')->willReturn('temporary-password');
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator
			->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $params): string => 'https://example.test/' . $route . '/' . ($params['uuid'] ?? ''));
		$this->identifyMethodMapper = $this->createMock(IdentifyMethodMapper::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->timeFactory = $this->createStub(ITimeFactory::class);
		$this->signEngineFactory = $this->createMock(SignEngineFactory::class);
		$this->signedEventFactory = $this->createMock(SignedEventFactory::class);
		$this->pdf = $this->createMock(Pdf::class);
		$this->docMdpHandler = new DocMdpHandler($this->l10n);
		$this->pdfSignatureDetectionService = $this->createMock(PdfSignatureDetectionService::class);
		$this->subjectAlternativeNameService = $this->createMock(SubjectAlternativeNameService::class);
		$this->sequentialSigningService = $this->createMock(\OCA\Libresign\Service\SequentialSigningService::class);
		$this->fileStatusService = $this->createMock(FileStatusService::class);
		$this->signingCoordinatorService = $this->createMock(SigningCoordinatorService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->credentialsManager = $this->createMock(ICredentialsManager::class);
		$this->statusService = $this->createStub(StatusService::class);
		$this->envelopeStatusDeterminer = $this->createMock(EnvelopeStatusDeterminer::class);
		$this->tsaValidationService = $this->createMock(TsaValidationService::class);
		$certificateValidityPolicy = new CertificateValidityPolicy();
		$this->pfxProvider = new PfxProvider(
			$certificateValidityPolicy,
			$this->eventDispatcher,
			$this->secureRandom,
		);
		$this->signRequestService = $this->createMock(SignRequestService::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->signatureRejectionPolicyService = $this->createMock(SignatureRejectionPolicyService::class);
		$this->signatureRejectionPolicyService
			->method('getBehavior')
			->willReturn(SignatureRejectionBehavior::CANCEL);
		$this->policyValues = [
			CollectMetadataPolicy::KEY => false,
			FooterPolicy::KEY => FooterPolicyValue::encode(FooterPolicyValue::defaults()),
		];
		$this->policyService
			->method('resolve')
			->willReturnCallback(function (string|\BackedEnum $policyKey): ResolvedPolicy {
				$key = $policyKey instanceof \BackedEnum ? (string)$policyKey->value : $policyKey;
				$this->resolvedPolicyKeys[] = $key;
				return (new ResolvedPolicy())
					->setPolicyKey($key)
					->setEffectiveValue($this->policyValues[$key] ?? null);
			});
	}

	public function testClickToSignUsesShortLivedCertificate(): void {
		$service = $this->getService();
		$service
			->setSignWithoutPassword(true)
			->setSignatureMethod(ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN)
			->setUserUniqueIdentifier('user@example.com')
			->setFriendlyName('User Example');

		$engine = $this->getMockBuilder(SignEngineHandler::class)
			->setConstructorArgs([
				$this->l10n,
				$this->folderService,
				$this->logger,
			])
			->onlyMethods([
				'getCertificate',
				'generateCertificate',
				'getPfxOfCurrentSigner',
				'setLeafExpiryOverrideInDays',
			])
			->getMockForAbstractClass();

		$engine->method('getCertificate')->willReturn('');
		$expiryCalls = [];
		$engine->expects($this->exactly(2))
			->method('setLeafExpiryOverrideInDays')
			->willReturnCallback(function (?int $value) use (&$expiryCalls, $engine): \PHPUnit\Framework\MockObject\MockObject {
				$expiryCalls[] = $value;
				return $engine;
			});

		$engine->expects($this->once())
			->method('generateCertificate')->willReturnCallback(function (array $user): string {
				$this->assertSame('user@example.com', $user['host']);
				$this->assertSame('user@example.com', $user['uid']);
				$this->assertSame('User Example', $user['name']);
				return 'cert';
			});

		$engine->expects($this->never())->method('getPfxOfCurrentSigner');

		$result = self::invokePrivate($service, 'getOrGeneratePfxContent', [$engine]);

		$this->assertSame('cert', $result);
		$this->assertSame([1, null], $expiryCalls);
	}

	public function testGetJobArgumentsWithoutCredentialsIncludesContext(): void {
		$service = $this->getService();

		$visibleElements = [
			[
				'documentElementId' => 5,
				'profileNodeId' => 11,
			],
		];

		$signRequest = new SignRequest();
		$signRequest->setId(9);
		$signRequest->setMetadata(['remote-address' => '127.0.0.1']);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('user1');

		$service->setUserUniqueIdentifier('account:user1');
		$service->setFriendlyName('User One');
		$service->setSignRequest($signRequest);
		$service->setCurrentUser($user);

		self::invokePrivate($service, 'elements', [$visibleElements]);

		$args = $service->getJobArgumentsWithoutCredentials();

		$this->assertSame('account:user1', $args['userUniqueIdentifier']);
		$this->assertSame('User One', $args['friendlyName']);
		$this->assertSame('user1', $args['userId']);
		$this->assertSame(['remote-address' => '127.0.0.1'], $args['metadata']);
		$this->assertSame($visibleElements, $args['visibleElements']);
	}

	public function testValidateSigningRequirementsDelegatesToTsaValidation(): void {
		$service = $this->getService();
		$this->tsaValidationService->expects($this->once())
			->method('validateConfiguration');

		$service->validateSigningRequirements();
	}

	public function testEnqueueParallelSigningJobsSkipsIneligibleFiles(): void {
		$service = $this->getService();

		$signedFile = new File();
		$signedFile->setId(1);
		$signedFile->setSignedHash('hash');
		$signedFile->setNodeId(10);
		$signedFile->setUserId('user1');

		$validFile = new File();
		$validFile->setId(2);
		$validFile->setNodeId(20);
		$validFile->setUserId('user1');

		$signRequestA = new SignRequest();
		$signRequestA->setId(100);
		$signRequestA->setUuid('uuid-a');
		$signRequestA->setSigned(new DateTime('2026-01-15 10:00:00'));

		$signRequestB = new SignRequest();
		$signRequestB->setId(200);
		$signRequestB->setUuid('uuid-b');

		$this->folderService->method('getReadableNodeById')
			->with('user1', 20)
			->willReturn($this->createStub(\OCP\Files\File::class));

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SignSingleFileJob::class,
				$this->callback(function (array $args): bool {
					$this->assertSame(2, $args['fileId']);
					$this->assertSame(200, $args['signRequestId']);
					$this->assertSame('uuid-b', $args['signRequestUuid']);
					return true;
				})
			);

		$enqueued = $service->enqueueParallelSigningJobs([
			['file' => $signedFile, 'signRequest' => $signRequestA],
			['file' => $validFile, 'signRequest' => $signRequestB],
		]);

		$this->assertSame(1, $enqueued);
	}

	/**
	 * Regression: a document keeps the hash of its last signature, so it must not
	 * be taken as already signed by the signers who come next.
	 */
	#[DataProvider('signersOfAnAlreadySignedDocument')]
	public function testDocumentSignedBySomeoneElseIsStillQueued(?string $signedAt, int $expectedJobs): void {
		$file = new File();
		$file->setId(2);
		$file->setNodeId(20);
		$file->setUserId('user1');
		$file->setSignedHash('hash-of-the-previous-signature');
		$signRequest = new SignRequest();
		$signRequest->setId(200);
		$signRequest->setUuid('uuid-b');
		if ($signedAt !== null) {
			$signRequest->setSigned(new DateTime($signedAt));
		}
		$this->folderService->method('getReadableNodeById')->willReturn($this->createStub(\OCP\Files\File::class));
		$this->jobList->expects($this->exactly($expectedJobs))->method('add');

		$enqueued = $this->getService()->enqueueParallelSigningJobs([['file' => $file, 'signRequest' => $signRequest]]);

		$this->assertSame($expectedJobs, $enqueued);
	}

	#[DataProvider('signersOfAnAlreadySignedDocument')]
	public function testQueuedJobSignsDocumentSignedBySomeoneElse(?string $signedAt, int $expectedSignatures): void {
		$service = $this->getService([
			'getEngine', 'computeHash', 'validateDocMdpAllowsSignatures',
			'updateSignRequest', 'updateLibreSignFile', 'dispatchSignedEvent',
		]);
		$file = new File();
		$file->setId(2);
		$file->setStatus(FileStatus::PARTIAL_SIGNED->value);
		$file->setSignedHash('hash-of-the-previous-signature');
		$signRequest = new SignRequest();
		$signRequest->setId(200);
		if ($signedAt !== null) {
			$signRequest->setSigned(new DateTime($signedAt));
		}
		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getId')->willReturn(999);
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->expects($this->exactly($expectedSignatures))->method('sign')->willReturn($signedFile);
		$service->method('getEngine')->willReturn($engine);
		$service->method('computeHash')->willReturn('hash');

		$service->signSingleFile($file, $signRequest);
	}

	public static function signersOfAnAlreadySignedDocument(): array {
		return [
			'signer who has not signed yet' => [null, 1],
			'signer who already signed' => ['2026-01-15 10:00:00', 0],
		];
	}

	public function testEnqueueParallelSigningJobsStoresCredentialsWhenPasswordless(): void {
		$service = $this->getService();
		$service->setSignWithoutPassword(true);
		$service->setCurrentUser($this->createMock(\OCP\IUser::class));

		$file = new File();
		$file->setId(2);
		$file->setNodeId(20);
		$file->setUserId('user1');

		$signRequest = new SignRequest();
		$signRequest->setId(200);
		$signRequest->setUuid('uuid-b');

		$this->folderService->method('getReadableNodeById')
			->with('user1', 20)
			->willReturn($this->createStub(\OCP\Files\File::class));

		$this->credentialsManager->expects($this->once())
			->method('store')
			->with(
				'',
				$this->stringContains('libresign_sign_'),
				$this->callback(function (array $payload): bool {
					$this->assertTrue($payload['signWithoutPassword']);
					$this->assertArrayHasKey('expires', $payload);
					$this->assertNotNull($payload['expires']);
					return true;
				})
			);

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SignSingleFileJob::class,
				$this->callback(function (array $args): bool {
					$this->assertArrayHasKey('credentialsId', $args);
					$this->assertNotNull($args['credentialsId']);
					return true;
				})
			);

		$enqueued = $service->enqueueParallelSigningJobs([
			['file' => $file, 'signRequest' => $signRequest],
		]);

		$this->assertSame(1, $enqueued);
	}

	public function testGetPdfToSignThrowsWhenPhpNativeAndJavaPathIsMissing(): void {
		$this->appConfig->setValueString('libresign', 'signature_engine', 'PhpNative');

		$service = $this->getService(['getSignedFile', 'getSigners']);
		$libreSignFile = new File();
		$libreSignFile->setId(10);
		$libreSignFile->setUuid('file-uuid');

		$originalFile = $this->createMock(\OCP\Files\File::class);
		$originalFile->method('getContent')->willReturn('%PDF-original-content%');
		$originalFile->method('getExtension')->willReturn('pdf');
		$originalFile->method('getPath')->willReturn('/Documents/source.pdf');
		$originalFile->method('getParentId')->willReturn(300);

		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('signer1');
		$originalFile->method('getOwner')->willReturn($owner);

		$this->pdfSignatureDetectionService
			->expects($this->once())
			->method('hasSignatures')
			->with('%PDF-original-content%')
			->willReturn(false);

		$this->footerHandler
			->expects($this->once())
			->method('getMetadata')
			->with($originalFile, $libreSignFile)
			->willReturn(['d' => [['w' => 210.0, 'h' => 297.0]]]);

		$this->footerHandler
			->expects($this->exactly(2))
			->method('setTemplateVar')
			->willReturnSelf();

		$this->footerHandler
			->expects($this->once())
			->method('getFooter')
			->with([['w' => 210.0, 'h' => 297.0]])
			->willReturn('%PDF-footer%');

		$this->tempManager
			->expects($this->exactly(2))
			->method('getTemporaryFile')
			->willReturnOnConsecutiveCalls('/tmp/libresign-test-stamp.pdf', '/tmp/libresign-test-input.pdf');

		$this->pdf
			->expects($this->once())
			->method('applyStamp')
			->willThrowException(new \RuntimeException('Java path not set.'));

		$service->method('getSignedFile')->willReturn(null);
		$service->method('getSigners')->willReturn([]);

		$this->expectException(\OCA\Libresign\Exception\LibresignException::class);
		$this->expectExceptionMessage('Java path not set.');

		self::invokePrivate(
			$service->setLibreSignFile($libreSignFile),
			'getPdfToSign',
			[$originalFile],
		);
	}

	public function testRequestCodeDoesNotPassDestinationToToken(): void {
		$signRequest = new SignRequest();
		$signRequest->setId(171);

		$entity = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'victim@example.test',
			'signRequestId' => 171,
		]);

		$token = $this->createMock(EmailToken::class);
		$token->expects($this->once())
			->method('setEntity')
			->with($entity);
		$token->expects($this->once())
			->method('requestCode')
			->with();

		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($entity);
		$identifyMethod->expects($this->once())
			->method('getEmptyInstanceOfSignatureMethodByName')
			->with(ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN)
			->willReturn($token);

		$this->identifyMethodService
			->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(171)
			->willReturn([
				'email' => [$identifyMethod],
			]);

		$this->getService()->requestCode(
			$signRequest,
			'email',
			ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN,
		);
	}

	/** @return array<string, array{string, string, string}> */
	public static function providerRequestCodeWithPartialMethods(): array {
		return [
			'identify method missing' => ['', ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN, 'Invalid identification method'],
			'sign method missing' => [IdentifyMethodService::IDENTIFY_EMAIL, '', 'Sending authorization code not enabled.'],
		];
	}

	/**
	 * The controllers forward a missing method as an empty string. The signer
	 * here has a real email identify method, so the sign method is rejected
	 * by its own list of available signature methods.
	 */
	#[DataProvider('providerRequestCodeWithPartialMethods')]
	public function testRequestCodeWithPartialMethodsIsRejected(
		string $identifyMethodName,
		string $signMethodName,
		string $expectedMessage,
	): void {
		$signRequest = new SignRequest();
		$signRequest->setId(171);

		$identifyService = $this->createMock(IdentifyService::class);
		$identifyService->method('getL10n')->willReturn($this->l10n);
		$identifyMethod = new EmailIdentifyMethod(
			$identifyService,
			$this->createStub(IUserSession::class),
			$this->createStub(LoggerInterface::class),
		);
		$this->assertContains(ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN, $identifyMethod->getAvailableSignatureMethods());

		$this->identifyMethodService
			->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(171)
			->willReturn([
				IdentifyMethodService::IDENTIFY_EMAIL => [$identifyMethod],
			]);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage($expectedMessage);

		$this->getService()->requestCode($signRequest, $identifyMethodName, $signMethodName);
	}

	private function getService(array $methods = []): SignFileService|MockObject {
		$footerPolicies = new FooterPolicyResolver($this->fileMapper, $this->policyService);
		$footerStamper = new FooterStamper($this->footerHandler, $footerPolicies, $this->pdf, $this->tempManager, $this->logger);
		$signatureStampContext = new SignatureStampContext(
			new SignerIdentity($this->subjectAlternativeNameService, $this->identifyMethodService, $this->createMock(AccountResolver::class)),
			$this->dateTimeZone,
			$this->urlGenerator,
			$footerPolicies,
		);
		$signatureImage = new SignatureImage(
			$this->folderService,
			$this->signerElementsService,
			new TemporarySignatureImageService($this->tempManager, $this->l10n),
			$this->l10n,
			$this->logger,
		);
		if ($methods !== []) {
			return $this->getMockBuilder(SignFileService::class)
				->setConstructorArgs([
					$this->l10n,
					$this->fileMapper,
					$this->signRequestMapper,
					$this->idDocsMapper,
					$footerStamper,
					$this->folderService,
					$this->logger,
					$this->identityDocumentValidator,
					$this->signingRequestValidator,
					$this->signerValidator,
					$this->signerElementsService,
					$this->userSession,
					$this->fileElementMapper,
					$this->userElementMapper,
					$this->eventDispatcher,
					$this->secureRandom,
					$this->urlGenerator,
					$this->identifyMethodMapper,
					$this->signingCoordinatorService,
					$this->identifyMethodService,
					$this->timeFactory,
					$this->signEngineFactory,
					$this->signedEventFactory,
					$this->docMdpHandler,
					$this->pdfSignatureDetectionService,
					$this->sequentialSigningService,
					$this->fileStatusService,
					$this->statusService,
					$this->jobList,
					$this->credentialsManager,
					$this->envelopeStatusDeterminer,
					$this->tsaValidationService,
					$this->pfxProvider,
					$signatureStampContext,
					$signatureImage,
					$this->signRequestService,
					$this->policyService,
					new TemporarySignatureImageService($this->tempManager, $this->l10n),
					$this->notificationDeliveries,
					new SigningWorkflowStatusResolver($this->idDocsMapper, $this->signatureRejectionPolicyService),
					$this->webhooks,
					$this->approvalGuard,
					$this->nativeSigningHold,
				])
				->onlyMethods($methods)
				->getMock();
		}
		return new SignFileService(
			$this->l10n,
			$this->fileMapper,
			$this->signRequestMapper,
			$this->idDocsMapper,
			$footerStamper,
			$this->folderService,
			$this->logger,
			$this->identityDocumentValidator,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->signerElementsService,
			$this->userSession,
			$this->fileElementMapper,
			$this->userElementMapper,
			$this->eventDispatcher,
			$this->secureRandom,
			$this->urlGenerator,
			$this->identifyMethodMapper,
			$this->signingCoordinatorService,
			$this->identifyMethodService,
			$this->timeFactory,
			$this->signEngineFactory,
			$this->signedEventFactory,
			$this->docMdpHandler,
			$this->pdfSignatureDetectionService,
			$this->sequentialSigningService,
			$this->fileStatusService,
			$this->statusService,
			$this->jobList,
			$this->credentialsManager,
			$this->envelopeStatusDeterminer,
			$this->tsaValidationService,
			$this->pfxProvider,
			$signatureStampContext,
			$signatureImage,
			$this->signRequestService,
			$this->policyService,
			new TemporarySignatureImageService($this->tempManager, $this->l10n),
			$this->notificationDeliveries,
			new SigningWorkflowStatusResolver($this->idDocsMapper, $this->signatureRejectionPolicyService),
			$this->webhooks,
			$this->approvalGuard,
			$this->nativeSigningHold,
		);
	}

	public function testCanDeleteRequestSignatureWhenDocumentAlreadySigned():void {
		$file = $this->createMock(\OCA\Libresign\Db\File::class);
		$file->method('__call')->with('getId')->willReturn(1);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$signRequest = $this->createMock(\OCA\Libresign\Db\SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): string
				=> match ($method) {
					'getSigned' => '2021-01-01 01:01:01',
				}
			);
		$this->signRequestMapper->method('getByFileUuid')->willReturn([$signRequest]);
		$this->expectExceptionMessage('Document already signed');
		$this->getService()->canDeleteRequestSignature(['uuid' => 'valid']);
	}

	public function testCanDeleteRequestSignatureWhenNoSignatureWasRequested():void {
		$file = $this->createMock(\OCA\Libresign\Db\File::class);
		$file->method('__call')->with('getId')->willReturn(1);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$signRequest = $this->createMock(\OCA\Libresign\Db\SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): ?int
				=> match ($method) {
					'getSigned' => null,
					'getId' => 171,
				}
			);
		$this->signRequestMapper->method('getByFileUuid')->willReturn([$signRequest]);
		$this->expectExceptionMessage('No signature was requested from %');
		$this->getService()->canDeleteRequestSignature([
			'uuid' => 'valid',
			'signers' => [
				[
					'email' => 'test@test.coop'
				]
			]
		]);
	}

	public function testSignWithFileNotFound():void {
		$this->expectExceptionMessage('File not found');

		$file = new \OCA\Libresign\Db\File();
		$file->setUserId('username');

		$signRequest = new \OCA\Libresign\Db\SignRequest();
		$this->getService()
			->setLibreSignFile($file)
			->setSignRequest($signRequest)
			->setPassword('password')
			->sign();
	}

	#[DataProvider('dataSignGenerateASha256OfSignedFile')]
	public function testSignGenerateASha256OfSignedFile(string $signedContent):void {
		$service = $this->getService([
			'getEngine',
			'setNewStatusIfNecessary',
			'getNextcloudFiles',
			'validateDocMdpAllowsSignatures',
		]);

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->method('getContent')->willReturn($signedContent);
		$nextcloudFile->method('getId')->willReturn(123);
		$service->method('getNextcloudFiles')->willReturn([$nextcloudFile]);
		$service->method('validateDocMdpAllowsSignatures');

		$pkcs12Handler = $this->createMock(Pkcs12Handler::class);
		$pkcs12Handler->method('sign')->willReturn($nextcloudFile);
		$pkcs12Handler->method('getLastSignedDate')->willReturn(new \DateTime());
		$pkcs12Handler->method('getInputFile')->willReturn($nextcloudFile);
		$service->method('getEngine')->willReturn($pkcs12Handler);

		$expectedHash = hash('sha256', $signedContent);

		$totalCalls = 0;
		$hashCallback = function ($method, $args) use ($expectedHash, &$totalCalls) {
			switch ($method) {
				case 'setSignedHash':
					$this->assertEquals($expectedHash, $args[0], 'Hash of signed file should match expected SHA-256 value');
					$totalCalls++;
					break;
				case 'getFileId':
				case 'getSigningOrder':
					return 1;
				case 'getDocmdpLevelEnum':
					return \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
				case 'isEnvelope':
					return false;
				default: return null;
			}
		};
		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback($hashCallback);

		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback($hashCallback);

		$service
			->setSignRequest($signRequest)
			->setLibreSignFile($libreSignFile)
			->sign();
		$this->assertSame(2, $totalCalls, 'setSignedHash should be called twice');
	}

	public static function dataSignGenerateASha256OfSignedFile(): array {
		return [
			['signed content'],
			['another signed content'],
		];
	}

	public function testUpdateDatabaseWhenSign(): void {
		$service = $this->getService([
			'getEngine',
			'setNewStatusIfNecessary',
			'computeHash',
			'getNextcloudFiles',
			'validateDocMdpAllowsSignatures',
		]);

		$this->signingCoordinatorService
			->method('shouldUseParallelProcessing')
			->willReturn(false);

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->method('getContent')->willReturn('pdf content');
		$nextcloudFile->method('getId')->willReturn(456);
		$service->method('getNextcloudFiles')->willReturn([$nextcloudFile]);
		$service->method('validateDocMdpAllowsSignatures');
		$service->method('computeHash')->willReturn('hash');

		$this->fileStatusService->expects($this->once())
			->method('update')
			->willReturnArgument(0);
		$this->signRequestMapper->expects($this->once())->method('update');
		$this->notificationDeliveries->expects($this->once())
			->method('cancelPendingInvitations')->with(44);

		$pkcs12Handler = $this->createMock(Pkcs12Handler::class);
		$pkcs12Handler->method('sign')->willReturn($nextcloudFile);
		$pkcs12Handler->method('getLastSignedDate')->willReturn(new \DateTime());
		$service->method('getEngine')->willReturn($pkcs12Handler);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method, array $args): ?int => match ($method) {
			'getId' => 44,
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});
		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback(function (string $method): \OCA\Libresign\Enum\DocMdpLevel|false|null {
			if ($method === 'getDocmdpLevelEnum') {
				return \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
			}
			if ($method === 'isEnvelope') {
				return false;
			}
			return null;
		});

		$service
			->setSignRequest($signRequest)
			->setLibreSignFile($libreSignFile)
			->sign();
	}

	public function testDispatchEventWhenSign(): void {
		$service = $this->getService([
			'getEngine',
			'setNewStatusIfNecessary',
			'computeHash',
			'getNextcloudFiles',
			'validateDocMdpAllowsSignatures',
		]);

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->method('getContent')->willReturn('pdf content');
		$nextcloudFile->method('getId')->willReturn(789);
		$service->method('getNextcloudFiles')->willReturn([$nextcloudFile]);
		$service->method('validateDocMdpAllowsSignatures');
		$service->method('computeHash')->willReturn('hash');

		$this->eventDispatcher
			->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(SignedEvent::class));

		$pkcs12Handler = $this->createMock(Pkcs12Handler::class);
		$pkcs12Handler->method('sign')->willReturn($nextcloudFile);
		$pkcs12Handler->method('getLastSignedDate')->willReturn(new \DateTime());
		$pkcs12Handler->method('getInputFile')->willReturn($nextcloudFile);
		$service->method('getEngine')->willReturn($pkcs12Handler);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method, array $args): ?int => match ($method) {
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});
		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback(function (string $method): \OCA\Libresign\Enum\DocMdpLevel|false|null {
			if ($method === 'getDocmdpLevelEnum') {
				return \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
			}
			if ($method === 'isEnvelope') {
				return false;
			}
			return null;
		});

		$service
			->setSignRequest($signRequest)
			->setLibreSignFile($libreSignFile)
			->sign();
	}

	public function testSigningDelegatesCompletionAfterPersistence(): void {
		$service = $this->getService([
			'getEngine', 'computeHash', 'validateDocMdpAllowsSignatures',
			'updateSignRequest', 'updateLibreSignFile', 'dispatchSignedEvent',
		]);
		$file = new File();
		$file->setId(33);
		$file->setUuid('workflow-uuid');
		$file->setStatus(FileStatus::PARTIAL_SIGNED->value);
		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getId')->willReturn(999);
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('sign')->willReturn($signedFile);
		$service->method('getEngine')->willReturn($engine);
		$service->method('computeHash')->willReturn('hash');
		$this->webhooks->expects($this->once())->method('requestCompleted')
			->with($file, FileStatus::PARTIAL_SIGNED->value);
		$service->signSingleFile($file, new SignRequest());
	}

	public function testSignerHeldByExternalSigningIsRefusedBeforeAnySigningWork(): void {
		$service = $this->getService(['getEngine']);
		$file = new File();
		$file->setId(41);
		$signer = new SignRequest();
		$signer->setId(42);
		$refusal = new LibresignException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING);
		$this->nativeSigningHold->expects($this->once())->method('assertNativeSigningAllowed')
			->with($signer)->willThrowException($refusal);
		$this->approvalGuard->expects($this->never())->method('beginSigning');
		$service->expects($this->never())->method('getEngine');

		$this->expectExceptionObject($refusal);
		$service->signSingleFile($file, $signer);
	}

	public function testSigningABatchIsRefusedBeforeAnySignRequestIsSignedOrQueued(): void {
		$service = $this->getService(['getEngine']);
		$file = new File();
		$file->setId(43);
		$signer = new SignRequest();
		$signer->setId(44);
		$refusal = new LibresignException('held', NativeSigningHold::HELD_BY_EXTERNAL_SIGNING);
		$this->nativeSigningHold->expects($this->once())->method('assertNativeSigningAllowed')
			->with($signer)->willThrowException($refusal);
		$this->signingCoordinatorService->expects($this->never())->method('shouldUseParallelProcessing');
		$this->approvalGuard->expects($this->never())->method('beginSigning');
		$this->jobList->expects($this->never())->method('add');
		$service->expects($this->never())->method('getEngine');

		$this->expectExceptionObject($refusal);
		$service->setLibreSignFile($file)->setSignRequest($signer)->sign();
	}

	public function testLegacyListenerFailureDoesNotSuppressNativeSigningEvent(): void {
		$service = $this->getService([
			'getEngine', 'computeHash', 'validateDocMdpAllowsSignatures',
			'updateSignRequest', 'updateLibreSignFile',
		]);
		$file = new File();
		$file->setId(17);
		$file->setUuid('document-uuid');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$signer = new SignRequest();
		$signer->setId(31);

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getId')->willReturn(123);
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('sign')->willReturn($signedFile);
		$engine->method('getInputFile')->willReturn($signedFile);
		$service->method('getEngine')->willReturn($engine);
		$service->method('computeHash')->willReturn('signed-content-hash');
		$service->method('updateSignRequest')->willReturnCallback(static function (string $hash) use ($signer): void {
			$signer->setSigned(new DateTime('2026-11-09T11:00:00Z'));
			$signer->setSignedHash($hash);
		});
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signedEventFactory->method('make')->willReturn($this->createStub(SignedEvent::class));

		$this->webhooks->expects($this->once())->method('signerSigned')->with($file, $signer);
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(
			static function (Event $event): void {
				if ($event instanceof SignedEvent) {
					throw new \RuntimeException('private callback details');
				}
			},
		);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('private callback details');
		$service->signSingleFile($file, $signer);
	}

	public function testUpdateEnvelopeStatusAddsStatusChangedAt(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(77);
		$envelope->setStatus(FileStatus::DRAFT->value);

		$child = new File();
		$child->setId(99);

		$signRequest = new SignRequest();
		$signRequest->setFileId($child->getId());
		$signRequest->setSigned(new DateTime());

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with($envelope->getId())
			->willReturn([$child]);

		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with($child->getId())
			->willReturn([$signRequest]);

		$this->envelopeStatusDeterminer->expects($this->once())
			->method('determineStatus')
			->with([$child], [$child->getId() => [$signRequest]])
			->willReturn(FileStatusEnum::SIGNED->value);

		$this->signRequestMapper->expects($this->once())
			->method('update')
			->with($signRequest);

		$this->fileMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (File $updated): bool {
				$metadata = $updated->getMetadata();
				$this->assertIsArray($metadata);
				$this->assertArrayHasKey('status_changed_at', $metadata);
				return true;
			}));

		$this->invokePrivate(
			$service
				->setLibreSignFile($envelope)
				->setSignRequest($signRequest),
			'updateEnvelopeStatus',
			[$envelope, $signRequest, new DateTime()]
		);

		$this->assertSame(FileStatusEnum::SIGNED->value, $envelope->getStatus());
	}

	public function testEnqueueParallelSigningJobsStoresPerFileCredentials(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setUserId('user1');

		$fileA = new File();
		$fileA->setId(10);
		$fileA->setNodeId(100);
		$fileA->setParentFileId($envelope->getId());
		$fileA->setUserId('user1');
		$signRequestA = new SignRequest();
		$signRequestA->setId(100);
		$signRequestA->setFileId($fileA->getId());
		$signRequestA->setMetadata(['key' => 'value']);

		$fileB = new File();
		$fileB->setId(11);
		$fileB->setNodeId(101);
		$fileB->setParentFileId($envelope->getId());
		$fileB->setUserId('user1');
		$signRequestB = new SignRequest();
		$signRequestB->setId(101);
		$signRequestB->setFileId($fileB->getId());
		$signRequestB->setMetadata(['key' => 'value']);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('user1');

		$mockFile = $this->createStub(\OCP\Files\File::class);
		$this->folderService->method('getReadableNodeById')->willReturn($mockFile);

		$capturedCredentials = [];
		$this->credentialsManager->expects($this->exactly(2))
			->method('store')
			->willReturnCallback(function (string $uid, string $credentialsId, array $data) use (&$capturedCredentials): bool {
				$this->assertSame('user1', $uid);
				$this->assertStringStartsWith('libresign_sign_', $credentialsId);
				$this->assertSame('s3cret', $data['password']);
				$capturedCredentials[] = $credentialsId;
				return true;
			});

		$callIndex = 0;
		$this->jobList->expects($this->exactly(2))
			->method('add')
			->with(
				SignSingleFileJob::class,
				$this->callback(function (array $args) use (&$capturedCredentials, &$callIndex, $signRequestA, $signRequestB, $fileA, $fileB): bool {
					$expected = [
						['fileId' => $fileA->getId(), 'signRequestId' => $signRequestA->getId()],
						['fileId' => $fileB->getId(), 'signRequestId' => $signRequestB->getId()],
					];
					$this->assertSame($expected[$callIndex]['fileId'], $args['fileId']);
					$this->assertSame($expected[$callIndex]['signRequestId'], $args['signRequestId']);
					$this->assertArrayNotHasKey('password', $args);
					$this->assertArrayHasKey('credentialsId', $args);
					$this->assertContains($args['credentialsId'], $capturedCredentials);
					$this->assertArrayHasKey('userUniqueIdentifier', $args);
					$this->assertArrayHasKey('userId', $args);
					$this->assertArrayHasKey('isExternalSigner', $args);
					$callIndex++;
					return true;
				})
			);

		// Pre-build signRequests as the method now requires them as parameter
		$signRequests = [
			['file' => $fileA, 'signRequest' => $signRequestA],
			['file' => $fileB, 'signRequest' => $signRequestB],
		];

		$service
			->setLibreSignFile($envelope)
			->setSignRequest($signRequestA)
			->setCurrentUser($user)
			->setUserUniqueIdentifier('account:user1')
			->setFriendlyName('User One')
			->setPassword('s3cret');

		$jobArguments = $service->getJobArgumentsWithoutCredentials();
		$enqueued = $service->enqueueParallelSigningJobs($signRequests, $jobArguments);

		$this->assertSame(2, $enqueued);
		$this->assertCount(2, array_unique($capturedCredentials));
	}

	#[DataProvider('providerCheckStatusAfterSign')]
	public function testCheckStatusAfterSign(array $inputSigners, int $fileStatus, int $finalStatus): void {
		$service = $this->getService([
			'getEngine',
			'computeHash',
			'getSigners',
			'getNextcloudFiles',
		]);

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->method('getContent')->willReturn('pdf content');
		$nextcloudFile->method('getId')->willReturn(999);
		$service->method('getNextcloudFiles')->willReturn([$nextcloudFile]);
		$service->method('computeHash')->willReturn('hash');

		$service->method('getSigners')->willReturn($inputSigners);

		$pkcs12Handler = $this->createMock(Pkcs12Handler::class);
		$pkcs12Handler->method('sign')->willReturn($nextcloudFile);
		$pkcs12Handler->method('getLastSignedDate')->willReturn(new \DateTime());
		$service->method('getEngine')->willReturn($pkcs12Handler);

		$signRequestCallback = (fn ($method, $args): ?int => match ($method) {
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});
		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback($signRequestCallback);
		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setId(1);
		$libreSignFile->setStatus($fileStatus);
		$libreSignFile->resetUpdatedFields();

		$service
			->setSignRequest($signRequest)
			->setLibreSignFile($libreSignFile)
			->sign();

		$this->assertSame($finalStatus, $libreSignFile->getStatus());

		$updatedFields = $libreSignFile->getUpdatedFields();
		if ($fileStatus !== $finalStatus) {
			$this->assertArrayHasKey('status', $updatedFields);
			$this->assertTrue($updatedFields['status']);
		} else {
			$this->assertArrayNotHasKey('status', $updatedFields);
		}
	}

	public static function providerCheckStatusAfterSign(): array {
		return [
			[self::generateSigners(5, 1), FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value],
			[self::generateSigners(5, 1), FileStatus::PARTIAL_SIGNED->value, FileStatus::PARTIAL_SIGNED->value],
			[self::generateSigners(5, 5), FileStatus::ABLE_TO_SIGN->value, FileStatus::SIGNED->value],
			[self::generateSigners(3, 0), FileStatus::ABLE_TO_SIGN->value, FileStatus::ABLE_TO_SIGN->value],
			[self::generateSigners(3, 3), FileStatus::PARTIAL_SIGNED->value, FileStatus::SIGNED->value],
			[self::generateSigners(2, 2), FileStatus::SIGNED->value, FileStatus::SIGNED->value],
			[self::generateSigners(4, 3), FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value],
			[self::generateSigners(4, 4), FileStatus::PARTIAL_SIGNED->value, FileStatus::SIGNED->value],
			[self::generateSigners(1, 1), FileStatus::ABLE_TO_SIGN->value, FileStatus::SIGNED->value],
			[self::generateSigners(0, 0), FileStatus::ABLE_TO_SIGN->value, FileStatus::ABLE_TO_SIGN->value],
		];
	}

	private static function generateSigners(int $total, int $signed): array {
		$signers = [];
		for ($i = 0; $i < $total; $i ++) {
			$signers[] = new SignRequest();
		}
		for ($i = 0; $i < $signed; $i ++) {
			$signers[$i]->setSigned(new DateTime());
		}
		return $signers;
	}

	#[DataProvider('providerGetEngineWillWorkWithLazyLoadedEngine')]
	public function testGetEngineWillWorkWithLazyLoadedEngine(string $extension, string $instanceOf): void {
		$expectedEngine = $this->createStub($instanceOf);

		$this->signEngineFactory->method('resolve')
			->willReturn($expectedEngine);

		$service = $this->getService([
			'updateSignRequest',
			'updateLibreSignFile',
			'dispatchSignedEvent',
			'getFileToSign',
			'configureEngine',
			'getSignatureParams',
		]);

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getExtension')->willReturn($extension);
		$service->method('getFileToSign')->willReturn($file);

		$engine = self::invokePrivate($service, 'getEngine');

		$this->assertInstanceOf($instanceOf, $engine);
	}

	public static function providerGetEngineWillWorkWithLazyLoadedEngine(): array {
		return [
			['pdf', Pkcs12Handler::class],
			['PDF', Pkcs12Handler::class],
			['odt', Pkcs7Handler::class],
			['ODT', Pkcs7Handler::class],
			['jpg', Pkcs7Handler::class],
			['JPG', Pkcs7Handler::class],
			['png', Pkcs7Handler::class],
			['PNG', Pkcs7Handler::class],
			['txt', Pkcs7Handler::class],
			['TXT', Pkcs7Handler::class],
		];
	}

	#[DataProvider('providerGetOrGeneratePfxContent')]
	public function testGetOrGeneratePfxContent(bool $signWithoutPassword, string $occurrency): void {
		$service = $this->getService([
			'getFileToSign',
			'identifyEngine',
			'computeHash',
			'updateSignRequest',
			'updateLibreSignFile',
			'dispatchSignedEvent',
			'validateDocMdpAllowsSignatures',
			'getNextcloudFiles',
		]);

		$signEngineHandler = $this->getMockBuilder(Pkcs12Handler::class)
			->disableOriginalConstructor()
			->onlyMethods([
				'getCertificate',
				'getPfxOfCurrentSigner',
				'generateCertificate',
				'sign',
				'getLastSignedDate',
			])
			->getMock();

		$signEngineHandler->method('getCertificate')->willReturn('');
		$signEngineHandler->method('getPfxOfCurrentSigner')->willReturn('pfx');
		$mockFile = $this->createMock(\OCP\Files\File::class);
		$mockFile->method('getId')->willReturn(555);

		$signEngineHandler->expects($this->{$occurrency}())->method('generateCertificate');
		$signEngineHandler->method('sign')->willReturn($mockFile);
		$signEngineHandler->method('getLastSignedDate')->willReturn(new \DateTime());
		$service->method('identifyEngine')->willReturn($signEngineHandler);
		$service->method('getNextcloudFiles')->willReturn([$mockFile]);

		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback(fn (string $method): false|\OCA\Libresign\Enum\DocMdpLevel|null => match ($method) {
			'isEnvelope' => false,
			'getDocmdpLevelEnum' => \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED,
			default => null,
		});

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method): ?int => match ($method) {
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});

		$service
			->setLibreSignFile($libreSignFile)
			->setSignRequest($signRequest)
			->setSignWithoutPassword($signWithoutPassword)
			->sign();
	}

	public static function providerGetOrGeneratePfxContent(): array {
		return [
			[true, 'once'],
			[false, 'never'],
		];
	}

	public function testGetSignRequestsToSignWhenFileHasParentEnvelope(): void {
		$service = $this->getService();

		$envelopeId = 99;
		$childFile = new File();
		$childFile->setId(10);
		$childFile->setParentFileId($envelopeId);

		$siblingFile = new File();
		$siblingFile->setId(11);
		$siblingFile->setParentFileId($envelopeId);

		$signRequest = new SignRequest();
		$signRequest->setId(200);
		$signRequest->setFileId($childFile->getId());

		$siblingSignRequest = new SignRequest();
		$siblingSignRequest->setId(201);
		$siblingSignRequest->setFileId($siblingFile->getId());

		$this->fileMapper
			->expects($this->once())
			->method('getChildrenFiles')
			->with($envelopeId)
			->willReturn([$childFile, $siblingFile]);

		$this->signRequestMapper
			->expects($this->once())
			->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with($envelopeId, $signRequest->getId())
			->willReturn([$signRequest, $siblingSignRequest]);

		$result = self::invokePrivate(
			$service
				->setLibreSignFile($childFile)
				->setSignRequest($signRequest),
			'getSignRequestsToSign'
		);

		$this->assertCount(2, $result);
		$this->assertSame($childFile, $result[0]['file']);
		$this->assertSame($signRequest, $result[0]['signRequest']);
		$this->assertSame($siblingFile, $result[1]['file']);
		$this->assertSame($siblingSignRequest, $result[1]['signRequest']);
	}

	#[DataProvider('providerStoreUserMetadata')]
	public function testStoreUserMetadata(bool $collectMetadata, ?array $previous, array $new, ?array $expected): void {
		$signRequest = new \OCA\Libresign\Db\SignRequest();
		$this->policyValues[CollectMetadataPolicy::KEY] = $collectMetadata;
		$signRequest->setMetadata($previous);
		$this->getService()
			->setSignRequest($signRequest)
			->storeUserMetadata($new);
		$this->assertEquals(
			$expected,
			$signRequest->getMetadata()
		);
	}

	public static function providerStoreUserMetadata(): array {
		$device = ['status' => 'collected', 'latitude' => 1.0, 'longitude' => 2.0];
		$geo = ['device' => $device];
		$ip = ['status' => 'resolved', 'sourceIp' => '81.2.69.160', 'countryCode' => 'GB'];

		return [
			// collect_metadata disabled: audit fields are ignored
			[false, null, [], null],
			[false, null, ['user-agent' => 'Mozilla/5.0'], null],
			[false, null, ['remote-address' => '127.0.0.1'], null],
			// geolocation is stored independently of collect_metadata
			[false, null, ['geolocation' => $geo], ['geolocation' => $geo]],
			[false, null, ['user-agent' => 'Mozilla/5.0', 'geolocation' => $geo], ['geolocation' => $geo]],
			// device and ip coexist without overwriting each other
			[false, ['geolocation' => $geo], ['geolocation' => ['ip' => $ip]], ['geolocation' => ['device' => $device, 'ip' => $ip]]],
			// collect_metadata enabled: audit fields are stored
			[true, null, [], null],
			[true, null, ['user-agent' => 'Mozilla/5.0'], ['user-agent' => 'Mozilla/5.0']],
			[true, null, ['remote-address' => '127.0.0.1'], ['remote-address' => '127.0.0.1']],
			[true, ['user-agent' => 'OldAgent'], ['user-agent' => 'NewAgent'], ['user-agent' => 'NewAgent']],
			[true, ['remote-address' => '10.0.0.1'], ['remote-address' => '127.0.0.1'], ['remote-address' => '127.0.0.1']],
			[true, ['user-agent' => 'OldAgent'], ['user-agent' => 'NewAgent', 'remote-address' => '127.0.0.1'], ['user-agent' => 'NewAgent', 'remote-address' => '127.0.0.1']],
			[true, null, ['user-agent' => 'Mozilla/5.0', 'geolocation' => $geo], ['user-agent' => 'Mozilla/5.0', 'geolocation' => $geo]],
		];
	}

	private function createSignRequestMock(array $methods): SignRequest {
		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method)
			=> $methods[$method] ?? null
		);
		return $signRequest;
	}

	#[DataProvider('providerGetSignatureParamsCommonName')]
	public function testGetSignatureParamsCommonName(
		array $certData,
		string $expectedIssuerCN,
		string $expectedSignerCN,
	): void {
		$service = $this->getService(['readCertificate']);

		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setUuid('uuid');
		$service->setLibreSignFile($libreSignFile);

		$service->method('readCertificate')->willReturn($certData);
		$service->setCurrentUser(null);

		$signRequest = $this->createSignRequestMock([
			'getId' => 171,
			'getMetadata' => [],
		]);
		$service->setSignRequest($signRequest);

		$actual = $this->invokePrivate($service, 'getSignatureParams');
		$this->assertEquals($expectedIssuerCN, $actual['IssuerCommonName']);
		$this->assertEquals($expectedSignerCN, $actual['SignerCommonName']);
		$this->assertEquals('uuid', $actual['DocumentUUID']);
		$this->assertEquals('https://example.test/libresign.page.validationFileWithShortUrl/uuid', $actual['ValidationURL']);
		$this->assertArrayHasKey('DocumentUUID', $actual);
		$this->assertArrayHasKey('ValidationURL', $actual);
		$this->assertArrayNotHasKey('qrcode', $actual);
		$this->assertArrayHasKey('LocalSignerTimezone', $actual);
		$this->assertArrayHasKey('LocalSignerSignatureDateTime', $actual);
	}

	public function testGetSignatureParamsUsesCustomValidationSite(): void {
		$service = $this->getService(['readCertificate']);

		$this->policyValues[FooterPolicy::KEY] = FooterPolicyValue::encode([
			...FooterPolicyValue::defaults(),
			'validationSite' => 'https://validator.example/path/',
		]);

		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setUuid('uuid');
		$service->setLibreSignFile($libreSignFile);

		$service->method('readCertificate')->willReturn([
			'issuer' => ['CN' => 'LibreCode'],
			'subject' => ['CN' => 'Jane Doe'],
		]);

		$signRequest = $this->createSignRequestMock([
			'getId' => 171,
			'getMetadata' => [],
		]);
		$service->setSignRequest($signRequest);

		$actual = $this->invokePrivate($service, 'getSignatureParams');
		$this->assertEquals('https://validator.example/path/uuid', $actual['ValidationURL']);
		$this->assertArrayNotHasKey('qrcode', $actual);
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideFrozenFooterRequests')]
	public function testAFrozenRequestValidatesAtTheSiteItStores(int $status, array $metadata, ?File $envelope): void {
		// A regular signer could not submit this site, and a later admin change must not replace it.
		$this->policyValues[FooterPolicy::KEY] = FooterPolicyValue::encode(['validationSite' => 'https://current.example/']);
		$libreSignFile = $this->createRequestWithStoredFooter($status, $metadata, FooterPolicyValue::encode(['validationSite' => 'https://frozen.example/']));
		if ($envelope instanceof File) {
			$libreSignFile->setParentFileId(5);
			$this->fileMapper->method('findEnvelope')->with($libreSignFile)->willReturn($envelope);
		}

		$actual = $this->getSignatureParamsFor($libreSignFile);

		$this->assertSame('https://frozen.example/uuid', $actual['ValidationURL']);
		$this->assertNotContains(FooterPolicy::KEY, $this->resolvedPolicyKeys);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: ?File}> */
	public static function provideFrozenFooterRequests(): iterable {
		$frozenEnvelope = new File();
		$frozenEnvelope->setMetadata(['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']);

		yield 'sent' => [FileStatus::ABLE_TO_SIGN->value, ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'], null];
		yield 'returned to draft' => [FileStatus::DRAFT->value, ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'], null];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, [], null];
		yield 'document of a sent envelope' => [FileStatus::DRAFT->value, [], $frozenEnvelope];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideRequestsWithoutAFrozenFooter')]
	public function testARequestWithoutAFrozenFooterValidatesAtTheCurrentSite(int $status, array $metadata, ?string $storedFooter): void {
		$this->policyValues[FooterPolicy::KEY] = FooterPolicyValue::encode(['validationSite' => 'https://current.example/']);
		$libreSignFile = $this->createRequestWithStoredFooter($status, $metadata, $storedFooter);

		$actual = $this->getSignatureParamsFor($libreSignFile);

		$this->assertSame('https://current.example/uuid', $actual['ValidationURL']);
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: ?string}> */
	public static function provideRequestsWithoutAFrozenFooter(): iterable {
		yield 'sent before footers were stored' => [FileStatus::ABLE_TO_SIGN->value, [], null];
		yield 'draft never sent' => [FileStatus::DRAFT->value, [], FooterPolicyValue::encode(['validationSite' => 'https://draft.example/'])];
	}

	public function testAFrozenEnvelopeDocumentStampsAndValidatesWithTheFooterItStores(): void {
		$storedFooter = FooterPolicyValue::encode(['validationSite' => 'https://frozen.example/', 'customizeFooterTemplate' => true, 'footerTemplate' => '<p>Stored</p>']);
		$this->policyValues[FooterPolicy::KEY] = FooterPolicyValue::encode(['enabled' => false]);
		$libreSignFile = $this->createRequestWithStoredFooter(FileStatus::DRAFT->value, [], $storedFooter);
		$libreSignFile->setId(10);
		$libreSignFile->setParentFileId(5);
		$frozenEnvelope = new File();
		$frozenEnvelope->setMetadata(['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']);
		// The stamp and the validation URL share one lookup.
		$this->fileMapper->expects($this->once())->method('findEnvelope')->with($libreSignFile)->willReturn($frozenEnvelope);

		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('signer1');
		$signedFile = $this->createStub(\OCP\Files\File::class);
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('newFile')->willReturn($signedFile);
		$originalFile = $this->createMock(\OCP\Files\File::class);
		$originalFile->method('getContent')->willReturn('%PDF-original-content%');
		$originalFile->method('getExtension')->willReturn('pdf');
		$originalFile->method('getPath')->willReturn('/Documents/source.pdf');
		$originalFile->method('getOwner')->willReturn($owner);
		$originalFile->method('getParent')->willReturn($folder);

		$this->footerHandler->method('getMetadata')->willReturn(['d' => [['w' => 595.0, 'h' => 842.0]]]);
		$this->footerHandler->method('setTemplateVar')->willReturnSelf();
		$this->footerHandler
			->expects($this->once())
			->method('setPolicyValue')
			->with($storedFooter)
			->willReturnSelf();
		$this->footerHandler->method('getFooter')->willReturn('');

		$service = $this->getService(['getSignedFile', 'getSigners', 'readCertificate']);
		$service->method('getSignedFile')->willReturn(null);
		$service->method('getSigners')->willReturn([]);
		$service->method('readCertificate')->willReturn(['issuer' => ['CN' => 'LibreCode'], 'subject' => ['CN' => 'Jane Doe']]);
		$service->setSignRequest($this->createSignRequestMock(['getId' => 171, 'getMetadata' => []]));

		$actual = self::invokePrivate($service->setLibreSignFile($libreSignFile), 'getPdfToSign', [$originalFile]);
		$signatureParams = self::invokePrivate($service, 'getSignatureParams');

		$this->assertSame($signedFile, $actual);
		$this->assertSame('https://frozen.example/uuid', $signatureParams['ValidationURL']);
		$this->assertNotContains(FooterPolicy::KEY, $this->resolvedPolicyKeys);
	}

	/** @param array<string, mixed> $metadata */
	private function createRequestWithStoredFooter(int $status, array $metadata, ?string $storedFooter): File {
		$libreSignFile = new File();
		$libreSignFile->setUuid('uuid');
		$libreSignFile->setStatus($status);
		if ($storedFooter !== null) {
			$metadata['policy_snapshot'] = [
				FooterPolicy::KEY => ['effectiveValue' => $storedFooter, 'sourceScope' => 'request'],
			];
		}
		$libreSignFile->setMetadata($metadata);
		return $libreSignFile;
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('provideDocMdpLevelsGivenToTheEngine')]
	public function testTheEngineCertifiesWithTheLevelTheFrozenRequestStores(int $status, array $metadata, ?File $envelope, ?DocMdpLevel $expected): void {
		$libreSignFile = new File();
		$libreSignFile->setUuid('uuid');
		$libreSignFile->setStatus($status);
		$libreSignFile->setMetadata($metadata);
		$libreSignFile->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);
		if ($envelope instanceof File) {
			$libreSignFile->setParentFileId(5);
			$this->fileMapper->method('findEnvelope')->with($libreSignFile)->willReturn($envelope);
		}

		$pfx = $this->createMock(\OCP\Files\File::class);
		$pfx->method('getContent')->willReturn('pfx');
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('get')->willReturn($pfx);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('getFolder')->willReturn($folder);
		$engine = new Pkcs12Handler(
			$folderService,
			$this->appConfig,
			$this->createStub(CertificateEngineFactory::class),
			$this->l10n,
			$this->createStub(LoggerInterface::class),
			$this->createStub(CaIdentifierService::class),
			$this->createStub(DocMdpHandler::class),
			$this->createStub(CrlService::class),
			$this->createStub(PdfSignatureValidationService::class),
		);

		$service = $this->getService(['getFileToSign', 'readCertificate']);
		$service->method('getFileToSign')->willReturn($this->createStub(\OCP\Files\File::class));
		$service->method('readCertificate')->willReturn(['issuer' => ['CN' => 'LibreCode'], 'subject' => ['CN' => 'Jane Doe']]);
		$service->setLibreSignFile($libreSignFile);
		$service->setSignRequest($this->createSignRequestMock(['getId' => 171, 'getMetadata' => []]));
		(new \ReflectionProperty(SignFileService::class, 'engine'))->setValue($service, $engine);

		self::invokePrivate($service, 'configureEngine');

		$this->assertSame($expected, $engine->getDocMdpLevel());
	}

	/** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: ?File, 3: ?DocMdpLevel}> */
	public static function provideDocMdpLevelsGivenToTheEngine(): iterable {
		$frozen = ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'];
		$stored = ['policy_snapshot' => [DocMdpPolicy::KEY => ['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'system']]];
		$frozenEnvelope = new File();
		$frozenEnvelope->setMetadata($frozen);

		yield 'sent' => [FileStatus::ABLE_TO_SIGN->value, $frozen + $stored, null, DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED];
		yield 'returned to draft' => [FileStatus::DRAFT->value, $frozen + $stored, null, DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED];
		yield 'sent before the freeze was recorded' => [FileStatus::ABLE_TO_SIGN->value, $stored, null, DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED];
		yield 'document of a sent envelope' => [FileStatus::DRAFT->value, $stored, $frozenEnvelope, DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED];
		yield 'sent before the level was stored' => [FileStatus::ABLE_TO_SIGN->value, $frozen, null, null];
		yield 'draft never sent' => [FileStatus::DRAFT->value, $stored, null, null];
	}

	/** @return array<string, mixed> */
	private function getSignatureParamsFor(File $libreSignFile): array {
		$service = $this->getService(['readCertificate']);
		$service->setLibreSignFile($libreSignFile);
		$service->method('readCertificate')->willReturn([
			'issuer' => ['CN' => 'LibreCode'],
			'subject' => ['CN' => 'Jane Doe'],
		]);
		$service->setSignRequest($this->createSignRequestMock([
			'getId' => 171,
			'getMetadata' => [],
		]));

		return $this->invokePrivate($service, 'getSignatureParams');
	}

	public static function providerGetSignatureParamsCommonName(): array {
		return [
			'simple CNs' => [
				[
					'issuer' => ['CN' => 'LibreCode'],
					'subject' => ['CN' => 'Jane Doe'],
				],
				'LibreCode',
				'Jane Doe',
			],
			'array CNs should be normalized' => [
				[
					'issuer' => ['CN' => ['LibreCode', 'CA']],
					'subject' => ['CN' => ['Doe', 'Jane']],
				],
				'LibreCode, CA',
				'Doe, Jane',
			],
			'empty CNs' => [
				[
					'issuer' => ['CN' => ''],
					'subject' => ['CN' => ''],
				],
				'',
				'',
			],
			'legacy AD/LDAP cert with account: prefix in CN array' => [
				[
					'issuer' => ['CN' => 'LibreCode CA'],
					'subject' => ['CN' => ['account:johndoe', 'John Doe']],
				],
				'LibreCode CA',
				'John Doe',
			],
			'legacy AD/LDAP cert with spaced account: prefix in CN array' => [
				[
					'issuer' => ['CN' => 'LibreCode CA'],
					'subject' => ['CN' => ['account: johndoe', 'John Doe']],
				],
				'LibreCode CA',
				'John Doe',
			],
		];
	}

	#[DataProvider('providerGetSignatureParamsSignerEmail')]
	public function testGetSignatureParamsSignerEmail(
		array $certData,
		string $authenticatedUserEmail,
		array $expected,
	): void {
		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setUuid('uuid');

		$expectedEmail = $expected['SignerEmail'] ?? null;
		$this->subjectAlternativeNameService
			->method('extractEmailFromCertificate')
			->willReturn($expectedEmail);

		$service = $this->getService(['readCertificate']);
		$service->method('readCertificate')
			->willReturn($certData);
		$service->setLibreSignFile($libreSignFile);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): int|array
				=> match ($method) {
					'getId' => 171,
					'getMetadata' => [],
				}
			);
		$service->setSignRequest($signRequest);

		if ($authenticatedUserEmail) {
			$user = $this->createMock(\OCP\IUser::class);
			$user->method('getEMailAddress')->willReturn($authenticatedUserEmail);
		} else {
			$user = null;
		}
		$service->setCurrentUser($user);

		$actual = $this->invokePrivate($service, 'getSignatureParams');
		if (isset($expected['SignerEmail'])) {
			$this->assertArrayHasKey('SignerEmail', $actual);
			$this->assertEquals($expected['SignerEmail'], $actual['SignerEmail']);
		} else {
			$this->assertArrayNotHasKey('SignerEmail', $actual);
		}
	}

	public static function providerGetSignatureParamsSignerEmail(): array {
		return [
			[
				[], '', [],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => '',
					],
				],
				'',
				[
				],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => 'email:test@email.coop',
					],
				],
				'',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => 'email:test@email.coop,otherinfo',
					],
				],
				'',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => 'otherinfo,email:test@email.coop',
					],
				],
				'',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => 'otherinfo,email:test@email.coop,moreinfo',
					],
				],
				'',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
			[
				[
					'extensions' => [
						'subjectAltName' => 'test@email.coop',
					],
				],
				'',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
			[
				[],
				'test@email.coop',
				[
					'SignerEmail' => 'test@email.coop',
				],
			],
		];
	}

	#[DataProvider('providerGetSignatureParamsSignerEmailFallback')]
	public function testGetSignatureParamsSignerEmailFallback(
		string $methodName,
		string $email,
	): void {
		$service = $this->getService(['readCertificate']);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturn(171);
		$service->setSignRequest($signRequest);

		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getName')->willReturn($methodName);
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue($email);
		$identifyMethod->method('getEntity')->willReturn($entity);
		$this->identifyMethodService->method('getIdentifiedMethod')->willReturn($identifyMethod);

		$actual = $this->invokePrivate($service, 'getSignatureParams');
		if (empty($email)) {
			$this->assertArrayNotHasKey('SignerEmail', $actual);
		} else {
			$this->assertArrayHasKey('SignerEmail', $actual);
			$this->assertEquals($email, $actual['SignerEmail']);
		}
	}

	public static function providerGetSignatureParamsSignerEmailFallback(): array {
		return [
			['account', '',],
			['email', 'signer@email.tld',],
		];
	}

	#[DataProvider('providerGetSignatureParamsMetadata')]
	public function testGetSignatureParamsMetadata(
		array $metadata,
		array $expected,
	): void {
		$service = $this->getService(['readCertificate']);
		$service->method('readCertificate')->willReturn([]);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): int|array
				=> match ($method) {
					'getId' => 171,
					'getMetadata' => $metadata,
				}
			);
		$service->setSignRequest($signRequest);
		$actual = $this->invokePrivate($service, 'getSignatureParams');
		if ($expected === []) {
			$this->assertArrayNotHasKey('SignerIP', $actual);
			$this->assertArrayNotHasKey('SignerUserAgent', $actual);
			return;
		}
		if (isset($expected['SignerIP'])) {
			$this->assertArrayHasKey('SignerIP', $actual);
			$this->assertEquals($expected['SignerIP'], $actual['SignerIP']);
		} else {
			$this->assertArrayNotHasKey('SignerIP', $actual);
		}
		if (isset($expected['SignerUserAgent'])) {
			$this->assertArrayHasKey('SignerUserAgent', $actual);
			$this->assertEquals($expected['SignerUserAgent'], $actual['SignerUserAgent']);
		} else {
			$this->assertArrayNotHasKey('SignerUserAgent', $actual);
		}
	}

	public static function providerGetSignatureParamsMetadata(): array {
		return [
			[[], []],
			[
				[
					'remote-address' => '',
					'user-agent' => '',
				],
				[
					'SignerIP' => '',
					'SignerUserAgent' => '',
				],
			],
			[
				[
					'remote-address' => '127.0.0.1',
					'user-agent' => 'Robot',
				],
				[
					'SignerIP' => '127.0.0.1',
					'SignerUserAgent' => 'Robot',
				],
			],
		];
	}

	#[DataProvider('providerGetSignatureParamsPageDimensions')]
	public function testGetSignatureParamsPageDimensions(
		?array $fileMetadata,
		bool $expectPageDimensions,
	): void {
		$service = $this->getService(['readCertificate']);
		$service->method('readCertificate')->willReturn([]);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method): int|array|null => match ($method) {
			'getId' => 1,
			'getMetadata' => [],
			default => null,
		});
		$service->setSignRequest($signRequest);

		$libreSignFile = new File();
		if ($fileMetadata !== null) {
			$libreSignFile->setMetadata($fileMetadata);
		}
		$service->setLibreSignFile($libreSignFile);

		$actual = $this->invokePrivate($service, 'getSignatureParams');

		if ($expectPageDimensions) {
			$this->assertArrayHasKey('PageDimensions', $actual);
			$this->assertSame($fileMetadata['d'], $actual['PageDimensions']);
		} else {
			$this->assertArrayNotHasKey('PageDimensions', $actual);
		}
	}

	public static function providerGetSignatureParamsPageDimensions(): array {
		return [
			'file entity is null' => [null, false],
			'metadata has no d key' => [['other' => 'data'], false],
			'metadata with empty d array' => [['d' => []], false],
			'metadata with page dimensions populates PageDimensions' => [
				['d' => [['w' => 800, 'h' => 600]]],
				true,
			],
		];
	}

	#[DataProvider('providerSetVisibleElements')]
	public function testSetVisibleElements(
		array $signerList,
		array $fileElements,
		array $tempFiles,
		array $signatureFile,
		bool $canCreateSignature,
		?string $exception,
		bool $isAuthenticatedSigner,
	): void {
		$service = $this->getService();
		$signRequest = $this->createMock(SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): int
				=> match ($method) {
					'getFileId' => 171,
					'getId' => 171,
				}
			);
		$service->setSignRequest($signRequest);

		$fileElements = array_map(function (array $value): FileElement {
			$fileElement = new FileElement();
			$fileElement->setId($value['id']);
			return $fileElement;
		}, $fileElements);
		$this->fileElementMapper->method('getByFileIdAndSignRequestId')->willReturn($fileElements);

		$this->signerElementsService->method('canCreateSignature')->willReturn($canCreateSignature);

		$this->userElementMapper->method('findOne')->willReturnCallback(function () use ($signatureFile): UserElement {
			if ($signatureFile !== []) {
				$userElement = new UserElement();
				$userElement->setFileId(1);
				return $userElement;
			}
			throw new DoesNotExistException('User element not found');
		});

		$this->folderService->method('getFileByNodeId')
			->willReturnCallback(function (int $id) use ($signatureFile): \OCP\Files\File {
				if (isset($signatureFile[$id]) && $signatureFile[$id]['valid']) {
					$file = $this->createMock(\OCP\Files\File::class);
					$file->method('getContent')->willReturn($signatureFile[$id]['content']);
					return $file;
				}
				throw new NotFoundException();
			});

		\bovigo\vfs\vfsStream::setup('home');
		$this->tempManager->method('getTemporaryFile')
			->willReturnCallback(function (string $postFix): string {
				preg_match('/.*(\d+).*/', $postFix, $matches);
				return 'vfs://home/_' . $matches[1] . '.png';
			});

		if ($exception) {
			$this->expectException($exception);
		}

		if ($isAuthenticatedSigner) {
			$currentUser = $this->createMock(\OCP\IUser::class);
		}
		$service->setCurrentUser($currentUser ?? null);

		$service->setVisibleElements($signerList);

		if (!$exception) {
			$visibleElements = $service->getVisibleElements();
			$this->assertCount(count($fileElements), $visibleElements);
			foreach ($fileElements as $key => $element) {
				$elementId = $element->getId();
				$this->assertArrayHasKey($elementId, $visibleElements);
				$this->assertSame($element, $visibleElements[$elementId]->getFileElement());
				$this->assertEquals(
					isset($signerList[$key], $signerList[$key]['profileNodeId'], $tempFiles[$signerList[$key]['profileNodeId']])
						? $tempFiles[$signerList[$key]['profileNodeId']] . '/_' . $signerList[$key]['profileNodeId'] . '.png'
						: '',
					$visibleElements[$elementId]->getTempFile(),
				);
			}
		}
	}

	public static function providerSetVisibleElements(): array {
		$validDocumentId = 171;
		$validProfileNodeId = 1;
		$vfsPath = 'vfs://home';

		return [
			'empty list, can create signature' => self::createScenarioSetVisibleElements(
				signerList: [],
				fileElements: [],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
			),

			'empty list, cannot create signature' => self::createScenarioSetVisibleElements(
				signerList: [],
				fileElements: [],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: false,
				isAuthenticatedSigner: true,
			),

			'valid signer with signature file, valid content of signature file' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => true, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
			),

			'valid signer with signature file, invalid content of signature file' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => false],
				signatureFile: [$validProfileNodeId => ['valid' => true, 'content' => '']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			'invalid signature file, with invalid user element' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => false, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			'invalid signature file, with invalid type of profileNodeId' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => 'not-a-number'],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => false, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			'invalid signature file' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => false, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			'missing profileNodeId throws exception' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			// Regression: canCreateSignature=true but signer submits no element (clickToSign).
			// Before the fix `if (!$element) { continue; }` silently skipped the DB file element,
			// producing an empty visibleElements array and no stamp on the document.
			'canCreateSignature true, signer submits no element (clickToSign): element still included' => self::createScenarioSetVisibleElements(
				signerList: [],      // user did not submit any drawn signature
				fileElements: [['id' => $validDocumentId]], // admin placed element on doc
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
			),

			'cannot create signature, visible element fallback' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: false,
				isAuthenticatedSigner: true,
			),
			'no authenticated user, missing session file' => self::createScenarioSetVisibleElements(
				signerList: [['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId]],
				fileElements: [['id' => $validDocumentId]],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: true,
				isAuthenticatedSigner: false,
				expectedException: LibresignException::class,
			),
			'user fallback with valid user element' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => true, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
			),

			'authenticated user, file not found' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [],
				signatureFile: [],
				canCreateSignature: true,
				isAuthenticatedSigner: true,
				expectedException: LibresignException::class,
			),

			'unauthenticated signer with file in folder service (WhatsApp scenario)' => self::createScenarioSetVisibleElements(
				signerList: [
					['documentElementId' => $validDocumentId, 'profileNodeId' => $validProfileNodeId],
				],
				fileElements: [
					['id' => $validDocumentId],
				],
				tempFiles: [$validProfileNodeId => $vfsPath],
				signatureFile: [$validProfileNodeId => ['valid' => true, 'content' => 'valid content']],
				canCreateSignature: true,
				isAuthenticatedSigner: false,
			),
		];
	}

	private static function createScenarioSetVisibleElements(
		array $signerList = [],
		array $fileElements = [],
		array $tempFiles = [],
		array $signatureFile = [],
		bool $canCreateSignature = false,
		bool $isAuthenticatedSigner = false,
		?string $expectedException = null,
	): array {
		return [
			$signerList,
			$fileElements,
			$tempFiles,
			$signatureFile,
			$canCreateSignature,
			$expectedException,
			$isAuthenticatedSigner,
		];
	}

	#[DataProvider('providerGetSignedFile')]
	public function testGetSignedFile(
		int $timesCalled,
		string $managerUid,
		?string $ownerUid = null,
		?int $nodeId = null,
	): void {
		$service = $this->getService(['getNodeByIdUsingUid']);

		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setSignedNodeId($nodeId);
		$libreSignFile->setUserId($managerUid);
		$service->setLibreSignFile($libreSignFile);

		$fileToSign = $this->createMock(\OCP\Files\File::class);
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn($ownerUid);
		$fileToSign->method('getOwner')->willReturn($user);
		$service
			->expects($this->exactly($timesCalled))
			->method('getNodeByIdUsingUid')
			->willReturn($fileToSign);

		$this->invokePrivate($service, 'getSignedFile');
	}

	public static function providerGetSignedFile(): array {
		return [
			[0, 'managerUid', '', null],
			[1, 'managerUid', 'managerUid', 1],
			[2, 'managerUid', 'johndoe', 1],
		];
	}

	#[DataProvider('providerGetNodeByIdUsingUid')]
	public function testGetNodeByIdUsingUid(
		string $typeOfNode,
		string $exceptionMessage,
	): void {
		$service = $this->getService();
		if ($exceptionMessage) {
			$this->expectExceptionMessageMatches($exceptionMessage);
		}
		$leaf = $this->createStub($typeOfNode);
		$this->folderService->method('getReadableNodeById')->willReturnCallback(fn (): \OCP\Files\Node => match ($exceptionMessage) {
			'/User not found/' => throw new UserNotFoundException(),
			'/not have permission/' => throw new NotPermittedException(),
			default => $leaf,
		});

		$actual = $this->invokePrivate($service, 'getNodeByIdUsingUid', ['', 1]);
		$this->assertEquals($leaf, $actual);
	}

	public static function providerGetNodeByIdUsingUid(): array {
		return [
			[\OCP\Files\Folder::class, '/User not found/'],
			[\OCP\Files\Folder::class, '/not have permission/'],
			[\OCP\Files\Folder::class, '/File not found/'],
			[\OCP\Files\File::class, ''],
		];
	}

	#[DataProvider('approvalFailurePaths')]
	public function testApprovalReservationIsReleasedWhenRecordingEngineFailureThrows(bool $singleFile): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(12);
		$file->setStatus(\OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value);
		$request = new SignRequest();
		$request->setId(20);
		$request->setFileId(12);
		$service = $this->getService(['getEngine', 'validateDocMdpAllowsSignatures']);
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->expects($this->once())->method('sign')->willThrowException(new \RuntimeException('Engine failed'));
		$service->method('getEngine')->willReturn($engine);
		$this->approvalGuard->expects($this->once())->method('beginSigning')
			->with($file, $singleFile)->willReturn(\OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value);
		$this->approvalGuard->expects($this->once())->method('releaseFailedSigning')
			->with($file, \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value, $singleFile ? $request : null);
		$this->fileMapper->expects($this->once())->method('update')
			->willThrowException(new \RuntimeException('Unable to record engine failure'));
		$service->setLibreSignFile($file)->setSignRequest($request);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unable to record engine failure');
		if ($singleFile) {
			$service->signSingleFile($file, $request);
		} else {
			$service->sign();
		}
	}

	public static function approvalFailurePaths(): array {
		return ['sequential' => [false], 'single file' => [true]];
	}

	public function testSignThrowsExceptionWhenDocMdpLevel1Detected(): void {
		$this->expectException(LibresignException::class);
		$service = $this->getService(['getNextcloudFiles', 'getEngine']);

		$nextcloudFile = $this->createMock(\OCP\Files\File::class);
		$nextcloudFile->method('getContent')->willReturn(file_get_contents(__DIR__ . '/../../fixtures/pdfs/real_jsignpdf_level1.pdf'));
		$service->method('getNextcloudFiles')->willReturn([$nextcloudFile]);

		$engineMock = $this->createStub(Pkcs12Handler::class);
		$service->method('getEngine')->willReturn($engineMock);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn (string $method): ?int => match ($method) {
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});

		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('getDocmdpLevelEnum')->willReturn(\OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED);

		$service
			->setSignRequest($signRequest)
			->setLibreSignFile($libreSignFile)
			->sign();
	}

	#[DataProvider('provideValidateDocMdpAllowsSignaturesScenarios')]
	public function testValidateDocMdpAllowsSignaturesWithVariousPdfFixtures(
		callable $pdfContentGenerator,
		DocMdpLevel $fileDocMdpLevel,
		bool $shouldThrowException,
	): void {
		if (!$shouldThrowException) {
			$this->expectNotToPerformAssertions();
		} else {
			$this->expectException(LibresignException::class);
		}

		$service = $this->getService(['getLibreSignFileAsResource']);

		$pdfContent = $pdfContentGenerator($this);
		$resource = fopen('php://memory', 'r+');
		fwrite($resource, (string)$pdfContent);
		rewind($resource);

		$service->method('getLibreSignFileAsResource')->willReturn($resource);

		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('getDocmdpLevelEnum')->willReturn($fileDocMdpLevel);
		$service->setLibreSignFile($libreSignFile);

		self::invokePrivate($service, 'validateDocMdpAllowsSignatures');
	}

	public static function provideValidateDocMdpAllowsSignaturesScenarios(): array {
		return [
			'Unsigned PDF - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createMinimalPdf(),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'Stored level 1, unsigned PDF - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createMinimalPdf(),
				'fileDocMdpLevel' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'shouldThrowException' => false,
			],
			'DocMDP level 0 (not certified) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(0, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 1 (no changes allowed) - SHOULD throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(1, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => true,
			],
			'DocMDP level 2 (form filling allowed) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(2, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 3 (annotations allowed) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(3, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 1 with modifications - SHOULD throw exception' => [
				'pdfContentGenerator' => fn (self $test): string => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(1, true),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => true,
			],
		];
	}

	#[DataProvider('providerSetVisibleElementsValidation')]
	public function testSetVisibleElementsValidation(
		array $signerList,
		?int $fileId,
		?int $signRequestId,
		?string $expectedException,
	): void {
		$service = $this->getService();
		$signRequest = $this->createMock(SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method): ?int
				=> match ($method) {
					'getFileId' => $fileId,
					'getId' => $signRequestId,
				}
			);
		$service->setSignRequest($signRequest);

		$this->fileElementMapper->method('getByFileIdAndSignRequestId')->willReturn([]);
		$this->signerElementsService->method('canCreateSignature')->willReturn(false);

		if ($expectedException) {
			$this->expectException($expectedException);
		}

		$result = $service->setVisibleElements($signerList);

		$this->assertSame($service, $result);
	}

	public static function providerSetVisibleElementsValidation(): array {
		return [
			[[], null, 171, null],
			[[], 171, null, null],
			[[], null, null, null],
			[[['documentElementId' => 171]], null, 171, LibresignException::class],
			[[['documentElementId' => 171]], 171, null, LibresignException::class],
			[[['documentElementId' => 171]], null, null, LibresignException::class],
		];
	}

	public function testASignerWhoRejectedCannotSignThroughTheirUuid(): void {
		$service = $this->getService();

		$uuid = '123e4567-e89b-12d3-a456-426614174000';
		$file = new File();
		$file->setId(10);
		$file->setNodeType('file');

		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setSigningOrder(0);
		$signRequest->setStatus(SignRequestStatus::REJECTED->value);

		$this->signRequestMapper->method('getByUuid')->with($uuid)->willReturn($signRequest);
		$this->sequentialSigningService->method('isOrderedNumericFlow')->willReturn(false);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('You rejected this document, so you cannot sign it.');

		$service->getSignRequestToSign($file, $uuid, null);
	}

	public function testGetSignRequestToSignUsesUuid(): void {
		$service = $this->getService();

		$uuid = '123e4567-e89b-12d3-a456-426614174000';
		$file = new File();
		$file->setId(10);
		$file->setNodeType('file');

		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setSigningOrder(0);

		$this->signingRequestValidator->expects($this->once())
			->method('fileCanBeSigned')
			->with($file);
		$this->signerValidator->expects($this->once())
			->method('validateUuidFormat')
			->with($uuid);
		$this->signRequestMapper->expects($this->once())
			->method('getByUuid')
			->with($uuid)
			->willReturn($signRequest);
		$this->sequentialSigningService->expects($this->once())
			->method('setFile')
			->with($file);
		$this->sequentialSigningService->method('isOrderedNumericFlow')
			->willReturn(false);

		$result = $service->getSignRequestToSign($file, $uuid, null);

		$this->assertSame($signRequest, $result);
	}

	public static function participantRoles(): array {
		return [
			'signer, by UUID' => [ParticipantRole::SIGNER, true],
			'signer, by file ID' => [ParticipantRole::SIGNER, false],
			'observer, by UUID' => [ParticipantRole::OBSERVER, true],
			'observer, by file ID' => [ParticipantRole::OBSERVER, false],
		];
	}

	#[DataProvider('participantRoles')]
	public function testOnlyAParticipantWhoSignsGetsASignRequestToSign(ParticipantRole $role, bool $useUuid): void {
		$file = new File();
		$file->setId(10);
		$file->setNodeType('file');

		$signRequest = new SignRequest();
		$signRequest->setId(20);
		$signRequest->setFileId(10);
		$signRequest->setSigningOrder(0);
		$signRequest->setParticipantRoleEnum($role);
		$this->signRequestMapper->method('getByUuid')->willReturn($signRequest);
		$this->signRequestMapper->method('getByFileId')->willReturn([$signRequest]);

		$entity = new IdentifyMethod();
		$entity->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
		$entity->setIdentifierValue('participant');
		$this->identifyMethodMapper->method('getIdentifyMethodsFromSignRequestId')->willReturn([$entity]);
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('participant');

		if (!$role->canSign()) {
			$this->expectException(LibresignException::class);
		}

		$result = $this->getService()->getSignRequestToSign($file, $useUuid ? '123e4567-e89b-12d3-a456-426614174000' : null, $user);

		$this->assertSame($signRequest, $result);
	}

	#[DataProvider('identificationDocumentRejectionSigningCases')]
	public function testRejectedIdDocCannotBeSignedThroughAnyLookupRoute(bool $useUuid): void {
		$service = $this->getService();
		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setNodeType('file');
		$document = new IdDocs();
		$document->setRejectedAt(new \DateTime('2026-11-12T12:00:00Z'));
		$this->idDocsMapper->method('getByFileId')->with(10)->willReturn($document);
		$this->signRequestService->expects($this->never())->method('createOrUpdateSignRequest');
		$this->signRequestMapper->expects($this->never())->method('getByUuid');
		$this->signRequestMapper->expects($this->never())->method('getByFileId');
		$user = $this->createMock(\OCP\IUser::class);
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Rejected identification documents cannot be signed.');
		$service->getSignRequestToSign($file, $useUuid ? '123e4567-e89b-12d3-a456-426614174000' : null, $user);
	}

	public static function identificationDocumentRejectionSigningCases(): array {
		return [
			'file id' => [false],
			'sign request uuid' => [true],
		];
	}

	public function testGetSignRequestToSignCreatesApproverSignRequest(): void {
		$service = $this->getService();

		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setNodeType('file');

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('approver');
		$user->method('getDisplayName')->willReturn('Approver Name');
		$user->method('getEMailAddress')->willReturn('approver@example.test');

		$signRequest = new SignRequest();
		$signRequest->setId(30);
		$signRequest->setFileId(10);
		$signRequest->setSigningOrder(0);

		$this->signingRequestValidator->expects($this->once())
			->method('fileCanBeSigned')
			->with($file);
		$this->identityDocumentValidator->expects($this->once())
			->method('userCanApproveValidationDocuments')
			->with($user, false)
			->willReturn(true);
		$this->identityDocumentValidator->expects($this->once())
			->method('canApproverSignIdDoc')
			->with($user, 10, $file->getStatus())
			->willReturn(true);
		$this->sequentialSigningService->expects($this->exactly(2))
			->method('setFile')
			->with($file);
		$this->signRequestService->expects($this->once())
			->method('createOrUpdateSignRequest')
			->with(
				identifyMethods: [IdentifyMethodService::IDENTIFY_ACCOUNT => 'approver'],
				displayName: 'Approver Name',
				description: '',
				notify: false,
				fileId: 10,
				signingOrder: 0,
				fileStatus: FileStatus::ABLE_TO_SIGN->value,
			)
			->willReturn($signRequest);
		$this->sequentialSigningService->method('isOrderedNumericFlow')
			->willReturn(false);

		$result = $service->getSignRequestToSign($file, null, $user);

		$this->assertSame($signRequest, $result);
	}

	public static function providerGetSignRequestToSignIdentifyMethod(): array {
		return [
			'email matches uid' => [
				IdentifyMethodService::IDENTIFY_EMAIL,
				'user-1',
				'user-1',
				'user-1@example.test',
				false,
			],
			'email matches address' => [
				IdentifyMethodService::IDENTIFY_EMAIL,
				'user-1@example.test',
				'user-1',
				'user-1@example.test',
				false,
			],
			'account matches uid' => [
				IdentifyMethodService::IDENTIFY_ACCOUNT,
				'user-1',
				'user-1',
				'user-1@example.test',
				false,
			],
			'no match' => [
				IdentifyMethodService::IDENTIFY_EMAIL,
				'other@example.test',
				'user-1',
				'user-1@example.test',
				true,
			],
		];
	}

	#[DataProvider('providerGetSignRequestToSignIdentifyMethod')]
	public function testGetSignRequestToSignFindsByIdentifyMethod(
		string $identifierKey,
		string $identifierValue,
		string $userId,
		string $userEmail,
		bool $expectException,
	): void {
		$service = $this->getService();

		$file = new File();
		$file->setId(10);
		$file->setNodeType('file');

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn($userId);
		$user->method('getEMailAddress')->willReturn($userEmail);
		$user->method('getDisplayName')->willReturn('User Name');

		$signRequestA = new SignRequest();
		$signRequestA->setId(101);
		$signRequestA->setFileId(10);
		$signRequestA->setSigningOrder(0);

		$signRequestB = new SignRequest();
		$signRequestB->setId(102);
		$signRequestB->setFileId(10);
		$signRequestB->setSigningOrder(0);

		$identifyMethodA = new IdentifyMethod();
		$identifyMethodA->setIdentifierKey($identifierKey);
		$identifyMethodA->setIdentifierValue($identifierValue);

		$identifyMethodB = new IdentifyMethod();
		$identifyMethodB->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$identifyMethodB->setIdentifierValue('other@example.test');

		$this->signingRequestValidator->expects($this->once())
			->method('fileCanBeSigned')
			->with($file);
		$this->identityDocumentValidator->method('userCanApproveValidationDocuments')
			->willReturn(false);
		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with(10)
			->willReturn([$signRequestA, $signRequestB]);
		$identifyMethodCalls = $expectException ? 2 : 1;
		$this->identifyMethodMapper->expects($this->exactly($identifyMethodCalls))
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturnMap([
				[101, [$identifyMethodA]],
				[102, [$identifyMethodB]],
			]);
		$setFileCalls = $expectException ? 0 : 1;
		$this->sequentialSigningService->expects($this->exactly($setFileCalls))
			->method('setFile')
			->with($file);
		$this->sequentialSigningService->method('isOrderedNumericFlow')
			->willReturn(false);

		if ($expectException) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('Invalid data to sign file');
		}

		$result = $service->getSignRequestToSign($file, null, $user);

		if (!$expectException) {
			$this->assertSame($signRequestA, $result);
		}
	}

	public function testGetSignRequestToSignFallsBackWhenApproverCreationFails(): void {
		$service = $this->getService();

		$file = new File();
		$file->setId(10);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setNodeType('file');

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('approver');
		$user->method('getEMailAddress')->willReturn('approver@example.test');
		$user->method('getDisplayName')->willReturn('Approver Name');

		$signRequest = new SignRequest();
		$signRequest->setId(201);
		$signRequest->setFileId(10);
		$signRequest->setSigningOrder(0);

		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
		$identifyMethod->setIdentifierValue('approver');

		$this->signingRequestValidator->expects($this->once())
			->method('fileCanBeSigned')
			->with($file);
		$this->identityDocumentValidator->expects($this->once())
			->method('userCanApproveValidationDocuments')
			->with($user, false)
			->willReturn(true);
		$this->identityDocumentValidator->expects($this->once())
			->method('canApproverSignIdDoc')
			->with($user, 10, $file->getStatus())
			->willReturn(false);
		$this->signRequestService->expects($this->never())
			->method('createOrUpdateSignRequest');
		$this->signRequestMapper->expects($this->once())
			->method('getByFileId')
			->with(10)
			->willReturn([$signRequest]);
		$this->identifyMethodMapper->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(201)
			->willReturn([$identifyMethod]);
		$this->sequentialSigningService->expects($this->once())
			->method('setFile')
			->with($file);
		$this->sequentialSigningService->method('isOrderedNumericFlow')
			->willReturn(false);

		$result = $service->getSignRequestToSign($file, null, $user);

		$this->assertSame($signRequest, $result);
	}
	public function testGetSignRequestsToSignForStandaloneFile(): void {
		$service = $this->getService();

		$file = new File();
		$file->setId(1);
		$file->setNodeType('file');

		$signRequest = new SignRequest();
		$signRequest->setId(10);
		$signRequest->setFileId(1);

		$service->setLibreSignFile($file);
		$service->setSignRequest($signRequest);

		$result = self::invokePrivate($service, 'getSignRequestsToSign');
		$this->assertSame($signRequest, $result[0]['signRequest']);
	}

	public function testGetSignRequestsToSignForEnvelopeWithChildren(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');

		$signRequest = new SignRequest();
		$signRequest->setId(10);
		$signRequest->setFileId(1);

		$child1 = new File();
		$child1->setId(2);
		$child2 = new File();
		$child2->setId(3);

		$childSr1 = new SignRequest();
		$childSr1->setId(20);
		$childSr1->setFileId(2);

		$childSr2 = new SignRequest();
		$childSr2->setId(21);
		$childSr2->setFileId(3);

		$this->fileMapper->method('getChildrenFiles')
			->with(1)
			->willReturn([$child1, $child2]);

		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(1, 10)
			->willReturn([$childSr1, $childSr2]);

		$service->setLibreSignFile($envelope);
		$service->setSignRequest($signRequest);

		$result = self::invokePrivate($service, 'getSignRequestsToSign');
		$this->assertSame(20, $result[0]['signRequest']->getId());
		$this->assertSame(3, $result[1]['file']->getId());
		$this->assertSame(21, $result[1]['signRequest']->getId());
	}

	public function testGetSignRequestsToSignThrowsWhenNoChildrenFiles(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');

		$signRequest = new SignRequest();
		$signRequest->setId(10);

		$this->fileMapper->method('getChildrenFiles')
			->with(1)
			->willReturn([]);

		$service->setLibreSignFile($envelope);
		$service->setSignRequest($signRequest);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('No files found in envelope');

		self::invokePrivate($service, 'getSignRequestsToSign');
	}

	public function testGetSignRequestsToSignThrowsWhenNoSignRequests(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');

		$signRequest = new SignRequest();
		$signRequest->setId(10);

		$child = new File();
		$child->setId(2);

		$this->fileMapper->method('getChildrenFiles')
			->willReturn([$child]);

		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->willReturn([]);

		$service->setLibreSignFile($envelope);
		$service->setSignRequest($signRequest);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('No sign requests found for envelope files');

		self::invokePrivate($service, 'getSignRequestsToSign');
	}

	public static function getEnvelopeContextProvider(): array {
		return [
			'standalone file' => [null, 1, 'file', null],
			'envelope itself' => [null, 1, 'envelope', 1],
			'child file' => [1, 2, 'file', 1],
		];
	}

	#[DataProvider('getEnvelopeContextProvider')]
	public function testGetEnvelopeContext(?int $parentFileId, int $fileId, string $nodeType, ?int $expectedEnvelopeId): void {
		$service = $this->getService();

		$file = new File();
		$file->setId($fileId);
		$file->setNodeType($nodeType);
		$file->setParentFileId($parentFileId);

		$service->setLibreSignFile($file);

		if ($nodeType === 'file' && $parentFileId === null) {
			$signRequest = new SignRequest();
			$signRequest->setId(10);
			$service->setSignRequest($signRequest);
			$result = self::invokePrivate($service, 'getEnvelopeContext');
			$this->assertNull($result['envelopeSignRequest']);
		} elseif ($nodeType === 'envelope') {
			$signRequest = new SignRequest();
			$signRequest->setId(10);
			$service->setSignRequest($signRequest);
			$result = self::invokePrivate($service, 'getEnvelopeContext');
			$this->assertArrayHasKey('envelope', $result);
		} elseif ($nodeType === 'file' && $parentFileId !== null) {
			$envelope = new File();
			$envelope->setId($expectedEnvelopeId);
			$envelope->setNodeType('envelope');
			$this->fileMapper->method('getById')
				->with($expectedEnvelopeId)
				->willReturn($envelope);

			$identifyMethod = $this->createMock(IIdentifyMethod::class);
			$this->identifyMethodService->method('getIdentifiedMethod')
				->willReturn($identifyMethod);

			$envelopeSignRequest = new SignRequest();
			$envelopeSignRequest->setId(100);
			$envelopeSignRequest->setFileId($expectedEnvelopeId);

			$this->signRequestMapper->method('getByIdentifyMethodAndFileId')
				->with($identifyMethod, $expectedEnvelopeId)
				->willReturn($envelopeSignRequest);

			$childSignRequest = new SignRequest();
			$childSignRequest->setId(20);
			$childSignRequest->setFileId($fileId);
			$service->setSignRequest($childSignRequest);

			$result = self::invokePrivate($service, 'getEnvelopeContext');

			$this->assertSame($expectedEnvelopeId, $result['envelope']->getId());
		}
	}

	public function testGetEnvelopeContextReturnsNullWhenEnvelopeNotFound(): void {
		$service = $this->getService();

		$child = new File();
		$child->setId(2);
		$child->setNodeType('file');
		$child->setParentFileId(1);

		$childSignRequest = new SignRequest();
		$childSignRequest->setId(20);

		$this->fileMapper->method('getById')
			->willThrowException(new DoesNotExistException(''));

		$service->setLibreSignFile($child);
		$service->setSignRequest($childSignRequest);

		$result = self::invokePrivate($service, 'getEnvelopeContext');

		$this->assertNull($result['envelope']);
		$this->assertNull($result['envelopeSignRequest']);
	}

	public function testStoreCertificateInfoInMetadata(): void {
		$service = $this->getService();

		$signRequest = new SignRequest();
		$signRequest->setId(10);
		$signRequest->setFileId(1);
		$signRequest->setMetadata(['existing' => 'data']);

		$service->setSignRequest($signRequest);

		$certificateInfo = [
			'serialNumber' => '12345',
			'serialNumberHex' => 'abc123',
			'hash' => 'sha256hash',
			'subject' => [
				'CN' => 'John Doe',
				'C' => 'US',
			],
		];

		$engine = $this->createMock(SignEngineHandler::class);
		$engine->method('readCertificate')->willReturn($certificateInfo);

		self::invokePrivate($service, 'engine', [$engine]);
		self::invokePrivate($service, 'storeCertificateInfoInMetadata', [$certificateInfo]);

		$meta = $signRequest->getMetadata();
		$this->assertArrayHasKey('certificate_info', $meta);
		$this->assertSame('12345', $meta['certificate_info']['serialNumber']);
		$this->assertSame('abc123', $meta['certificate_info']['serialNumberHex']);
		$this->assertSame('sha256hash', $meta['certificate_info']['hash']);
		$this->assertArrayHasKey('subject', $meta['certificate_info']);
		$this->assertSame('John Doe', $meta['certificate_info']['subject']['CN']);
		$this->assertSame('US', $meta['certificate_info']['subject']['C']);
		$this->assertArrayHasKey('existing', $meta);
		$this->assertSame('data', $meta['existing']);
	}

	public function testStoreCertificateInfoDoesNotOverwriteExistingMetadata(): void {
		$service = $this->getService();

		$signRequest = new SignRequest();
		$signRequest->setId(10);
		$signRequest->setMetadata([
			'existing_key' => 'existing_value',
			'other_data' => 'preserved',
		]);

		$service->setSignRequest($signRequest);

		$certificateInfo = [
			'serialNumber' => '99999',
		];

		self::invokePrivate($service, 'storeCertificateInfoInMetadata', [$certificateInfo]);

		$meta = $signRequest->getMetadata();
		$this->assertArrayHasKey('existing_key', $meta);
		$this->assertSame('existing_value', $meta['existing_key']);
		$this->assertArrayHasKey('other_data', $meta);
	}

	public function testBuildSignRequestsMapGroupsByFileId(): void {
		$service = $this->getService();

		$child1 = new File();
		$child1->setId(10);

		$child2 = new File();
		$child2->setId(20);

		$signRequest1a = new SignRequest();
		$signRequest1a->setId(1);
		$signRequest1a->setFileId(10);

		$signRequest1b = new SignRequest();
		$signRequest1b->setId(2);
		$signRequest1b->setFileId(10);

		$signRequest2 = new SignRequest();
		$signRequest2->setId(3);
		$signRequest2->setFileId(20);

		$this->signRequestMapper->expects($this->atLeast(2))->method('getByFileId')
			->willReturnMap([
				[10, [$signRequest1a, $signRequest1b]],
				[20, [$signRequest2]],
			]);

		$result = self::invokePrivate($service, 'buildSignRequestsMap', [[$child1, $child2]]);

		$this->assertCount(2, $result);
		$this->assertArrayHasKey(10, $result);
		$this->assertArrayHasKey(20, $result);
		$this->assertCount(2, $result[10]);
		$this->assertCount(1, $result[20]);

		$this->assertCount(2, $result);
		$this->assertArrayHasKey(10, $result);
		$this->assertArrayHasKey(20, $result);
		$this->assertCount(2, $result[10]);
		$this->assertCount(1, $result[20]);
	}

	public function testHandleSignedEnvelopeSignRequestUpdatesStatusAndReleases(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');

		$envelopeSignRequest = new SignRequest();
		$envelopeSignRequest->setId(10);
		$envelopeSignRequest->setFileId(1);
		$envelopeSignRequest->setSigningOrder(1);

		$signedDate = new \DateTime('2026-01-15 10:00:00');

		$signedDocumentRequest = new SignRequest();
		$signedDocumentRequest->setId(11);
		$signedDocumentRequest->setSigned($signedDate);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(1, 10)
			->willReturn([$signedDocumentRequest]);

		$this->signRequestMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (SignRequest $sr) use ($signedDate): bool {
				$this->assertEquals($signedDate, $sr->getSigned());
				$this->assertSame(\OCA\Libresign\Enum\SignRequestStatus::SIGNED, $sr->getStatusEnum());
				return true;
			}));

		$this->sequentialSigningService->expects($this->once())
			->method('setFile')
			->with($envelope)
			->willReturnSelf();

		$this->sequentialSigningService->expects($this->once())
			->method('releaseNextOrder')
			->with(1, 1);

		self::invokePrivate($service, 'handleSignedEnvelopeSignRequest', [$envelope, $envelopeSignRequest, $signedDate, FileStatus::PARTIAL_SIGNED->value]);
	}

	/**
	 * Regression #9739: the envelope request is complete only once the signer
	 * signed every document. Observers never sign, so they do not count.
	 */
	#[DataProvider('envelopeDocumentRequestsOfTheSigner')]
	public function testHandleSignedEnvelopeSignRequestWaitsForEveryDocument(array $documentRequests, bool $expectedComplete): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelopeSignRequest = new SignRequest();
		$envelopeSignRequest->setId(10);
		$envelopeSignRequest->setFileId(1);
		$envelopeSignRequest->setSigningOrder(1);

		$requests = [];
		foreach ($documentRequests as $index => [$role, $signed]) {
			$request = new SignRequest();
			$request->setId(20 + $index);
			$request->setParticipantRoleEnum($role);
			if ($signed) {
				$request->setSigned(new \DateTime('2026-01-15 10:00:00'));
			}
			$requests[] = $request;
		}
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->with(1, 10)->willReturn($requests);

		$this->signRequestMapper->expects($expectedComplete ? $this->once() : $this->never())->method('update');
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->sequentialSigningService->expects($expectedComplete ? $this->once() : $this->never())->method('releaseNextOrder');

		self::invokePrivate($service, 'handleSignedEnvelopeSignRequest', [$envelope, $envelopeSignRequest, null]);

		$this->assertSame($expectedComplete, $envelopeSignRequest->getSigned() !== null);
	}

	public static function envelopeDocumentRequestsOfTheSigner(): array {
		return [
			'every document signed' => [[[ParticipantRole::SIGNER, true], [ParticipantRole::SIGNER, true]], true],
			'one document still unsigned' => [[[ParticipantRole::SIGNER, true], [ParticipantRole::SIGNER, false]], false],
			'no document signed' => [[[ParticipantRole::SIGNER, false], [ParticipantRole::SIGNER, false]], false],
			'an observer entry does not block completion' => [[[ParticipantRole::SIGNER, true], [ParticipantRole::OBSERVER, false]], true],
		];
	}

	public function testHandleSignedEnvelopeSignRequestSkipsWhenNoSignRequest(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);

		$this->signRequestMapper->expects($this->never())
			->method('update');

		self::invokePrivate($service, 'handleSignedEnvelopeSignRequest', [$envelope, null, null, FileStatus::DRAFT->value]);
	}

	public function testUpdateEnvelopeMetadataAddsTimestamp(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setMetadata(['existing' => 'value']);

		self::invokePrivate($service, 'updateEnvelopeMetadata', [$envelope]);

		$meta = $envelope->getMetadata();
		$this->assertArrayHasKey('existing', $meta);
		$this->assertNotEmpty($meta['status_changed_at']);

		// Validate ISO 8601 format
		$timestamp = \DateTime::createFromFormat(\DateTimeInterface::ATOM, $meta['status_changed_at']);
		$this->assertNotFalse($timestamp);
	}

	public static function verifyFileExistsProvider(): array {
		return [
			'accessible file' => ['user1', 123, true, 'file'],
			'node is folder' => ['user1', 123, false, 'folder'],
			'user exception' => ['user1', 123, false, 'exception'],
			'null uid' => [null, 123, false, 'skip'],
			'zero node id' => ['user1', 0, false, 'skip'],
		];
	}

	#[DataProvider('verifyFileExistsProvider')]
	public function testVerifyFileExists(?string $uid, int $nodeId, bool $expected, string $scenario): void {
		$service = $this->getService();

		if ($scenario === 'exception') {
			$this->folderService->method('getReadableNodeById')
				->willThrowException(new UserNotFoundException());
		} elseif ($scenario === 'file') {
			$this->folderService->method('getReadableNodeById')
				->willReturn($this->createStub(\OCP\Files\File::class));
		} elseif ($scenario === 'folder') {
			$this->folderService->method('getReadableNodeById')
				->willReturn($this->createStub(\OCP\Files\Folder::class));
		}

		$result = self::invokePrivate($service, 'verifyFileExists', [$uid, $nodeId]);

		$this->assertSame($expected, $result);
	}

	public static function cleanupUnsignedSignedFileProvider(): array {
		return [
			'delete success' => [true, null],
			'delete with error' => [true, new \Exception('Delete failed')],
			'no file' => [false, null],
		];
	}

	public function testWorkerResolvesGuestImagesFromCapturedBrowserStorage(): void {
		$this->folderService->method('getFileByNodeId')->willThrowException(new \OCP\Files\NotFoundException());
		$image = $this->createMock(\OCP\Files\File::class);
		$image->method('getId')->willReturn(42);
		$image->method('getContent')->willReturn('drawn-signature');
		$this->signerElementsService->method('canCreateSignature')->willReturn(true);
		$this->signerElementsService->expects($this->once())->method('getElementsFromSession')
			->with('browser-request-storage')->willReturn([$image]);
		$temporaryPath = tempnam(sys_get_temp_dir(), 'ls-image-');
		$this->tempManager->method('getTemporaryFile')->willReturn($temporaryPath);
		$fileElement = new \OCA\Libresign\Db\FileElement();
		$fileElement->setId(5);
		$this->fileElementMapper->method('getByFileIdAndSignRequestId')->willReturn([$fileElement]);
		$service = $this->getService();
		$service->setSignRequest($this->createSignRequestMock(['getId' => 171, 'getFileId' => 7]));
		$service->setSignatureSessionId('browser-request-storage');

		try {
			$service->setVisibleElements([['documentElementId' => 5, 'profileNodeId' => 42]]);

			$this->assertStringEqualsFile($service->getVisibleElements()[5]->getTempFile(), 'drawn-signature');
			$this->assertSame('browser-request-storage', $service->getJobArgumentsWithoutCredentials()['signatureSessionId']);
		} finally {
			unlink($temporaryPath);
		}
	}

	public function testCreateSignedFileRunsAsOwnerAndRestoresSession(): void {
		$service = $this->getService();

		$currentUser = $this->createMock(\OCP\IUser::class);
		$currentUser->method('getUID')->willReturn('signer1');

		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('admin');

		$originalFile = $this->createMock(\OCP\Files\File::class);
		$originalFile->method('getExtension')->willReturn('pdf');
		$originalFile->method('getPath')->willReturn('/admin/files/LibreSign/Document.pdf');
		$originalFile->method('getOwner')->willReturn($owner);

		$libreSignFile = new File();
		$libreSignFile->setId(61);
		$service->setLibreSignFile($libreSignFile);

		$createdFile = $this->createStub(\OCP\Files\File::class);
		$parentFolder = $this->createMock(\OCP\Files\Folder::class);
		$parentFolder->expects($this->once())
			->method('newFile')
			->with('Document.signed_61.pdf', 'signed-content')
			->willReturn($createdFile);

		$originalFile->expects($this->once())
			->method('getParent')
			->willReturn($parentFolder);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($currentUser);
		$this->userSession->expects($this->exactly(2))
			->method('setVolatileActiveUser')
			->with($this->callback(static function (?\OCP\IUser $user) use ($owner, $currentUser): bool {
				static $calls = 0;
				$calls++;

				return match ($calls) {
					1 => $user === $owner,
					2 => $user === $currentUser,
					default => false,
				};
			}));

		$result = self::invokePrivate($service, 'createSignedFile', [$originalFile, 'signed-content']);

		$this->assertSame($createdFile, $result);
	}

	public function testSignSequentiallyRunsEngineSignAsOwnerAndRestoresSession(): void {
		$service = $this->getService([
			'validateDocMdpAllowsSignatures',
			'getEngine',
			'computeHash',
			'updateSignRequest',
			'updateLibreSignFile',
			'dispatchSignedEvent',
		]);

		$currentUser = $this->createMock(\OCP\IUser::class);
		$currentUser->method('getUID')->willReturn('signer1');

		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('admin');

		$fileToSign = $this->createMock(\OCP\Files\File::class);
		$fileToSign->method('getOwner')->willReturn($owner);

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getId')->willReturn(77);

		$engine = $this->createMock(SignEngineHandler::class);
		$engine->expects($this->once())
			->method('sign')
			->willReturn($signedFile);
		$engine->expects($this->once())
			->method('getLastSignedDate')
			->willReturn(new DateTime('2026-04-02T03:11:54+00:00'));

		$libreSignFile = new File();
		$libreSignFile->setId(61);
		$libreSignFile->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$signRequest = new SignRequest();
		$signRequest->setId(62);

		$service->setLibreSignFile($libreSignFile);
		$service->setSignRequest($signRequest);

		$service->expects($this->once())
			->method('validateDocMdpAllowsSignatures');
		$service->expects($this->exactly(2))
			->method('getEngine')
			->willReturnCallback(function () use ($service, $fileToSign, $engine): \PHPUnit\Framework\MockObject\MockObject {
				$fileToSignProperty = new \ReflectionProperty(SignFileService::class, 'fileToSign');
				$fileToSignProperty->setValue($service, $fileToSign);
				return $engine;
			});
		$service->expects($this->once())
			->method('computeHash')
			->with($signedFile)
			->willReturn('hash');
		$service->expects($this->once())
			->method('updateSignRequest')
			->with('hash');
		$service->expects($this->once())
			->method('updateLibreSignFile')
			->with($libreSignFile, 77, 'hash');
		$service->expects($this->once())
			->method('dispatchSignedEvent');

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($currentUser);
		$this->userSession->expects($this->exactly(2))
			->method('setVolatileActiveUser')
			->with($this->callback(static function (?\OCP\IUser $user) use ($owner, $currentUser): bool {
				static $calls = 0;
				$calls++;

				return match ($calls) {
					1 => $user === $owner,
					2 => $user === $currentUser,
					default => false,
				};
			}));

		$result = self::invokePrivate($service, 'signSequentially', [[[
			'file' => $libreSignFile,
			'signRequest' => $signRequest,
		]]]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	#[DataProvider('cleanupUnsignedSignedFileProvider')]
	public function testCleanupUnsignedSignedFile(bool $hasFile, ?\Exception $deleteException): void {
		$service = $this->getService();

		if ($hasFile) {
			$mockFile = $this->createMock(\OCP\Files\File::class);

			if ($deleteException instanceof \Exception) {
				$mockFile->method('delete')
					->willThrowException($deleteException);
			} else {
				$mockFile->expects($this->once())
					->method('delete');
			}

			self::invokePrivate($service, 'createdSignedFile', [$mockFile]);
		}

		self::invokePrivate($service, 'cleanupUnsignedSignedFile');

		$this->assertNull(self::invokePrivate($service, 'createdSignedFile'));
	}

	#[DataProvider('provideFolderServiceContexts')]
	public function testGetNextcloudFilesRestoresFolderServiceUserId(?string $initialUserId, bool $lookupFails): void {
		$fileData = new File();
		$fileData->setNodeId(42);
		$fileData->setUuid('file-uuid');

		$this->fileMapper->method('getStorageUserIdByUuid')->with('file-uuid')->willReturn('owner');
		$userId = $initialUserId;
		$this->folderService->method('getUserId')->willReturnCallback(function () use (&$userId): ?string {
			return $userId;
		});
		$this->folderService->method('setUserId')
			->willReturnCallback(function (?string $newUserId) use (&$userId): void {
				$userId = $newUserId;
			});

		$file = $this->createMock(\OCP\Files\File::class);
		$failure = new NotFoundException('File not found');
		$this->folderService->expects($this->once())
			->method('getFileByNodeId')->with(42)
			->willReturnCallback(function () use (&$userId, $file, $failure, $lookupFails): \OCP\Files\File {
				$this->assertSame('owner', $userId);
				if ($lookupFails) {
					throw $failure;
				}
				return $file;
			});

		try {
			$this->assertSame([$file], $this->getService()->getNextcloudFiles($fileData));
			$this->assertFalse($lookupFails, 'The lookup exception must propagate');
		} catch (NotFoundException $exception) {
			$this->assertTrue($lookupFails);
			$this->assertSame($failure, $exception);
		} finally {
			$this->assertSame($initialUserId, $userId);
		}
	}

	public static function provideFolderServiceContexts(): array {
		return [
			'authenticated signer' => ['signer', false],
			'guest signer' => [null, false],
			'guest lookup throws' => [null, true],
		];
	}

	/**
	 * Regression #9739: when one document of the envelope cannot be signed,
	 * the signer must get the error, keep a pending envelope request so they
	 * can retry, and the next signing order must not be released.
	 */
	public static function envelopeDocumentFailureCases(): array {
		return [
			'the first document fails' => [0],
			'the last document fails' => [1],
		];
	}

	private function prepareTwoDocumentEnvelope(): array {
		$service = $this->getService([
			'getEngine',
			'validateDocMdpAllowsSignatures',
			'setNewStatusIfNecessary',
			'dispatchSignedEvent',
		]);

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$envelopeRequest = new SignRequest();
		$envelopeRequest->setId(10);
		$envelopeRequest->setUuid('envelope-request');
		$envelopeRequest->setFileId(1);
		$envelopeRequest->setSigningOrder(1);

		$firstFile = new File();
		$firstFile->setId(2);
		$firstFile->setParentFileId(1);
		$firstFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$firstRequest = new SignRequest();
		$firstRequest->setId(20);
		$firstRequest->setFileId(2);
		$firstRequest->setSigningOrder(3);

		$secondFile = new File();
		$secondFile->setId(3);
		$secondFile->setParentFileId(1);
		$secondFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$secondRequest = new SignRequest();
		$secondRequest->setId(30);
		$secondRequest->setFileId(3);
		$secondRequest->setSigningOrder(4);

		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$firstFile, $secondFile]);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(1, 10)->willReturn([$firstRequest, $secondRequest]);
		// Each document also has a pending request for the next signer.
		$this->signRequestMapper->method('getByFileId')->willReturnMap([
			[2, [$firstRequest, new SignRequest()]],
			[3, [$secondRequest, new SignRequest()]],
		]);
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback([new EnvelopeStatusDeterminer(), 'determineStatus']);
		$this->fileMapper->method('update')->willReturnArgument(0);
		$this->fileStatusService->method('update')->willReturnArgument(0);

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getContent')->willReturn('signed content');
		$signedFile->method('getId')->willReturn(103);
		$failure = new LibresignException('Could not fetch RFC3161 timestamp response from TSA endpoint.');
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('getLastSignedDate')->willReturn(new DateTime('2026-01-01T11:00:00Z'));
		$service->method('getEngine')->willReturn($engine);

		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$service->setLibreSignFile($envelope)->setSignRequest($envelopeRequest)->setCurrentUser(null);
		return [$service, $envelope, $envelopeRequest, $firstRequest, $secondRequest, $engine, $signedFile, $failure];
	}

	#[DataProvider('envelopeDocumentFailureCases')]
	public function testEnvelopeDocumentFailureIsReportedAndKeepsTheEnvelopePending(int $failingIndex): void {
		[$service, $envelope, $envelopeRequest, $firstRequest, $secondRequest, $engine, $signedFile, $failure] = $this->prepareTwoDocumentEnvelope();
		$engine->expects($this->exactly(3))->method('sign')->willReturnOnConsecutiveCalls(...($failingIndex === 0
			? [$this->throwException($failure), $signedFile, $signedFile]
			: [$signedFile, $this->throwException($failure), $signedFile]));
		$updatedRequestIds = [];
		$this->signRequestMapper->method('update')
			->willReturnCallback(function (SignRequest $request) use (&$updatedRequestIds): SignRequest {
				$updatedRequestIds[] = $request->getId();
				return $request;
			});
		$released = [];
		$this->sequentialSigningService->method('releaseNextOrder')
			->willReturnCallback(function (int $fileId, int $completedOrder) use (&$released): void {
				$released[] = [$fileId, $completedOrder];
			});

		try {
			$service->sign();
			$this->fail('The failed document must be reported to the signer.');
		} catch (LibresignException $e) {
			$this->assertSame($failure, $e);
		}

		// The other document is still signed, whichever one fails.
		[$signed, $failed] = $failingIndex === 0 ? [$secondRequest, $firstRequest] : [$firstRequest, $secondRequest];
		$this->assertSame([$signed->getId()], $updatedRequestIds);
		// The signed document releases the order after its own; the envelope does not.
		$this->assertSame([[$signed->getFileId(), $signed->getSigningOrder()]], $released);
		$this->assertNotNull($signed->getSigned());
		$this->assertNull($failed->getSigned());
		$this->assertNull($envelopeRequest->getSigned());
		$this->assertNotSame(SignRequestStatus::SIGNED, $envelopeRequest->getStatusEnum());

		$service->setLibreSignFile($envelope)->setSignRequest($envelopeRequest)->sign();
		$this->assertSame([$signed->getId(), $failed->getId(), 10], $updatedRequestIds);
		$this->assertNotNull($envelopeRequest->getSigned());
	}

	public function testEnvelopeRetrySignsOnlyPendingChildForCurrentSigner(): void {
		$service = $this->getService([
			'getEngine',
			'validateDocMdpAllowsSignatures',
			'setNewStatusIfNecessary',
			'dispatchSignedEvent',
		]);

		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$envelopeRequest = new SignRequest();
		$envelopeRequest->setId(10);
		$envelopeRequest->setFileId(1);

		$firstFile = new File();
		$firstFile->setId(2);
		$firstFile->setParentFileId(1);
		$firstFile->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$firstFile->setSignedNodeId(102);
		$firstFile->setSignedHash('previous-hash');
		$firstRequest = new SignRequest();
		$firstRequest->setId(20);
		$firstRequest->setFileId(2);
		$previousDate = new DateTime('2026-01-01T10:00:00Z');
		$firstRequest->setSigned($previousDate);
		$firstRequest->setSignedHash('previous-hash');
		$firstRequest->setStatusEnum(SignRequestStatus::SIGNED);

		// The first PDF is not globally signed yet: another participant is pending.
		$otherRequest = new SignRequest();
		$otherRequest->setId(21);
		$otherRequest->setFileId(2);

		$secondFile = new File();
		$secondFile->setId(3);
		$secondFile->setParentFileId(1);
		$secondFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$secondRequest = new SignRequest();
		$secondRequest->setId(30);
		$secondRequest->setFileId(3);

		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$firstFile, $secondFile]);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(1, 10)->willReturn([$firstRequest, $secondRequest]);
		$this->signRequestMapper->expects($this->atLeast(2))->method('getByFileId')->willReturnMap([
			[2, [$firstRequest, $otherRequest]],
			[3, [$secondRequest]],
		]);
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturn(FileStatus::PARTIAL_SIGNED->value);
		$this->fileMapper->method('update')->willReturnArgument(0);

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getContent')->willReturn('new signed content');
		$signedFile->method('getId')->willReturn(103);
		$newDate = new DateTime('2026-01-01T11:00:00Z');
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->expects($this->once())->method('sign')->willReturn($signedFile);
		$engine->method('getLastSignedDate')->willReturn($newDate);
		$service->method('getEngine')->willReturn($engine);

		$updatedRequestIds = [];
		$this->signRequestMapper->expects($this->exactly(2))->method('update')
			->willReturnCallback(function (SignRequest $request) use (&$updatedRequestIds): SignRequest {
				$updatedRequestIds[] = $request->getId();
				return $request;
			});
		$this->fileStatusService->expects($this->once())->method('update')
			->with($secondFile)->willReturnArgument(0);
		$service->expects($this->once())->method('dispatchSignedEvent');

		$service->setLibreSignFile($envelope)->setSignRequest($envelopeRequest)->setCurrentUser(null)->sign();

		$this->assertSame([30, 10], $updatedRequestIds);
		$this->assertSame($previousDate, $firstRequest->getSigned());
		$this->assertSame('previous-hash', $firstRequest->getSignedHash());
		$this->assertSame('previous-hash', $firstFile->getSignedHash());
		$this->assertSame(102, $firstFile->getSignedNodeId());
		$this->assertNull($otherRequest->getSigned());
		$this->assertSame($newDate, $secondRequest->getSigned());
		$this->assertSame(SignRequestStatus::SIGNED, $secondRequest->getStatusEnum());
		$this->assertSame(hash('sha256', 'new signed content'), $secondRequest->getSignedHash());
		$this->assertSame($secondRequest->getSignedHash(), $secondFile->getSignedHash());
		$this->assertSame(103, $secondFile->getSignedNodeId());
	}
}
