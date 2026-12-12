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
use OCA\Libresign\Helper\JavaHelper;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\CertificateValidityPolicy;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\FolderService;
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
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionPolicyService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\SignFileService;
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
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ICredentialsManager;
use OCP\Security\ISecureRandom;
use OCP\User\Exceptions\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class SignFileServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IL10N&MockObject $l10n;
	private FooterHandler&MockObject $footerHandler;
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private \OCA\Libresign\Db\NotificationDeliveryMapper&MockObject $notificationDeliveries;
	private IdDocsMapper&MockObject $idDocsMapper;
	private FolderService&MockObject $folderService;
	private LoggerInterface&MockObject $logger;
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
	private \OCA\Libresign\Service\Crl\CrlService&MockObject $crlService;
	private ISecureRandom&MockObject $secureRandom;
	private IURLGenerator&MockObject $urlGenerator;
	private IdentifyMethodMapper&MockObject $identifyMethodMapper;
	private ITempManager|MockObject $tempManager;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private ITimeFactory&MockObject $timeFactory;
	private JavaHelper&MockObject $javaHelper;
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
	private StatusService&MockObject $statusService;
	private IDBConnection&MockObject $db;
	private \OCP\Lock\ILockingProvider&MockObject $lockingProvider;
	private EnvelopeStatusDeterminer&MockObject $envelopeStatusDeterminer;
	private TsaValidationService&MockObject $tsaValidationService;
	private CertificateValidityPolicy $certificateValidityPolicy;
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

	public function setUp(): void {
		$this->approvalGuard = $this->createMock(\OCA\Libresign\Service\IdDoc\IdDocApprovalGuard::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->db = $this->createMock(IDBConnection::class);
		$this->lockingProvider = $this->createMock(\OCP\Lock\ILockingProvider::class);
		$this->lockingProvider->method('isLocked')->willReturn(true);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->notificationDeliveries = $this->createMock(\OCA\Libresign\Db\NotificationDeliveryMapper::class);
		$this->idDocsMapper = $this->createMock(IdDocsMapper::class);
		$this->footerHandler = $this->createMock(FooterHandler::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->folderService->method('replacePreparedSignature')->willReturnCallback(function (\OCP\Files\File $file, string $content, string $inputHash): void {
			$this->assertSame($inputHash, hash('sha256', $file->getContent()));
			$file->putContent($content);
		});
		$this->logger = $this->createMock(LoggerInterface::class);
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
		$this->crlService = $this->createMock(\OCA\Libresign\Service\Crl\CrlService::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->secureRandom->method('generate')->willReturn('temporary-password');
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator
			->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $params): string => 'https://example.test/' . $route . '/' . ($params['uuid'] ?? ''));
		$this->identifyMethodMapper = $this->createMock(IdentifyMethodMapper::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->javaHelper = $this->createMock(JavaHelper::class);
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
		$this->statusService = $this->createMock(StatusService::class);
		$this->envelopeStatusDeterminer = $this->createMock(EnvelopeStatusDeterminer::class);
		$this->tsaValidationService = $this->createMock(TsaValidationService::class);
		$this->certificateValidityPolicy = new CertificateValidityPolicy();
		$this->pfxProvider = new PfxProvider(
			$this->certificateValidityPolicy,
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
			->willReturnCallback(function ($value) use (&$expiryCalls, $engine) {
				$expiryCalls[] = $value;
				return $engine;
			});

		$engine->expects($this->once())
			->method('generateCertificate')
			->with(
				$this->callback(fn (array $user): bool => $user['host'] === 'user@example.com'
						&& $user['uid'] === 'user@example.com'
						&& $user['name'] === 'User Example'),
				$this->isType('string'),
				'User Example',
			)
			->willReturn('cert');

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

		$signRequestB = new SignRequest();
		$signRequestB->setId(200);
		$signRequestB->setUuid('uuid-b');

		$this->folderService->method('getReadableNodeById')
			->with('user1', 20)
			->willReturn($this->createMock(\OCP\Files\File::class));

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SignSingleFileJob::class,
				$this->callback(fn (array $args): bool => $args['fileId'] === 2
						&& $args['signRequestId'] === 200
						&& $args['signRequestUuid'] === 'uuid-b')
			);

		$enqueued = $service->enqueueParallelSigningJobs([
			['file' => $signedFile, 'signRequest' => $signRequestA],
			['file' => $validFile, 'signRequest' => $signRequestB],
		]);

		$this->assertSame(1, $enqueued);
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
			->willReturn($this->createMock(\OCP\Files\File::class));

		$this->credentialsManager->expects($this->once())
			->method('store')
			->with(
				'',
				$this->stringContains('libresign_sign_'),
				$this->callback(fn (array $payload): bool => $payload['signWithoutPassword'] === true
						&& isset($payload['expires']))
			);

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SignSingleFileJob::class,
				$this->callback(fn (array $args): bool => isset($args['credentialsId']))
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
			$this->createMock(IdentifyMethodMapper::class),
			$this->createMock(IRootFolder::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(SessionService::class),
			$this->createMock(FileElementMapper::class),
			$this->createMock(IUserSession::class),
			$this->createMock(LoggerInterface::class),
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
		if ($methods) {
			return $this->getMockBuilder(SignFileService::class)
				->setConstructorArgs([
					$this->l10n,
					$this->fileMapper,
					$this->signRequestMapper,
					$this->idDocsMapper,
					$this->footerHandler,
					$this->folderService,
					$this->logger,
					$this->appConfig,
					$this->identityDocumentValidator,
					$this->signingRequestValidator,
					$this->signerValidator,
					$this->signerElementsService,
					$this->userSession,
					$this->dateTimeZone,
					$this->fileElementMapper,
					$this->userElementMapper,
					$this->eventDispatcher,
					$this->secureRandom,
					$this->urlGenerator,
					$this->identifyMethodMapper,
					$this->tempManager,
					$this->signingCoordinatorService,
					$this->identifyMethodService,
					$this->timeFactory,
					$this->signEngineFactory,
					$this->signedEventFactory,
					$this->pdf,
					$this->docMdpHandler,
					$this->pdfSignatureDetectionService,
					$this->sequentialSigningService,
					$this->fileStatusService,
					$this->statusService,
					$this->jobList,
					$this->credentialsManager,
					$this->envelopeStatusDeterminer,
					$this->crlService,
					$this->tsaValidationService,
					$this->pfxProvider,
					$this->subjectAlternativeNameService,
					$this->signRequestService,
					$this->policyService,
					new TemporarySignatureImageService($this->tempManager, $this->l10n),
					$this->notificationDeliveries,
					new SigningWorkflowStatusResolver($this->idDocsMapper, $this->signatureRejectionPolicyService),
					$this->db,
					$this->lockingProvider,
					$this->webhooks,
					$this->approvalGuard,
				])
				->onlyMethods($methods)
				->getMock();
		}
		return new SignFileService(
			$this->l10n,
			$this->fileMapper,
			$this->signRequestMapper,
			$this->idDocsMapper,
			$this->footerHandler,
			$this->folderService,
			$this->logger,
			$this->appConfig,
			$this->identityDocumentValidator,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->signerElementsService,
			$this->userSession,
			$this->dateTimeZone,
			$this->fileElementMapper,
			$this->userElementMapper,
			$this->eventDispatcher,
			$this->secureRandom,
			$this->urlGenerator,
			$this->identifyMethodMapper,
			$this->tempManager,
			$this->signingCoordinatorService,
			$this->identifyMethodService,
			$this->timeFactory,
			$this->signEngineFactory,
			$this->signedEventFactory,
			$this->pdf,
			$this->docMdpHandler,
			$this->pdfSignatureDetectionService,
			$this->sequentialSigningService,
			$this->fileStatusService,
			$this->statusService,
			$this->jobList,
			$this->credentialsManager,
			$this->envelopeStatusDeterminer,
			$this->crlService,
			$this->tsaValidationService,
			$this->pfxProvider,
			$this->subjectAlternativeNameService,
			$this->signRequestService,
			$this->policyService,
			new TemporarySignatureImageService($this->tempManager, $this->l10n),
			$this->notificationDeliveries,
			new SigningWorkflowStatusResolver($this->idDocsMapper, $this->signatureRejectionPolicyService),
			$this->db,
			$this->lockingProvider,
			$this->webhooks,
			$this->approvalGuard,
		);
	}

	public function testCanDeleteRequestSignatureWhenDocumentAlreadySigned():void {
		$file = $this->createMock(\OCA\Libresign\Db\File::class);
		$file->method('__call')->with($this->equalTo('getId'))->willReturn(1);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$signRequest = $this->createMock(\OCA\Libresign\Db\SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method)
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
		$file->method('__call')->with($this->equalTo('getId'))->willReturn(1);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$signRequest = $this->createMock(\OCA\Libresign\Db\SignRequest::class);
		$signRequest
			->method('__call')
			->willReturnCallback(fn (string $method)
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
					return 1;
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
		$this->assertEquals(2, $totalCalls, 'setSignedHash should be called twice');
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
		$signRequest->method('__call')->willReturnCallback(fn ($method, $args) => match ($method) {
			'getId' => 44,
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});
		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback(function ($method) {
			if ($method === 'getDocmdpLevelEnum') {
				return \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
			} elseif ($method === 'isEnvelope') {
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
		$signRequest->method('__call')->willReturnCallback(fn ($method, $args) => match ($method) {
			'getFileId' => 1,
			'getSigningOrder' => 1,
			default => null,
		});
		$libreSignFile = $this->createMock(\OCA\Libresign\Db\File::class);
		$libreSignFile->method('__call')->willReturnCallback(function ($method) {
			if ($method === 'getDocmdpLevelEnum') {
				return \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
			} elseif ($method === 'isEnvelope') {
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
		$signer->setSigned(new DateTime('2026-11-09T11:00:00Z'));
		$signer->setSignedHash('signed-content-hash');

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$signedFile->method('getId')->willReturn(123);
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('sign')->willReturn($signedFile);
		$engine->method('getInputFile')->willReturn($signedFile);
		$service->method('getEngine')->willReturn($engine);
		$service->method('computeHash')->willReturn('signed-content-hash');
		$this->fileMapper->method('getById')->willReturn($file);
		$this->signedEventFactory->method('make')->willReturn($this->createMock(SignedEvent::class));

		$this->webhooks->expects($this->once())->method('signerSigned')->with($file, $signer);
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(
			static function ($event): void {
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

		$this->fileMapper->method('getByIdForUpdate')->with(77)->willReturnCallback(fn () => clone $envelope);
		$parentRequest = new SignRequest();
		$parentRequest->setId(101);
		$parentRequest->setFileId(77);
		$parentRequest->setSigned($signRequest->getSigned());
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(77)->willReturnCallback(fn () => [clone $parentRequest]);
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
			->method('updateWithoutCache')
			->with($this->callback(fn (SignRequest $request): bool => $request->getSigned() === $signRequest->getSigned() && $request->getStatusEnum() === SignRequestStatus::SIGNED));

		$this->fileMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (File $updated) {
				$metadata = $updated->getMetadata();
				$this->assertIsArray($metadata);
				$this->assertArrayHasKey('status_changed_at', $metadata);
				return true;
			}));

		$this->invokePrivate(
			$service
				->setLibreSignFile($envelope)
				->setSignRequest($parentRequest),
			'updateEnvelopeStatus',
			[$envelope, $parentRequest, new DateTime()]
		);

		$this->assertEquals(FileStatusEnum::SIGNED->value, $envelope->getStatus());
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

		$mockFile = $this->createMock(\OCP\Files\File::class);
		$this->folderService->method('getReadableNodeById')->willReturn($mockFile);

		$capturedCredentials = [];
		$this->credentialsManager->expects($this->exactly(2))
			->method('store')
			->willReturnCallback(function (string $uid, string $credentialsId, array $data) use (&$capturedCredentials) {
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
				$this->callback(function (array $args) use (&$capturedCredentials, &$callIndex, $signRequestA, $signRequestB, $fileA, $fileB) {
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

		$signRequestCallback = (fn ($method, $args) => match ($method) {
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

		$this->assertEquals($finalStatus, $libreSignFile->getStatus());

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
		$expectedEngine = $this->createMock($instanceOf);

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
		$libreSignFile->method('__call')->willReturnCallback(fn ($method) => match ($method) {
			'isEnvelope' => false,
			'getDocmdpLevelEnum' => \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED,
			default => null,
		});

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn ($method) => match ($method) {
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
		if ($envelope !== null) {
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
		$signedFile = $this->createMock(\OCP\Files\File::class);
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
		if ($envelope !== null) {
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
			$this->createMock(CertificateEngineFactory::class),
			$this->l10n,
			$this->footerHandler,
			$this->createMock(LoggerInterface::class),
			$this->createMock(CaIdentifierService::class),
			$this->createMock(DocMdpHandler::class),
			$this->createMock(CrlService::class),
			$this->createMock(PdfSignatureValidationService::class),
		);

		$service = $this->getService(['getFileToSign', 'readCertificate']);
		$service->method('getFileToSign')->willReturn($this->createMock(\OCP\Files\File::class));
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
			->willReturnCallback(fn (string $method)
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
			->willReturnCallback(fn (string $method)
				=> match ($method) {
					'getId' => 171,
					'getMetadata' => $metadata,
				}
			);
		$service->setSignRequest($signRequest);
		$actual = $this->invokePrivate($service, 'getSignatureParams');
		if (empty($expected)) {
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
		$signRequest->method('__call')->willReturnCallback(fn (string $method) => match ($method) {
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
			->willReturnCallback(fn (string $method)
				=> match ($method) {
					'getFileId' => 171,
					'getId' => 171,
				}
			);
		$service->setSignRequest($signRequest);

		$fileElements = array_map(function ($value) {
			$fileElement = new FileElement();
			$fileElement->setId($value['id']);
			return $fileElement;
		}, $fileElements);
		$this->fileElementMapper->method('getByFileIdAndSignRequestId')->willReturn($fileElements);

		$this->signerElementsService->method('canCreateSignature')->willReturn($canCreateSignature);

		$this->userElementMapper->method('findOne')->willReturnCallback(function () use ($signatureFile) {
			if (!empty($signatureFile)) {
				$userElement = new UserElement();
				$userElement->setFileId(1);
				return $userElement;
			}
			throw new DoesNotExistException('User element not found');
		});

		$this->folderService->method('getFileByNodeId')
			->willReturnCallback(function ($id) use ($signatureFile) {
				if (isset($signatureFile[$id]) && $signatureFile[$id]['valid']) {
					$file = $this->getMockBuilder(\OCP\Files\File::class)->getMock();
					$file->method('getContent')->willReturn($signatureFile[$id]['content']);
					return $file;
				}
				throw new NotFoundException();
			});

		\bovigo\vfs\vfsStream::setup('home');
		$this->tempManager->method('getTemporaryFile')
			->willReturnCallback(function ($postFix) {
				preg_match('/.*(\d+).*/', $postFix, $matches);
				$path = 'vfs://home/_' . $matches[1] . '.png';
				return $path;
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
		$leaf = $this->createMock($typeOfNode);
		$this->folderService->method('getReadableNodeById')->willReturnCallback(function () use ($leaf, $exceptionMessage) {
			return match ($exceptionMessage) {
				'/User not found/' => throw new UserNotFoundException(),
				'/not have permission/' => throw new NotPermittedException(),
				default => $leaf,
			};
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

		$engineMock = $this->createMock(Pkcs12Handler::class);
		$service->method('getEngine')->willReturn($engineMock);

		$signRequest = $this->createMock(SignRequest::class);
		$signRequest->method('__call')->willReturnCallback(fn ($method) => match ($method) {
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
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createMinimalPdf(),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'Stored level 1, unsigned PDF - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createMinimalPdf(),
				'fileDocMdpLevel' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'shouldThrowException' => false,
			],
			'DocMDP level 0 (not certified) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(0, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 1 (no changes allowed) - SHOULD throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(1, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => true,
			],
			'DocMDP level 2 (form filling allowed) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(2, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 3 (annotations allowed) - should NOT throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(3, false),
				'fileDocMdpLevel' => DocMdpLevel::NOT_CERTIFIED,
				'shouldThrowException' => false,
			],
			'DocMDP level 1 with modifications - SHOULD throw exception' => [
				'pdfContentGenerator' => fn (self $test) => \OCA\Libresign\Tests\Fixtures\PdfGenerator::createPdfWithDocMdp(1, true),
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
			->willReturnCallback(fn (string $method)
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

	#[DataProvider('provideAuthenticatedEnvelopeRetryStates')]
	public function testAuthenticatedEnvelopeSignerUsesTheirParentRequest(bool $parentAlreadySigned): void {
		$envelope = new File();
		$envelope->setId(10);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$parentRequest = new SignRequest();
		$parentRequest->setId(101);
		$parentRequest->setFileId(10);
		$parentRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		if ($parentAlreadySigned) {
			$parentRequest->setSigned(new DateTime('2026-01-01T10:00:00Z'));
			$parentRequest->setStatusEnum(SignRequestStatus::SIGNED);
		}
		$child = new File();
		$child->setId(11);
		$child->setParentFileId(10);
		$child->setStatusEnum(FileStatus::SIGNED);
		$childRequest = new SignRequest();
		$childRequest->setId(102);
		$childRequest->setFileId(11);
		$childRequest->setSigned(new DateTime('2026-01-01T09:00:00Z'));
		$childRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('signer');
		$identify = new IdentifyMethod();
		$identify->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
		$identify->setIdentifierValue('signer');

		$this->signingRequestValidator->expects($this->once())->method('fileCanBeSigned')->with($envelope);
		$this->identityDocumentValidator->method('userCanApproveValidationDocuments')->willReturn(false);
		$this->fileMapper->method('getChildrenFiles')->with(10)->willReturn([$child]);
		$this->signRequestMapper->method('getByFileId')->willReturnMap([
			[10, [$parentRequest]],
			[11, [$childRequest]],
		]);
		$this->identifyMethodMapper->method('getIdentifyMethodsFromSignRequestId')->willReturnMap([
			[101, [$identify]],
			[102, [$identify]],
		]);
		if ($parentAlreadySigned) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('File already signed by you');
		}
		$this->assertSame($parentRequest, $this->getService()->getSignRequestToSign($envelope, null, $user));
	}

	public static function provideAuthenticatedEnvelopeRetryStates(): array {
		return [
			'signed child but parent request remains eligible' => [false],
			'completed parent cannot sign again' => [true],
		];
	}

	public function testSequentialStandalonePartialWriteDoesNotSilentlySucceed(): void {
		$file = new File();
		$file->setId(1);
		$file->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$request = new SignRequest();
		$request->setId(10);
		$request->setFileId(1);
		$request->setSigned(new DateTime());
		$service = $this->getService(['getEngine']);
		$service->expects($this->never())->method('getEngine');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unable to reconcile standalone signature publication');
		$service->setLibreSignFile($file)->setSignRequest($request)->sign();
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
			$signRequest->setFileId($fileId);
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

	#[DataProvider('provideEnvelopeFallback')]
	public function testEnvelopeContextResolvesChildFallback(bool $rootExists): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$childRequest = new SignRequest();
		$childRequest->setId(20);
		$childRequest->setFileId(2);
		$rootRequest = new SignRequest();
		$rootRequest->setId(10);
		$rootRequest->setFileId(1);
		$method = $this->createMock(IIdentifyMethod::class);
		$this->identifyMethodService->expects($this->once())->method('getIdentifiedMethod')->with(20)->willReturn($method);
		$lookup = $this->signRequestMapper->expects($this->once())->method('getByIdentifyMethodAndFileId')->with($method, 1);
		if ($rootExists) {
			$lookup->willReturn($rootRequest);
		} else {
			$lookup->willThrowException(new DoesNotExistException('No root request'));
		}
		$service = $this->getService()->setLibreSignFile($envelope)->setSignRequest($childRequest);
		$context = self::invokePrivate($service, 'getEnvelopeContext');
		$this->assertSame($envelope, $context['envelope']);
		$this->assertSame($rootExists ? $rootRequest : null, $context['envelopeSignRequest']);
	}

	public static function provideEnvelopeFallback(): array {
		return [[true], [false]];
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

		$this->signRequestMapper->method('getByFileId')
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

		$this->signRequestMapper->expects($this->once())
			->method('updateWithoutCache')
			->with($this->callback(function (SignRequest $sr) use ($signedDate) {
				$this->assertEquals($signedDate, $sr->getSigned());
				$this->assertEquals(\OCA\Libresign\Enum\SignRequestStatus::SIGNED, $sr->getStatusEnum());
				return true;
			}));

		$this->sequentialSigningService->expects($this->once())
			->method('setFile')
			->with($envelope)
			->willReturnSelf();

		$this->sequentialSigningService->expects($this->once())
			->method('activateNextOrder')
			->with(1, 1);

		self::invokePrivate($service, 'handleSignedEnvelopeSignRequest', [$envelope, $envelopeSignRequest, $signedDate]);
	}

	public function testHandleSignedEnvelopeSignRequestSkipsWhenNoSignRequest(): void {
		$service = $this->getService();

		$envelope = new File();
		$envelope->setId(1);

		$this->signRequestMapper->expects($this->never())
			->method('updateWithoutCache');

		self::invokePrivate($service, 'handleSignedEnvelopeSignRequest', [$envelope, null, null]);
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
				->willReturn($this->createMock(\OCP\Files\File::class));
		} elseif ($scenario === 'folder') {
			$this->folderService->method('getReadableNodeById')
				->willReturn($this->createMock(\OCP\Files\Folder::class));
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
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getId')->willReturn(42);
		$this->signerElementsService->expects($this->once())->method('getElementsFromSession')
			->with('browser-request-storage')->willReturn([$file]);
		$service = $this->getService();
		$service->setSignatureSessionId('browser-request-storage');

		$this->assertSame($file, self::invokePrivate($service, 'getNode', [42]));
		$this->assertSame('browser-request-storage', $service->getJobArgumentsWithoutCredentials()['signatureSessionId']);
	}

	#[DataProvider('provideSignedCopyPaths')]
	public function testCreateSignedFileRunsAsOwnerAndRestoresSession(bool $child, bool $existing, string $expectedFilename): void {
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
		if ($child) {
			$libreSignFile->setParentFileId(1);
		}
		$service->setLibreSignFile($libreSignFile);

		$createdFile = $this->createMock(\OCP\Files\File::class);
		$parentFolder = $this->createMock(\OCP\Files\Folder::class);
		$parentFolder->expects($child ? $this->once() : $this->never())
			->method('nodeExists')->with('Document.signed_61.pdf')->willReturn($existing);
		$parentFolder->expects($child && $existing ? $this->once() : $this->never())
			->method('getNonExistingName')->with('Document.signed_61.pdf')->willReturn($expectedFilename);
		$parentFolder->expects($this->once())
			->method('newFile')
			->with($expectedFilename, 'signed-content')
			->willReturn($createdFile);

		$originalFile->expects($this->once())
			->method('getParent')
			->willReturn($parentFolder);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($currentUser);
		$this->userSession->expects($this->exactly(2))
			->method('setVolatileActiveUser')
			->with($this->callback(static function ($user) use ($owner, $currentUser): bool {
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

	public static function provideSignedCopyPaths(): array {
		return [
			'standalone' => [false, false, 'Document.signed_61.pdf'],
			'new child copy' => [true, false, 'Document.signed_61.pdf'],
			'preserve edited child copy' => [true, true, 'Document.signed_61 (2).pdf'],
		];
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
		$service->method('getEngine')
			->willReturnCallback(function () use ($service, $fileToSign, $engine) {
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
			->with($this->callback(static function ($user) use ($owner, $currentUser): bool {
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

			if ($deleteException) {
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

	#[DataProvider('provideEnvelopeRetryPublicationStates')]
	public function testEnvelopeRetrySignsOnlyPendingChildForCurrentSigner(string $publication): void {
		$this->crlService->method('revokeClickToSignCertificate')->willReturn(true);
		$service = $this->getService([
			'getEngine',
			'validateDocMdpAllowsSignatures',
		]);
		$malformedReceipt = in_array($publication, ['missing-node', 'string-node', 'zero-node', 'invalid-previous-hash', 'invalid-method', 'invalid-event-flag', 'invalid-webhook-flag', 'invalid-receipt', 'null-receipt'], true);
		$rejected = $malformedReceipt || in_array($publication, ['corrupt', 'untracked', 'earlier', 'reverted', 'wrong-node', 'rolled-back', 'legacy-no-node', 'legacy-corrupt', 'legacy-untracked', 'legacy-earlier', 'legacy-rolled-back'], true);
		$legacy = in_array($publication, ['complete', 'legacy-no-node', 'legacy-stale-hash', 'legacy-stale-status', 'legacy-corrupt', 'legacy-superseded', 'legacy-untracked', 'legacy-earlier', 'legacy-rolled-back'], true);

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
		$firstFile->setUserId('owner');
		$previousHash = hash('sha256', 'first signed content');
		$firstFile->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		if (!in_array($publication, ['missing', 'legacy-no-node'], true)) {
			$firstFile->setSignedNodeId(102);
			$firstFile->setSignedHash($previousHash);
		} else {
			$firstFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		}
		if ($publication === 'legacy-stale-hash') {
			$firstFile->setSignedHash(hash('sha256', 'old content'));
		}
		if ($publication === 'legacy-stale-status') {
			$firstFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		}
		$firstRequest = new SignRequest();
		$firstRequest->setId(20);
		$firstRequest->setFileId(2);
		$previousDate = new DateTime('2026-01-01T10:00:00Z');
		$firstRequest->setSigned($previousDate);
		$firstRequest->setSignedHash($previousHash);
		$firstRequest->setStatusEnum(SignRequestStatus::SIGNED);
		if (!$legacy) {
			$receipt = ['node_id' => 102, 'previous_hash' => null, 'signed_without_password' => true];
			if ($publication === 'missing-node') {
				unset($receipt['node_id']);
			} elseif ($publication === 'string-node') {
				$receipt['node_id'] = '102';
			} elseif ($publication === 'zero-node') {
				$receipt['node_id'] = 0;
			} elseif ($publication === 'invalid-previous-hash') {
				$receipt['previous_hash'] = 42;
			} elseif ($publication === 'invalid-method') {
				$receipt['signed_without_password'] = 'true';
			} elseif ($publication === 'invalid-event-flag') {
				$receipt['signed_event_dispatched'] = 'true';
			} elseif ($publication === 'invalid-webhook-flag') {
				$receipt['webhook_dispatched'] = 'true';
			} elseif ($publication === 'reverted') {
				$receipt['previous_hash'] = hash('sha256', 'later signed content');
			} elseif ($publication === 'legacy-delivered') {
				$receipt['signed_event_dispatched'] = true;
			} elseif ($publication === 'webhook-delivered') {
				$receipt['webhook_dispatched'] = true;
			}
			$firstRequest->setMetadata([
				'pending_signature_publication' => match ($publication) {
					'invalid-receipt' => 'invalid',
					'null-receipt' => null,
					default => $receipt,
				},
				'certificate_info' => ['serialNumber' => 'original-serial'],
				'retained' => true,
			]);
		}

		// The first PDF is not globally signed yet: another participant is pending.
		$otherRequest = new SignRequest();
		$otherRequest->setId(21);
		$otherRequest->setFileId(2);
		$latestHash = $previousHash;
		$firstContent = 'first signed content';
		if (in_array($publication, ['superseded', 'untracked', 'earlier', 'reverted', 'rolled-back', 'legacy-superseded', 'legacy-untracked', 'legacy-earlier', 'legacy-rolled-back'], true)) {
			$firstContent = 'later signed content';
			$latestHash = hash('sha256', $firstContent);
			if (!in_array($publication, ['untracked', 'legacy-untracked'], true)) {
				$otherRequest->setSigned(new DateTime(in_array($publication, ['earlier', 'legacy-earlier'], true) ? '2026-01-01T09:30:00Z' : '2026-01-01T10:30:00Z'));
				$otherRequest->setSignedHash($latestHash);
				$otherRequest->setStatusEnum(SignRequestStatus::SIGNED);
			}
			$firstFile->setSignedHash($latestHash);
			$firstFile->setStatusEnum(FileStatus::SIGNED);
		}
		if (in_array($publication, ['rolled-back', 'legacy-rolled-back'], true)) {
			$firstContent = 'first signed content';
		}
		if ($publication === 'wrong-node') {
			$firstFile->setSignedNodeId(999);
		}
		if (in_array($publication, ['corrupt', 'legacy-corrupt'], true)) {
			$firstContent = 'unexpected bytes';
		}

		$firstNode = $this->createMock(\OCP\Files\File::class);
		$firstNode->method('getContent')->willReturn($firstContent);
		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$firstNode->method('getOwner')->willReturn($owner);
		$this->folderService->expects(($publication === 'legacy-no-node' || $malformedReceipt) ? $this->never() : $this->once())
			->method('getReadableNodeById')->with('owner', 102)->willReturn($firstNode);
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('Not an identity document'));

		$secondFile = new File();
		$secondFile->setId(3);
		$secondFile->setParentFileId(1);
		$secondFile->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$secondRequest = new SignRequest();
		$secondRequest->setId(30);
		$secondRequest->setFileId(3);

		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(fn () => [clone $envelopeRequest]);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(fn () => clone $envelope);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$firstFile, $secondFile]);
		$this->fileMapper->method('getByIdUncached')->willReturnMap([[2, $firstFile], [3, $secondFile]]);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with(1, 10)->willReturn([$firstRequest, $secondRequest]);
		$this->signRequestMapper->method('getByFileId')->willReturnMap([
			[2, [$firstRequest, $otherRequest]],
			[3, [$secondRequest]],
		]);
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturn(FileStatus::PARTIAL_SIGNED->value);
		$this->fileMapper->method('update')->willReturnArgument(0);

		$signedFile = $this->createMock(\OCP\Files\File::class);
		$bytes = 'unsigned second PDF';
		$signedFile->method('getContent')->willReturnCallback(function () use (&$bytes): string {
			return $bytes;
		});
		$signedFile->method('putContent')->willReturnCallback(function (string $content) use (&$bytes): void {
			$bytes = $content;
		});
		$signedFile->method('getId')->willReturn(103);
		$newDate = new DateTime('2026-01-01T11:00:00Z');
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('getInputFile')->willReturn($signedFile);
		$engine->expects($rejected ? $this->never() : $this->once())
			->method('prepareSignedContent')->willReturn('new signed content');
		$engine->method('getSigningDateFromContent')->willReturn($newDate);
		$service->method('getEngine')->willReturn($engine);

		$updatedRequestIds = [];
		$persistedRequests = [];
		$expectedUpdates = $rejected ? [] : ($legacy ? [30, 30, 30, 30, 10] : [20, 30, 30, 30, 30, 10]);
		$persist = function (SignRequest $request) use (&$updatedRequestIds, &$persistedRequests): SignRequest {
			$updatedRequestIds[] = $request->getId();
			$persistedRequests[$request->getId()] = clone $request;
			return $request;
		};
		$this->signRequestMapper->expects($this->exactly($rejected ? 0 : count($expectedUpdates) - 1))->method('update')->willReturnCallback($persist);
		$this->signRequestMapper->expects($rejected ? $this->never() : $this->once())->method('updateWithoutCache')->willReturnCallback($persist);
		$expectedFiles = $rejected ? [] : match ($publication) {
			'complete', 'superseded', 'legacy-superseded' => [$secondFile],
			default => [$firstFile, $secondFile],
		};
		$updatedFiles = [];
		$this->fileStatusService->expects($this->exactly(count($expectedFiles)))->method('update')
			->willReturnCallback(function (File $file, bool $propagateToParent) use (&$updatedFiles, &$persistedRequests, $secondFile): File {
				$this->assertFalse($propagateToParent);
				if ($file === $secondFile) {
					$receipt = $persistedRequests[30]->getMetadata()['pending_signature_publication'];
					$this->assertSame(['node_id' => 103, 'previous_hash' => null, 'signed_without_password' => false], $receipt);
					$this->assertSame($file->getSignedHash(), $persistedRequests[30]->getSignedHash());
				}
				$updatedFiles[] = $file;
				return $file;
			});
		$releasedFileIds = [];
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->sequentialSigningService->method('releaseNextOrder')
			->willReturnCallback(function (int $fileId, int $order) use (&$releasedFileIds, &$updatedFiles, $publication, $firstFile, $secondFile): void {
				if ($fileId === 3) {
					$this->assertContains($secondFile, $updatedFiles);
				} elseif ($fileId === 2 && !in_array($publication, ['complete', 'superseded', 'legacy-superseded'], true)) {
					$this->assertContains($firstFile, $updatedFiles);
				}
				$releasedFileIds[] = $fileId;
			});
		$this->sequentialSigningService->method('activateNextOrder')->willReturnCallback(function (int $fileId) use (&$releasedFileIds): array {
			$releasedFileIds[] = $fileId;
			return [];
		});
		$expectedLegacyIds = $rejected ? [] : (($legacy || $publication === 'legacy-delivered') ? [30] : [20, 30]);
		$expectedWebhookIds = $rejected ? [] : (($legacy || $publication === 'webhook-delivered') ? [30] : [20, 30]);
		$legacyIds = [];
		$webhookIds = [];
		$webhookFiles = [];
		$this->signedEventFactory->expects($this->exactly(count($expectedLegacyIds)))->method('make')
			->willReturnCallback(function (SignRequest $request, File $file, \OCP\Files\File $node, bool $withoutPassword, ?string $serial) use (&$legacyIds, $firstFile, $firstNode, $secondFile, $signedFile): SignedEvent {
				$legacyIds[] = $request->getId();
				$recovered = $request->getId() === 20;
				$this->assertSame($recovered ? $firstFile : $secondFile, $file);
				$this->assertSame($recovered ? $firstNode : $signedFile, $node);
				$this->assertSame($recovered, $withoutPassword);
				$this->assertSame($recovered ? 'original-serial' : null, $serial);
				return $this->createMock(SignedEvent::class);
			});
		$this->eventDispatcher->expects($this->exactly(count($expectedLegacyIds)))->method('dispatchTyped')->with($this->isInstanceOf(SignedEvent::class));
		$this->webhooks->expects($this->exactly(count($expectedWebhookIds)))->method('signerSigned')
			->willReturnCallback(function (File $file, SignRequest $request) use (&$webhookIds, &$webhookFiles): void {
				$webhookIds[] = $request->getId();
				$webhookFiles[] = $file;
			});
		$service->setLibreSignFile($envelope)->setSignRequest($envelopeRequest)->setCurrentUser(null);

		if ($rejected) {
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage($malformedReceipt ? 'Invalid pending signature publication receipt' : ($legacy ? 'Unable to reconcile legacy signature publication' : 'Unable to reconcile pending signature publication'));
			$service->sign();
			return;
		}
		$service->sign();

		$this->assertSame($expectedLegacyIds, $legacyIds);
		$this->assertSame($expectedWebhookIds, $webhookIds);
		$this->assertSame(array_map(fn (int $id): File => $id === 20 ? $firstFile : $secondFile, $expectedWebhookIds), $webhookFiles);
		$this->assertSame($expectedUpdates, $updatedRequestIds);
		$this->assertSame($expectedFiles, $updatedFiles);
		$this->assertSame([2, 3, 1], $releasedFileIds);
		$this->assertArrayNotHasKey('pending_signature_publication', $firstRequest->getMetadata() ?? []);
		$this->assertArrayNotHasKey('pending_signature_publication', $secondRequest->getMetadata() ?? []);
		if (!$legacy) {
			$this->assertTrue($firstRequest->getMetadata()['retained']);
		}
		$this->assertSame($previousDate, $firstRequest->getSigned());
		$this->assertSame($previousHash, $firstRequest->getSignedHash());
		$this->assertSame($latestHash, $firstFile->getSignedHash());
		$this->assertSame(102, $firstFile->getSignedNodeId());
		if (in_array($publication, ['superseded', 'legacy-superseded'], true)) {
			$this->assertSame(FileStatus::SIGNED, $firstFile->getStatusEnum());
			$this->assertSame($latestHash, $otherRequest->getSignedHash());
		} else {
			$this->assertSame(FileStatus::PARTIAL_SIGNED, $firstFile->getStatusEnum());
			$this->assertNull($otherRequest->getSigned());
		}
		$this->assertSame($newDate, $secondRequest->getSigned());
		$this->assertSame(SignRequestStatus::SIGNED, $secondRequest->getStatusEnum());
		$this->assertSame(hash('sha256', 'new signed content'), $secondRequest->getSignedHash());
		$this->assertSame($secondRequest->getSignedHash(), $secondFile->getSignedHash());
		$this->assertSame(103, $secondFile->getSignedNodeId());
	}

	#[DataProvider('provideInterruptedSignatureEventDispatches')]
	public function testEnvelopeRetriesInterruptedPublicationWithoutSigningAgain(string $failure): void {
		$service = $this->getService(['getEngine', 'validateDocMdpAllowsSignatures']);
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$envelopeRequest = new SignRequest();
		$envelopeRequest->setId(10);
		$envelopeRequest->setFileId(1);

		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setUserId('owner');
		$child->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$childRequest = new SignRequest();
		$childRequest->setId(20);
		$childRequest->setFileId(2);

		$files = [1 => clone $envelope, 2 => clone $child];
		$requests = [10 => clone $envelopeRequest, 20 => clone $childRequest];
		$stagedFiles = [];
		$stagedRequests = [];
		$retrying = false;
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(102);
		$bytes = 'unsigned bytes';
		$node->method('getContent')->willReturnCallback(function () use (&$bytes): string {
			return $bytes;
		});
		$node->method('putContent')->willReturnCallback(function (string $content) use (&$bytes): void {
			$bytes = $content;
		});
		$this->folderService->expects($this->once())->method('getReadableNodeById')->with('owner', 102)->willReturn($node);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(function () use (&$files): File {
			return clone $files[1];
		});
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(function () use (&$requests): array {
			return [clone $requests[10]];
		});
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('Not an identity document'));
		$this->fileMapper->method('getChildrenFiles')->with(1)
			->willReturnCallback(function () use (&$files): array {
				return [clone $files[2]];
			});
		$this->fileMapper->method('getByIdUncached')->with(2)->willReturnCallback(function () use (&$files): File {
			return clone $files[2];
		});
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->with(1, 10)
			->willReturnCallback(function () use (&$requests): array {
				return [clone $requests[20]];
			});
		$this->signRequestMapper->method('getByFileId')->with(2)
			->willReturnCallback(function () use (&$requests): array {
				return [clone $requests[20]];
			});
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturn(FileStatus::SIGNED->value);
		$this->fileStatusService->method('update')
			->willReturnCallback(function (File $file, bool $propagateToParent) use (&$files): File {
				$this->assertFalse($propagateToParent);
				$files[$file->getId()] = clone $file;
				return $file;
			});
		$this->fileStatusService->expects($failure === 'revocation' ? $this->once() : $this->never())->method('propagateStatusToParent')->with(1);
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->sequentialSigningService->expects($this->once())->method('flushActivatedSignerNotifications')
			->willReturnCallback(function () use (&$files, &$requests): void {
				$this->assertSame(FileStatus::SIGNED, $files[1]->getStatusEnum());
				$this->assertSame(SignRequestStatus::SIGNED, $requests[10]->getStatusEnum());
			});

		$this->db->method('beginTransaction')->willReturnCallback(function () use (&$stagedFiles, &$stagedRequests, &$files, &$requests): void {
			$stagedFiles = $files;
			$stagedRequests = $requests;
		});
		$this->db->expects(in_array($failure, ['parent-write', 'parent-commit'], true) ? $this->once() : $this->never())->method('rollBack')
			->willReturnCallback(function () use (&$stagedFiles, &$stagedRequests): void {
				$stagedFiles = [];
				$stagedRequests = [];
			});
		$this->db->method('commit')->willReturnCallback(function () use (&$files, &$requests, &$stagedFiles, &$stagedRequests, $failure, &$retrying): void {
			if ($failure === 'parent-commit' && !$retrying) {
				throw new \RuntimeException('injected publication failure');
			}
			$files = $stagedFiles;
			$requests = $stagedRequests;
			$stagedFiles = [];
			$stagedRequests = [];
		});
		$this->fileMapper->method('updateWithoutCache')
			->willReturnCallback(function (File $file) use (&$stagedFiles, $failure, &$retrying): File {
				if ($failure === 'parent-write' && !$retrying) {
					throw new \RuntimeException('injected publication failure');
				}
				$stagedFiles[$file->getId()] = clone $file;
				return $file;
			});
		$this->signRequestMapper->method('updateWithoutCache')
			->willReturnCallback(function (SignRequest $request) use (&$stagedRequests): SignRequest {
				$stagedRequests[$request->getId()] = clone $request;
				return $request;
			});
		$this->fileStatusService->expects($this->once())->method('invalidateCachedStatus')
			->willReturnCallback(function (File $file) use (&$files): void {
				$this->assertSame($files[1]->getStatus(), $file->getStatus());
			});

		$signedDate = new DateTime('2026-01-01T10:00:00Z');
		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('getInputFile')->willReturn($node);
		$engine->expects($this->once())->method('prepareSignedContent')->willReturn('signed bytes');
		$engine->expects($this->once())->method('readCertificate')->willReturn(['serialNumber' => 'original-serial']);
		$engine->method('getSigningDateFromContent')->willReturn($signedDate);
		$service->method('getEngine')->willReturn($engine);

		$revocationAttempts = 0;
		$this->crlService->expects($failure === 'revocation' ? $this->exactly(2) : $this->once())
			->method('revokeClickToSignCertificate')->with('original-serial')
			->willReturnCallback(function () use (&$revocationAttempts, $failure): bool {
				return ++$revocationAttempts > 1 || $failure !== 'revocation';
			});
		$this->signRequestMapper->method('update')->willReturnCallback(function (SignRequest $request) use (&$requests): SignRequest {
			$requests[$request->getId()] = clone $request;
			return $request;
		});

		$legacyAttempts = 0;
		$webhookAttempts = 0;
		$webhookPayloads = [];
		$this->signedEventFactory->expects($this->once())->method('make')
			->willReturnCallback(function (SignRequest $request, File $file, \OCP\Files\File $signedNode, bool $withoutPassword, ?string $serialNumber) use ($node, $signedDate): SignedEvent {
				$this->assertSame(20, $request->getId());
				$this->assertEquals($signedDate, $request->getSigned());
				$this->assertSame(2, $file->getId());
				$this->assertSame($node, $signedNode);
				$this->assertTrue($withoutPassword);
				$this->assertSame('original-serial', $serialNumber);
				return $this->createMock(SignedEvent::class);
			});
		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(function () use ($failure, &$legacyAttempts): void {
				$legacyAttempts++;
				if ($failure === 'legacy' && $legacyAttempts === 1) {
					throw new \RuntimeException('injected publication failure');
				}
			});
		$this->webhooks->expects($this->once())->method('signerSigned')
			->willReturnCallback(function (File $file, SignRequest $request) use ($failure, &$webhookAttempts, &$webhookPayloads): void {
				$webhookPayloads[] = [$file->getId(), $request->getId()];
				$webhookAttempts++;
				if ($failure === 'webhook' && $webhookAttempts === 1) {
					throw new \RuntimeException('injected publication failure');
				}
			});

		$service->setLibreSignFile(clone $files[1])->setSignRequest(clone $requests[10])->setCurrentUser(null)->setSignWithoutPassword(true);
		$eventFailure = in_array($failure, ['legacy', 'webhook'], true);
		if ($eventFailure) {
			$service->sign();
			$this->assertArrayNotHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $requests[20]->getMetadata());
			$this->assertSame(FileStatus::SIGNED, $files[1]->getStatusEnum());
			$this->assertNotNull($requests[10]->getSigned());
		} else {
			try {
				$service->sign();
				$this->fail('Expected interrupted publication');
			} catch (\Exception $e) {
				$this->assertSame($failure === 'revocation' ? 'Unable to revoke temporary signing certificate' : 'injected publication failure', $e->getMessage());
				$this->assertSame($failure === 'revocation', $e instanceof \OCA\Libresign\Exception\SigningDeferredException);
			}
			$this->assertSame(FileStatus::ABLE_TO_SIGN, $files[1]->getStatusEnum());
			$this->assertNull($requests[10]->getSigned());
		}
		if ($failure === 'revocation') {
			$this->assertArrayHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $requests[20]->getMetadata());
		} else {
			$this->assertArrayNotHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $requests[20]->getMetadata());
		}
		$this->assertSame(hash('sha256', 'signed bytes'), $requests[20]->getSignedHash());
		$this->assertSame(hash('sha256', 'signed bytes'), $files[2]->getSignedHash());
		$this->assertSame(102, $files[2]->getSignedNodeId());

		// Read persisted copies from a new service, not the failed service state.
		$retrying = true;
		$retry = $this->getService(['getEngine', 'validateDocMdpAllowsSignatures']);
		$retry->expects($this->never())->method('getEngine');
		if ($eventFailure) {
			$retry->setLibreSignFile(clone $files[2])->setSignRequest(clone $requests[20])->setCurrentUser(null)->setSignWithoutPassword(false);
			self::invokePrivate($retry, 'resumeChildPublication', []);
		} else {
			$retry->setLibreSignFile(clone $files[1])->setSignRequest(clone $requests[10])->setCurrentUser(null)->setSignWithoutPassword(false);
			$retry->sign();
		}

		$this->assertArrayNotHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $requests[20]->getMetadata());
		$this->assertSame($signedDate, $requests[20]->getSigned());
		$this->assertSame($signedDate, $requests[10]->getSigned());
		$this->assertSame(FileStatus::SIGNED, $files[1]->getStatusEnum());
		$this->assertSame(hash('sha256', 'signed bytes'), $requests[20]->getSignedHash());
		$this->assertSame(1, $legacyAttempts);
		$this->assertSame(1, $webhookAttempts);
		$this->assertSame([[2, 20]], $webhookPayloads);
	}

	public static function provideInterruptedSignatureEventDispatches(): array {
		return [
			'legacy listener interrupted' => ['legacy'],
			'native publisher interrupted' => ['webhook'],
			'parent file write interrupted' => ['parent-write'],
			'parent commit interrupted' => ['parent-commit'],
			'certificate revocation interrupted' => ['revocation'],
		];
	}

	public static function provideEnvelopeRetryPublicationStates(): array {
		return [
			'previous signature fully published' => ['complete'],
			'signer saved but file publication missing' => ['missing'],
			'file saved but handoff interrupted' => ['published'],
			'newer signature already published' => ['superseded'],
			'legacy event already dispatched' => ['legacy-delivered'],
			'webhook already dispatched' => ['webhook-delivered'],
			'output hash does not match a published signature' => ['corrupt'],
			'file hash has no matching signer' => ['untracked'],
			'matching signature belongs to an earlier signer' => ['earlier'],
			'output reverted to previous hash' => ['reverted'],
			'file points to a different node' => ['wrong-node'],
			'published later revision must not be downgraded' => ['rolled-back'],
			'legacy later revision must not be downgraded' => ['legacy-rolled-back'],
			'missing receipt node ID' => ['missing-node'],
			'noninteger receipt node ID' => ['string-node'],
			'zero receipt node ID' => ['zero-node'],
			'nonstring previous hash' => ['invalid-previous-hash'],
			'nonboolean original method' => ['invalid-method'],
			'nonboolean legacy dispatch flag' => ['invalid-event-flag'],
			'nonboolean webhook dispatch flag' => ['invalid-webhook-flag'],
			'receipt is not an array' => ['invalid-receipt'],
			'null receipt is invalid' => ['null-receipt'],
			'old signature has no signed node' => ['legacy-no-node'],
			'old signature has a stale published hash' => ['legacy-stale-hash'],
			'old signature has a stale file status' => ['legacy-stale-status'],
			'old signature has corrupt bytes' => ['legacy-corrupt'],
			'old signature superseded by a confirmed later signature' => ['legacy-superseded'],
			'old signature has an untracked current hash' => ['legacy-untracked'],
			'old signature has an earlier signer hash' => ['legacy-earlier'],
		];
	}
	#[DataProvider('provideSecondChildOutcomes')]
	public function testSecondChildOutcomeKeepsFirstPdfAndReportsFailure(bool $fails): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$parentRequest = new SignRequest();
		$parentRequest->setId(10);
		$parentRequest->setFileId(1);

		$first = new File();
		$first->setId(2);
		$first->setUserId('owner');
		$first->setParentFileId(1);
		$first->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$second = new File();
		$second->setId(3);
		$second->setUserId('owner');
		$second->setParentFileId(1);
		$second->setSignedNodeId(103);
		$second->setSignedHash(hash('sha256', 'earlier signer'));
		$second->setStatusEnum(FileStatus::PARTIAL_SIGNED);

		$firstRequest = new SignRequest();
		$firstRequest->setId(20);
		$firstRequest->setFileId(2);
		$secondRequest = new SignRequest();
		$secondRequest->setId(30);
		$secondRequest->setFileId(3);
		$previousRequest = new SignRequest();
		$previousRequest->setId(31);
		$previousRequest->setFileId(3);
		$previousRequest->setSigned(new DateTime('2026-01-01T09:00:00Z'));
		$previousRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$previousRequest->setSignedHash($second->getSignedHash());

		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$original = $this->createMock(\OCP\Files\File::class);
		$original->method('getOwner')->willReturn($owner);
		$original->method('getExtension')->willReturn('pdf');
		$original->method('getPath')->willReturn('/owner/files/original.pdf');
		$original->method('getContent')->willReturn('original PDF with an existing external signature');
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$original->method('getParent')->willReturn($folder);
		$firstNode = $this->createMock(\OCP\Files\File::class);
		$firstNode->method('getId')->willReturn(102);
		$firstNode->method('getOwner')->willReturn($owner);
		$firstBytes = 'unsigned first bytes';
		$firstNode->method('getContent')->willReturnCallback(function () use (&$firstBytes): string {
			return $firstBytes;
		});
		$firstNode->method('putContent')->willReturnCallback(function (string $content) use (&$firstBytes): void {
			$firstBytes = $content;
		});
		$deleted = false;
		$firstNode->method('delete')->willReturnCallback(function () use (&$deleted): void {
			$deleted = true;
		});
		$folder->expects($this->once())->method('newFile')->willReturn($firstNode);
		$secondNode = $this->createMock(\OCP\Files\File::class);
		$secondNode->method('getId')->willReturn(103);
		$secondNode->method('getOwner')->willReturn($owner);
		$secondBytes = 'earlier signer';
		$secondNode->method('getContent')->willReturnCallback(function () use (&$secondBytes): string {
			return $secondBytes;
		});
		$secondNode->method('putContent')->willReturnCallback(function (string $content) use (&$secondBytes): void {
			$secondBytes = $content;
		});
		$this->folderService->method('getReadableNodeById')->with('owner', 103)->willReturn($secondNode);
		$this->pdfSignatureDetectionService->method('hasSignatures')->willReturn(true);
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('not an ID document'));
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(fn () => [clone $parentRequest]);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(fn () => clone $envelope);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$first, $second]);
		$this->fileMapper->method('getByIdUncached')->willReturnMap([[2, $first], [3, $second]]);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->with(1, 10)->willReturn([$firstRequest, $secondRequest]);
		$this->signRequestMapper->method('getByFileId')->willReturnMap([[2,[$firstRequest]],[3,[$previousRequest,$secondRequest]]]);
		$this->fileMapper->method('update')->willReturnArgument(0);
		$this->fileMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->signRequestMapper->method('update')->willReturnArgument(0);
		$this->signRequestMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->fileStatusService->method('update')->willReturnArgument(0);
		$this->fileStatusService->expects($fails ? $this->once() : $this->never())
			->method('propagateStatusToParent')->with(1)
			->willReturnCallback(function () use ($envelope, $first, $second): void {
				$this->assertSame(FileStatus::SIGNED, $first->getStatusEnum());
				$this->assertSame(FileStatus::PARTIAL_SIGNED, $second->getStatusEnum());
				$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
			});
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback(fn ($files, $requests, $rootRequests) => (new EnvelopeStatusDeterminer())->determineStatus($files, $requests, $rootRequests));
		$firstEngine = $this->createMock(Pkcs12Handler::class);
		$firstEngine->method('getInputFile')->willReturn($firstNode);
		$firstEngine->method('prepareSignedContent')->willReturn('first signed bytes');
		$firstEngine->method('getSigningDateFromContent')->willReturn(new DateTime('2026-01-01T10:00:00Z'));
		$secondEngine = $this->createMock(Pkcs12Handler::class);
		$secondEngine->method('getInputFile')->willReturn($secondNode);
		$secondEngine->method('prepareSignedContent')->willReturnCallback(function () use ($fails): string {
			if ($fails) {
				throw new \RuntimeException('second engine failed');
			}
			return 'second signed bytes';
		});
		$secondEngine->method('getSigningDateFromContent')->willReturn(new DateTime('2026-01-01T10:01:00Z'));
		$service = $this->getService(['getEngine','validateDocMdpAllowsSignatures']);
		$selected = [];
		$service->method('getEngine')->willReturnCallback(function () use ($service, $original, $firstEngine, $secondEngine, $firstNode, $secondNode, &$selected): Pkcs12Handler {
			$file = (new \ReflectionProperty(SignFileService::class, 'libreSignFile'))->getValue($service);
			$id = $file->getId();
			if (!isset($selected[$id])) {
				// Real PDF selection creates the first copy and reuses the second node.
				$selected[$id] = self::invokePrivate($service, 'getPdfToSign', [$original]);
				$this->assertSame($id === 2 ? $firstNode : $secondNode, $selected[$id]);
			}
			return $id === 2 ? $firstEngine : $secondEngine;
		});
		$service->setLibreSignFile($envelope)->setSignRequest($parentRequest)->setCurrentUser(null);
		$reportedFailure = false;
		try {
			$service->sign();
		} catch (\RuntimeException $e) {
			$this->assertSame('second engine failed', $e->getMessage());
			$reportedFailure = true;
		}
		$this->assertSame($fails ? FileStatus::PARTIAL_SIGNED : FileStatus::SIGNED, $envelope->getStatusEnum());
		$this->assertNotNull($firstRequest->getSigned());
		$this->assertSame(102, $first->getSignedNodeId());
		$this->assertSame(!$fails, $secondRequest->getSigned() !== null);
		$this->assertSame(!$fails, $parentRequest->getSigned() !== null);
		$this->assertSame('first signed bytes', $firstBytes);
		$this->assertSame($fails ? 'earlier signer' : 'second signed bytes', $secondBytes);
		$this->assertSame(
			['published_first_pdf_deleted' => false, 'failure_reported_to_caller' => $fails],
			['published_first_pdf_deleted' => $deleted, 'failure_reported_to_caller' => $reportedFailure]
		);
	}

	public static function provideSecondChildOutcomes(): array {
		return ['both succeed' => [false], 'second engine throws' => [true]];
	}

	public function testParentCannotCloseWhileAnotherSignerHasPendingPublication(): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::SIGNED);
		$child->setSignedNodeId(102);
		$child->setSignedHash(hash('sha256', 'first signed bytes'));
		$child->setUserId('owner');
		$a = new SignRequest();
		$a->setId(20);
		$a->setFileId(2);
		$a->setSigned(new DateTime('2026-01-01T10:00:00Z'));
		$a->setStatusEnum(SignRequestStatus::SIGNED);
		$a->setSignedHash($child->getSignedHash());
		$a->setMetadata(['pending_signature_publication' => [
			'node_id' => 102, 'previous_hash' => null, 'signed_without_password' => false,
		]]);
		$b = new SignRequest();
		$b->setId(21);
		$b->setFileId(2);
		$b->setSigned(new DateTime('2026-01-01T11:00:00Z'));
		$b->setStatusEnum(SignRequestStatus::SIGNED);
		$parentB = new SignRequest();
		$parentB->setId(11);
		$parentB->setFileId(1);
		$parentA = new SignRequest();
		$parentA->setId(10);
		$parentA->setFileId(1);
		$parentA->setUuid('signer-a');
		$parentA->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(fn () => [clone $parentA, clone $parentB]);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(fn () => clone $envelope);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn([$child]);
		$this->signRequestMapper->method('getByFileId')->with(2)->willReturn([$a,$b]);
		$this->fileMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->signRequestMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback(fn ($files, $requests, $rootRequests) => (new EnvelopeStatusDeterminer())->determineStatus($files, $requests, $rootRequests));
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getContent')->willReturn('first signed bytes');
		$node->method('getId')->willReturn(102);
		$this->folderService->method('getReadableNodeById')->with('owner', 102)->willReturn($node);
		$this->fileMapper->method('getByIdUncached')->with(2)->willReturn($child);
		$this->signRequestMapper->method('getByUuid')->with('signer-a')->willReturn($parentA);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->with(1, 10)->willReturn([$a]);
		$this->signRequestMapper->method('update')->willReturnArgument(0);
		$this->fileStatusService->method('update')->willReturnArgument(0);
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('not an ID document'));
		$service = $this->getService(['getEngine']);
		$service->expects($this->never())->method('getEngine');
		self::invokePrivate($service, 'updateEnvelopeStatus', [$envelope, $parentB, $b->getSigned()]);

		$validator = new SigningRequestValidator(
			$this->l10n, $this->fileMapper, $this->signRequestMapper,
			$this->createMock(\OCA\Libresign\Service\Policy\RequestSignAuthorizationService::class),
			$this->createMock(\OCA\Libresign\Service\Validation\FileInputValidator::class),
		);
		$canRetry = true;
		try {
			$validator->fileCanBeSigned($envelope);
		} catch (LibresignException $e) {
			$canRetry = false;
		}
		$this->assertNotNull($parentB->getSigned());
		$this->assertArrayHasKey('pending_signature_publication', $a->getMetadata());
		$this->assertTrue($canRetry, 'B finalized, but A cannot resume its still-pending receipt; envelope status=' . $envelope->getStatus());
		$this->assertSame(FileStatus::PARTIAL_SIGNED, $envelope->getStatusEnum());
		$this->assertNull($parentA->getSigned());
		$retryRequest = $service->getSignRequestToSign($envelope, 'signer-a', null);
		$this->assertSame($parentA, $retryRequest);
		$service->setLibreSignFile($envelope)->setSignRequest($retryRequest)->setCurrentUser(null)->sign();
		$this->assertNotNull($parentA->getSigned());
		$this->assertSame(FileStatus::SIGNED, $envelope->getStatusEnum());
		$this->assertArrayNotHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $a->getMetadata());
	}

	public function testSingleChildCompletionKeepsRootRetryableUntilAllHandoffsFinish(): void {
		$root = new File();
		$root->setId(1);
		$root->setNodeType('envelope');
		$root->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$rootRequest = new SignRequest();
		$rootRequest->setId(10);
		$rootRequest->setFileId(1);
		$rootRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$children = [];
		$requests = [];
		foreach ([2, 3] as $id) {
			$file = new File();
			$file->setId($id);
			$file->setParentFileId(1);
			$file->setSignedNodeId(100 + $id);
			$file->setSignedHash(hash('sha256', 'signed ' . $id));
			$file->setStatusEnum(FileStatus::SIGNED);
			$request = new SignRequest();
			$request->setId(10 * $id);
			$request->setFileId($id);
			$request->setSigned(new DateTime('2026-01-01T10:00:00Z'));
			$request->setSignedHash($file->getSignedHash());
			$request->setStatusEnum(SignRequestStatus::SIGNED);
			$children[$id] = $file;
			$requests[$id] = $request;
		}
		$requests[2]->setMetadata([SignRequest::PENDING_SIGNATURE_PUBLICATION => [
			'node_id' => 102, 'previous_hash' => null, 'signed_without_password' => false,
		]]);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(fn () => clone $root);
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(fn () => [clone $rootRequest]);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturn(array_values($children));
		$this->signRequestMapper->method('getByFileId')->willReturnCallback(fn (int $id) => [$requests[$id]]);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->with(1, 10)->willReturnCallback(function () use ($requests): array {
			// The membership query may observe a later committed receipt
			// clearance than the child snapshot used for aggregate status.
			$first = clone $requests[2];
			$first->markSignaturePublished();
			return [$first, $requests[3]];
		});
		$this->fileMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->signRequestMapper->expects($this->once())->method('updateWithoutCache')->willReturnArgument(0);
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback(fn ($files, $map, $roots) => (new EnvelopeStatusDeterminer())->determineStatus($files, $map, $roots));
		$service = $this->getService();
		self::invokePrivate($service, 'updateEnvelopeStatus', [$root, $rootRequest, $requests[3]->getSigned(), true]);
		$this->assertNull($rootRequest->getSigned());
		$this->assertSame(FileStatus::PARTIAL_SIGNED, $root->getStatusEnum());
		$requests[2]->markSignaturePublished();
		self::invokePrivate($service, 'updateEnvelopeStatus', [$root, $rootRequest, $requests[2]->getSigned(), true]);
		$this->assertNotNull($rootRequest->getSigned());
		$this->assertSame(FileStatus::SIGNED, $root->getStatusEnum());
	}

	#[DataProvider('providePreparedWriteFailures')]
	public function testPreparedWriteFailureCannotDuplicateSignatureOnRetry(string $failure): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$parent = new SignRequest();
		$parent->setId(10);
		$parent->setFileId(1);
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setUserId('owner');
		$child->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$child->setSignedNodeId(102);
		$initialBytes = 'published bytes containing signer B';
		$bytes = $initialBytes;
		$child->setSignedHash(hash('sha256', $initialBytes));
		$previous = new SignRequest();
		$previous->setId(21);
		$previous->setFileId(2);
		$previous->setSigned(new DateTime('2026-01-01T09:00:00Z'));
		$previous->setSignedHash($child->getSignedHash());
		$previous->setStatusEnum(SignRequestStatus::SIGNED);
		$request = new SignRequest();
		$request->setId(20);
		$request->setFileId(2);
		$request->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);

		$persistedChild = clone $child;
		$persistedRequest = clone $request;
		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(102);
		$node->method('getOwner')->willReturn($owner);
		$node->method('getContent')->willReturnCallback(function () use (&$bytes): string {
			return $bytes;
		});
		$failWrite = in_array($failure, ['pdf-write', 'partial-write', 'damaged-stage', 'owner-edit-after-write-failure'], true);
		$node->method('putContent')->willReturnCallback(function (string $content) use (&$bytes, &$failWrite, $failure): void {
			if ($failWrite) {
				$failWrite = false;
				if (in_array($failure, ['partial-write'], true)) {
					$bytes = 'truncated PDF';
				}
				throw new \RuntimeException('injected publication failure');
			}
			$bytes = $content;
		});
		$staged = '';
		$this->folderService->method('stagePreparedSignature')->with(20, $this->anything())
			->willReturnCallback(function (int $id, string $content) use (&$staged): void {
				$staged = $content;
			});
		$this->folderService->method('readPreparedSignature')->with(20)
			->willReturnCallback(function () use (&$staged, $failure): string {
				return $failure === 'damaged-stage' ? 'corrupt stage' : $staged;
			});
		$this->folderService->method('deletePreparedSignature')->with(20)
			->willReturnCallback(function () use (&$staged): void {
				$staged = '';
			});
		$this->folderService->method('getReadableNodeById')->with('owner', 102)->willReturn($node);
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(fn () => [clone $parent]);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(fn () => clone $envelope);
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturnCallback(function () use (&$persistedChild): array {
			return [clone $persistedChild];
		});
		$this->fileMapper->method('getByIdUncached')->with(2)->willReturnCallback(function () use (&$persistedChild): File {
			return clone $persistedChild;
		});
		$competingRequest = new SignRequest();
		$competingRequest->setId(22);
		$competingRequest->setFileId(2);
		$competingRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$this->signRequestMapper->method('getByEnvelopeChildrenAndIdentifyMethod')->willReturnCallback(function (int $envelopeId, int $requestId) use (&$persistedRequest, $competingRequest): array {
			$this->assertSame(1, $envelopeId);
			return $requestId === 10 ? [clone $persistedRequest] : [clone $competingRequest];
		});
		$this->signRequestMapper->method('getByFileId')->with(2)->willReturnCallback(function () use (&$persistedRequest, $previous, $competingRequest): array {
			return [clone $previous, clone $persistedRequest, clone $competingRequest];
		});
		$this->fileMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->signRequestMapper->method('updateWithoutCache')->willReturnArgument(0);
		$this->fileStatusService->method('update')->willReturnCallback(function (File $file) use (&$persistedChild): File {
			$persistedChild = clone $file;
			return $file;
		});
		$this->idDocsMapper->method('getByFileId')->willThrowException(new DoesNotExistException('not an ID document'));
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->signingCoordinatorService->method('shouldUseParallelProcessing')->willReturn(false);
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback(fn ($files, $requests, $rootRequests) => (new EnvelopeStatusDeterminer())->determineStatus($files, $requests, $rootRequests));
		$fail = true;
		$this->signRequestMapper->method('update')->willReturnCallback(function (SignRequest $value) use ($failure, &$fail, &$persistedRequest, &$bytes): SignRequest {
			if ($fail && ($failure === 'receipt-write' || ($failure === 'signed-write' && $value->getSigned() !== null))) {
				$fail = false;
				throw new \RuntimeException('injected publication failure');
			}
			$persistedRequest = clone $value;
			if ($failure === 'pre-write-conflict' && $fail && $value->hasPendingSignaturePublication()) {
				$fail = false;
				$bytes = 'externally edited PDF';
			}
			return $value;
		});

		$engine = $this->createMock(Pkcs12Handler::class);
		$engine->method('getInputFile')->willReturn($node);
		$engine->method('getSigningDateFromContent')->willReturn(new DateTime('2026-01-01T10:00:00Z'));
		$engine->expects(in_array($failure, ['receipt-write', 'pre-write-conflict'], true) ? $this->exactly(2) : $this->once())->method('prepareSignedContent')->willReturnCallback(function () use (&$bytes): string {
			return $bytes . '|signer A';
		});
		$original = $this->createMock(\OCP\Files\File::class);
		$make = function () use ($engine, $node, $original, $envelope, $parent): SignFileService {
			$service = $this->getService(['getEngine','validateDocMdpAllowsSignatures']);
			$service->method('getEngine')->willReturnCallback(function () use ($service, $node, $original, $engine): Pkcs12Handler {
				$this->assertSame($node, self::invokePrivate($service, 'getPdfToSign', [$original]));
				return $engine;
			});
			$service->setLibreSignFile(clone $envelope)->setSignRequest(clone $parent)->setCurrentUser(null);
			return $service;
		};

		try {
			$make()->sign();
			$this->fail('expected failed first receipt write');
		} catch (\Exception $e) {
			$this->assertSame($failure === 'pre-write-conflict' ? 'PDF changed while preparing the signature' : 'injected publication failure', $e->getMessage());
			$this->assertSame(in_array($failure, ['pdf-write', 'owner-edit-after-write-failure', 'damaged-stage', 'signed-write'], true), $e instanceof \OCA\Libresign\Exception\SigningDeferredException);
		}
		$this->assertNull($persistedRequest->getSigned());
		$this->assertSame(hash('sha256', $initialBytes), $persistedChild->getSignedHash());
		$this->assertSame(match ($failure) {
			'signed-write' => $initialBytes . '|signer A',
			'partial-write' => 'truncated PDF',
			'pre-write-conflict' => 'externally edited PDF',
			default => $initialBytes,
		}, $bytes);
		$hasReceipt = !in_array($failure, ['receipt-write', 'pre-write-conflict'], true);
		$this->assertSame($hasReceipt, $persistedRequest->hasPendingSignaturePublication());
		if ($hasReceipt) {
			$serviceB = $this->getService(['getEngine']);
			$serviceB->expects($this->never())->method('getEngine');
			$parentB = new SignRequest();
			$parentB->setId(11);
			$parentB->setFileId(1);
			$parentB->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
			$serviceB->setLibreSignFile(clone $envelope)->setSignRequest($parentB)->setCurrentUser(null);
			try {
				$serviceB->sign();
				$this->fail('Another signer must not advance the PDF while its prepared receipt is outstanding');
			} catch (\OCA\Libresign\Exception\SigningDeferredException $e) {
				$this->assertSame('Another signer has an interrupted signature on this document', $e->getMessage());
			}
			$this->assertSame(match ($failure) {
				'signed-write' => $initialBytes . '|signer A',
				'partial-write' => 'truncated PDF',
				'pre-write-conflict' => 'externally edited PDF',
				default => $initialBytes,
			}, $bytes);
		}
		if ($failure === 'pre-write-conflict') {
			$this->assertSame('', $staged);
			// Restore the last committed revision; a fresh attempt is not
			// blocked by the invalidated receipt.
			$bytes = $initialBytes;
		}
		if ($failure === 'owner-edit-after-write-failure') {
			$bytes = 'externally edited PDF';
		}
		if (in_array($failure, ['partial-write', 'owner-edit-after-write-failure'], true)) {
			$beforeRetry = $bytes;
			$this->expectExceptionMessage('PDF changed during an interrupted signature; manual recovery is required');
			try {
				$make()->sign();
			} finally {
				$this->assertSame($beforeRetry, $bytes);
				$this->assertNull($persistedRequest->getSigned());
				$this->assertTrue($persistedRequest->hasPendingSignaturePublication());
				$this->assertSame($initialBytes . '|signer A', $staged);
			}
			return;
		}
		if ($failure === 'damaged-stage') {
			$this->expectExceptionMessage('Staged PDF does not match its prepared hash');
			try {
				$make()->sign();
			} finally {
				$this->assertSame($initialBytes, $bytes);
				$this->assertNull($persistedRequest->getSigned());
			}
			return;
		}
		$make()->sign();
		$this->assertSame('', $staged);
		$this->assertNotNull($persistedRequest->getSigned());
		$this->assertSame(hash('sha256', $bytes), $persistedChild->getSignedHash());
		$this->assertSame(1, substr_count($bytes, '|signer A'), 'retry must not append signer A twice to the same published node');
	}

	public static function providePreparedWriteFailures(): array {
		return [
			'first receipt could not be stored' => ['receipt-write'],
			'input changed after receipt before PDF write' => ['pre-write-conflict'],
			'PDF write failed before changing bytes' => ['pdf-write'],
			'PDF write truncated the original bytes' => ['partial-write'],
			'owner edits after an interrupted write' => ['owner-edit-after-write-failure'],
			'corrupt staged output cannot be restored' => ['damaged-stage'],
			'signed bytes written before signer update failed' => ['signed-write'],
		];
	}

	#[DataProvider('provideFinalizationOrder')]
	public function testConcurrentFinalizationDoesNotRegressSignedStatus(bool $interleave): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$a = new SignRequest();
		$a->setId(20);
		$a->setFileId(2);
		$a->setSigned(new DateTime('2026-01-01T10:00:00Z'));
		$a->setStatusEnum(SignRequestStatus::SIGNED);
		$b = new SignRequest();
		$b->setId(21);
		$b->setFileId(2);
		$b->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$parentA = new SignRequest();
		$parentA->setId(10);
		$parentA->setFileId(1);
		$parentB = new SignRequest();
		$parentB->setId(11);
		$parentB->setFileId(1);
		$stored = clone $envelope;
		$transactionOpen = false;
		$rootRows = [10 => clone $parentA, 11 => clone $parentB];
		$this->signRequestMapper->method('getByFileIdForUpdate')->with(1)->willReturnCallback(function () use (&$rootRows, &$transactionOpen): array {
			$this->assertTrue($transactionOpen, 'Signer rows must be locked inside the transaction');
			return [clone $rootRows[10], clone $rootRows[11]];
		});
		$writes = [];
		$this->fileMapper->method('getChildrenFiles')->with(1)->willReturnCallback(fn () => [clone $child]);
		$this->signRequestMapper->method('getByFileId')->with(2)->willReturnCallback(fn () => [clone $a,clone $b]);
		$this->fileMapper->method('updateWithoutCache')->willReturnCallback(function (File $file) use (&$stored, &$writes): File {
			$stored = clone $file;
			$writes[] = $file->getStatusEnum();
			return $file;
		});
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->envelopeStatusDeterminer->method('determineStatus')->willReturnCallback(fn ($files, $requests, $rootRequests) => (new EnvelopeStatusDeterminer())->determineStatus($files, $requests, $rootRequests));
		$rootLocked = false;
		$waiting = false;
		$this->webhooks->expects($this->once())->method('requestCompleted')->with(
			$this->callback(fn (File $file): bool => $file->getStatusEnum() === FileStatus::SIGNED),
			FileStatus::PARTIAL_SIGNED->value,
		);
		$this->fileMapper->method('getByIdForUpdate')->with(1)->willReturnCallback(function () use (&$stored, &$rootLocked, &$transactionOpen): File {
			$this->assertTrue($transactionOpen, 'Envelope row must be locked inside the transaction');
			$rootLocked = true;
			return clone $stored;
		});
		$serviceA = $this->getService();
		$dbA = $this->db;
		$this->db = $this->createMock(IDBConnection::class);
		$serviceB = $this->getService();
		$dbB = $this->db;
		$begin = function () use (&$transactionOpen): void {
			$this->assertFalse($transactionOpen);
			$transactionOpen = true;
		};
		$dbA->expects($this->once())->method('beginTransaction')->willReturnCallback($begin);
		$dbB->expects($this->once())->method('beginTransaction')->willReturnCallback($begin);
		$dbB->expects($this->once())->method('commit')->willReturnCallback(function () use (&$transactionOpen, &$rootLocked): void {
			$this->assertTrue($transactionOpen);
			$transactionOpen = false;
			$rootLocked = false;
		});
		$finishB = function () use ($b, $child, $parentB, $serviceB, &$stored): void {
			$b->setSigned(new DateTime('2026-01-01T11:00:00Z'));
			$b->setStatusEnum(SignRequestStatus::SIGNED);
			$child->setStatusEnum(FileStatus::SIGNED);
			self::invokePrivate($serviceB, 'updateEnvelopeStatus', [clone $stored,$parentB,$b->getSigned()]);
		};
		$dbA->expects($this->once())->method('commit')->willReturnCallback(function () use (&$rootLocked, &$waiting, &$transactionOpen, $finishB): void {
			$this->assertTrue($transactionOpen);
			$transactionOpen = false;
			$rootLocked = false;
			if ($waiting) {
				$waiting = false;
				$finishB();
			}
		});
		$this->signRequestMapper->method('updateWithoutCache')->willReturnCallback(function (SignRequest $request) use ($interleave, $finishB, &$rootLocked, &$waiting, &$rootRows): SignRequest {
			$rootRows[$request->getId()] = clone $request;
			if ($interleave && $request->getId() === 10) {
				// B attempts finalization between A's read and write. The
				// simulated transaction waits when the root row is locked.
				if ($rootLocked) {
					$waiting = true;
				} else {
					$finishB();
				}
			}
			return $request;
		});
		self::invokePrivate($serviceA, 'updateEnvelopeStatus', [clone $stored,$parentA,$a->getSigned()]);
		if (!$interleave) {
			$finishB();
		}
		$this->assertFalse($transactionOpen);
		$this->assertNotNull($parentA->getSigned());
		$this->assertNotNull($parentB->getSigned());
		$this->assertSame(FileStatus::SIGNED, $stored->getStatusEnum(), 'Final write sequence: ' . implode(', ', array_map(fn ($status) => $status->name, $writes)));
	}
	public static function provideFinalizationOrder(): array {
		return ['serialized control' => [false], 'B commits between A read and A write' => [true]];
	}

	#[DataProvider('provideUnavailableSigningLocks')]
	public function testChildSigningDoesNotWriteWithoutAnExclusiveLock(bool $contended, int $status, string $message): void {
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$request = new SignRequest();
		$request->setId(20);
		$request->setFileId(2);
		$this->lockingProvider = $this->createMock(\OCP\Lock\ILockingProvider::class);
		$acquire = $this->lockingProvider->expects($this->once())->method('acquireLock')
			->with('libresign:document-signing:2', \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
		if ($contended) {
			$acquire->willThrowException(new \OCP\Lock\LockedException('libresign:document-signing:2'));
		} else {
			$this->lockingProvider->method('isLocked')->willReturn(false);
		}
		$this->lockingProvider->expects($contended ? $this->never() : $this->once())->method('releaseLock')
			->with('libresign:document-signing:2', \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
		$this->fileMapper->expects($this->never())->method('getByIdUncached');
		$service = $this->getService(['getEngine']);
		$service->expects($this->never())->method('getEngine');
		try {
			$service->signSingleFile($child, $request);
			$this->fail('Signing without an exclusive lock must not proceed');
		} catch (LibresignException $exception) {
			$this->assertSame($status, $exception->getHttpStatus());
			$this->assertSame($message, $exception->getMessage());
		}
		$this->assertNull($request->getSigned());
		$this->assertNull($child->getSignedHash());
	}

	#[DataProvider('provideCompetingSignatureReceipts')]
	public function testQueuedChildSigningRefusesAnotherSignersUnpublishedSignature(string $receiptKey): void {
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$interrupted = new SignRequest();
		$interrupted->setId(20);
		$interrupted->setFileId(2);
		$interrupted->setMetadata([$receiptKey => ['node_id' => 102, 'previous_hash' => null, 'signed_without_password' => false]]);
		if ($receiptKey === SignRequest::PENDING_SIGNATURE_PUBLICATION) {
			$interrupted->setSigned(new DateTime('2026-01-01T10:00:00Z'));
			$interrupted->setSignedHash(hash('sha256', 'first signed bytes'));
			$interrupted->setStatusEnum(SignRequestStatus::SIGNED);
		}
		$competing = new SignRequest();
		$competing->setId(21);
		$competing->setFileId(2);
		$competing->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$this->fileMapper->method('getByIdUncached')->with(2)->willReturn(clone $child);
		$this->signRequestMapper->method('getByFileId')->with(2)->willReturn([$interrupted, $competing]);
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with('libresign:document-signing:2', \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
		$service = $this->getService(['getEngine', 'validateDocMdpAllowsSignatures']);
		$service->expects($this->never())->method('getEngine');

		$this->expectException(\OCA\Libresign\Exception\SigningDeferredException::class);
		$this->expectExceptionMessage('Another signer has an interrupted signature on this document');
		$service->signSingleFile($child, $competing);
	}

	#[DataProvider('providePublishedReceiptBytes')]
	public function testPublishedReceiptDoesNotBlockAnotherSigner(bool $matches): void {
		$child = new File();
		$child->setId(2);
		$child->setParentFileId(1);
		$child->setUserId('owner');
		$child->setStatusEnum(FileStatus::PARTIAL_SIGNED);
		$child->setSignedNodeId(102);
		$hash = hash('sha256', 'first signed bytes');
		$child->setSignedHash($hash);
		$first = new SignRequest();
		$first->setId(20);
		$first->setFileId(2);
		$first->setSigned(new DateTime('2026-01-01T10:00:00Z'));
		$first->setSignedHash($hash);
		$first->setStatusEnum(SignRequestStatus::SIGNED);
		$receipt = ['node_id' => 102, 'previous_hash' => null, 'signed_without_password' => false, 'signed_event_dispatched' => true];
		$first->setMetadata([SignRequest::PENDING_SIGNATURE_PUBLICATION => $receipt]);
		$next = new SignRequest();
		$next->setId(21);
		$next->setFileId(2);
		$next->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$this->fileMapper->method('getByIdUncached')->with(2)->willReturn(clone $child);
		$this->signRequestMapper->method('getByFileId')->with(2)->willReturn([$first, $next]);
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getContent')->willReturn($matches ? 'first signed bytes' : 'modified bytes');
		$this->folderService->method('getReadableNodeById')->with('owner', 102)->willReturn($node);
		$handoffDone = false;
		$this->sequentialSigningService->method('setFile')->willReturnSelf();
		$this->sequentialSigningService->expects($matches ? $this->once() : $this->never())->method('releaseNextOrder')->with(2, 1)
			->willReturnCallback(function () use (&$handoffDone, $first): void {
				$this->assertTrue($first->hasPendingSignaturePublication());
				$handoffDone = true;
			});
		$this->notificationDeliveries->expects($matches ? $this->once() : $this->never())->method('cancelPendingInvitations')->with(20);
		$this->signRequestMapper->expects($matches ? $this->once() : $this->never())
			->method('update')->with($first)->willReturnCallback(function (SignRequest $request) use (&$handoffDone): SignRequest {
				$this->assertTrue($handoffDone);
				return $request;
			});
		$this->lockingProvider->expects($this->once())->method('releaseLock');
		$service = $this->getService();
		if (!$matches) {
			try {
				self::invokePrivate($service, 'withEnvelopeChildSigningLock', [$child, $next, function (): void {
					$this->fail('A mismatching published PDF must not allow another signer');
				}]);
				$this->fail('Expected a PDF hash mismatch');
			} catch (\RuntimeException $e) {
				$this->assertSame('Published PDF does not match its recorded hash', $e->getMessage());
			}
			$this->assertTrue($first->hasPendingSignaturePublication());
			return;
		}
		$result = self::invokePrivate($service, 'withEnvelopeChildSigningLock', [$child, $next, function (File $current, SignRequest $request) use ($hash): int {
			$this->assertSame($hash, $current->getSignedHash());
			return $request->getId();
		}]);
		$this->assertSame(21, $result);
		$this->assertFalse($first->hasPendingSignaturePublication());
		$this->assertArrayNotHasKey(SignRequest::PENDING_SIGNATURE_PUBLICATION, $first->getMetadata());
	}

	public static function providePublishedReceiptBytes(): array {
		return ['verified revision' => [true], 'modified revision' => [false]];
	}

	public function testFailureLoggingDoesNotPublishDirtySignatureFields(): void {
		$persisted = new File();
		$persisted->setId(2);
		$persisted->setParentFileId(1);
		$persisted->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$dirty = clone $persisted;
		$dirty->setSignedNodeId(102);
		$dirty->setSignedHash(hash('sha256', 'signed bytes'));
		$dirty->setStatusEnum(FileStatus::SIGNED);
		$this->fileMapper->expects($this->once())->method('getByIdUncached')->with(2)->willReturn($persisted);
		$this->fileMapper->expects($this->once())->method('update')
			->with($this->callback(function (File $file): bool {
				$this->assertSame(FileStatus::ABLE_TO_SIGN, $file->getStatusEnum());
				$this->assertNull($file->getSignedNodeId());
				$this->assertNull($file->getSignedHash());
				$this->assertSame('publication failed', $file->getMetadata()['signature_attempts'][0]['error_message']);
				return true;
			}))->willReturnArgument(0);
		$service = $this->getService()->setLibreSignFile($dirty);
		self::invokePrivate($service, 'recordSignatureAttempt', [new \RuntimeException('publication failed')]);
	}

	public static function provideCompetingSignatureReceipts(): array {
		return [
			'prepared PDF not yet published' => [SignRequest::PREPARED_SIGNATURE_WRITE],
			'signed request not yet linked to the PDF' => [SignRequest::PENDING_SIGNATURE_PUBLICATION],
		];
	}

	public static function provideUnavailableSigningLocks(): array {
		return [
			'other operation is signing' => [true, 423, 'This document is being signed. Please try again later.'],
			'locking is disabled' => [false, 503, 'Document signing requires file locking to be enabled. Contact your administrator.'],
		];
	}

}
