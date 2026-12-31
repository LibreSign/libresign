<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Controller;

use OCA\Libresign\Controller\PageController;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\CertificateEngine\IEngineHandler;
use OCA\Libresign\Middleware\Attribute\RequireSetupOk;
use OCA\Libresign\Service\AccountService;
use OCA\Libresign\Service\EmailSignerElementsService;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\File\FileListService;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyAuthorizationService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ValidationAccess\ValidationAccessPolicy;
use OCA\Libresign\Service\Policy\ValidationEffectivePolicyService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

#[Group('DB')]
final class PageControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private IUserSession&MockObject $userSession;
	private AccountService&MockObject $accountService;
	private CertificateEngineFactory&MockObject $certificateEngineFactory;
	private IEngineHandler&MockObject $certificateEngine;
	private SignFileService&MockObject $signFileService;
	private SignerElementsService&MockObject $signerElementsService;
	private IInitialState&MockObject $initialState;
	private bool $privateValidation = false;
	private ExperimentalFeaturesService&MockObject $experimentalFeatures;
	private PolicyAuthorizationService $policyAuthorizationService;
	private IURLGenerator&MockObject $urlGenerator;
	private PageController $controller;
	private ?IUser $signedInUser = null;
	private EmailSignerElementsService&MockObject $emailSignerElementsService;

	/**
	 * @var array<string, mixed>
	 */
	private array $fileSettings = [
		'needIdentificationDocuments' => false,
		'identificationDocumentsWaitingApproval' => false,
	];

	#[\Override]
	public function setUp(): void {
		$this->getMockAppConfigWithReset();
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getServerHost')->willReturn('localhost:8080');
		$this->userSession = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('requester');
		$this->signedInUser = $user;
		$this->userSession->method('getUser')->willReturnCallback(fn (): ?IUser => $this->signedInUser);
		$this->emailSignerElementsService = $this->createMock(EmailSignerElementsService::class);

		$this->accountService = $this->createMock(AccountService::class);
		$this->accountService->method('getConfig')->willReturn([]);
		$this->accountService->method('getConfigFilters')->willReturn([]);
		$this->accountService->method('getConfigSorting')->willReturn([]);
		$this->accountService->method('getCertificateEngineName')->willReturn('openssl');
		$this->certificateEngine = $this->createMock(IEngineHandler::class);
		$this->certificateEngine->method('isSetupOk')->willReturn(true);
		$this->certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$this->certificateEngineFactory->method('getEngine')->willReturn($this->certificateEngine);

		$fileService = $this->createMock(FileService::class);
		$fileService->method('setFile')->willReturnSelf();
		$fileService->method('setSignRequest')->willReturnSelf();
		$fileService->method('setHost')->willReturnSelf();
		$fileService->method('setMe')->willReturnSelf();
		$fileService->method('setSignerIdentified')->willReturnSelf();
		$fileService->method('setIdentifyMethodId')->willReturnSelf();
		$fileService->method('showVisibleElements')->willReturnSelf();
		$fileService->method('showSigners')->willReturnSelf();
		$fileService->method('showSettings')->willReturnSelf();
		$fileService->method('showMessages')->willReturnSelf();
		$fileService->method('showValidateFile')->willReturnSelf();
		$fileService->method('toArray')->willReturnCallback(fn (): array => [
			'id' => 5,
			'nodeId' => 50,
			'status' => 1,
			'statusText' => 'Ready to sign',
			'signers' => [],
			'visibleElements' => [],
			'settings' => $this->fileSettings,
		]);

		$this->signFileService = $this->createMock(SignFileService::class);
		$this->signFileService->method('getPdfUrlsForSigning')->willReturn(['/apps/libresign/pdf/sign-uuid']);

		$this->signerElementsService = $this->createMock(SignerElementsService::class);
		$this->signerElementsService->method('getElementsFromSessionAsArray')->willReturn([]);
		$this->signerElementsService->method('getUserElements')->willReturn([]);

		$this->initialState = $this->createMock(IInitialState::class);
		$this->experimentalFeatures = $this->createMock(ExperimentalFeaturesService::class);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(false);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('isSubAdmin')->willReturn(false);
		$policyService = $this->createMock(PolicyService::class);
		$policyService->method('resolveKnownPolicyStates')->willReturn([]);
		$policyService->method('resolve')->with(ValidationAccessPolicy::KEY)
			->willReturnCallback(fn (): ResolvedPolicy => (new ResolvedPolicy())->setEffectiveValue($this->privateValidation));
		$this->policyAuthorizationService = new PolicyAuthorizationService(
			$groupManager,
			$subAdmin,
			$policyService,
		);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator
			->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $params = []): string => match ($route) {
				'libresign.page.index' => 'https://localhost/apps/libresign/',
				'libresign.page.indexF' => 'https://localhost/apps/libresign/f/',
				'libresign.page.indexFPath' => 'https://localhost/apps/libresign/f/' . ($params['path'] ?? ''),
				default => 'https://localhost/',
			});

		$this->controller = new PageController(
			request: $this->request,
			userSession: $this->userSession,
			sessionService: $this->createStub(SessionService::class),
			initialState: $this->initialState,
			accountService: $this->accountService,
			certificateEngineFactory: $this->certificateEngineFactory,
			signFileService: $this->signFileService,
			requestSignatureService: \OCP\Server::get(RequestSignatureService::class),
			policyService: $policyService,
			validationEffectivePolicyService: new ValidationEffectivePolicyService($policyService),
			policyAuthorizationService: $this->policyAuthorizationService,
			signerElementsService: $this->signerElementsService,
			l10n: $this->createStub(IL10N::class),
			fileService: $fileService,
			fileListService: \OCP\Server::get(FileListService::class),
			fileMapper: \OCP\Server::get(\OCA\Libresign\Db\FileMapper::class),
			signRequestMapper: \OCP\Server::get(\OCA\Libresign\Db\SignRequestMapper::class),
			logger: \OCP\Server::get(LoggerInterface::class),
			signingRequestValidator: $this->createStub(SigningRequestValidator::class),
			eventDispatcher: $this->createStub(IEventDispatcher::class),
			urlGenerator: $this->urlGenerator,
			emailSignerElementsService: $this->emailSignerElementsService,
			experimentalFeatures: $this->experimentalFeatures,
		);
	}

	#[DataProvider('provideExperimentalFeaturesStates')]
	public function testIndexProvidesTheExperimentalFeaturesGate(bool $enabled): void {
		$this->experimentalFeatures->method('isEnabled')->willReturn($enabled);
		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$this->controller->index();

		self::assertSame($enabled, $provided['experimental_features'] ?? null);
	}

	#[DataProvider('provideExperimentalFeaturesStates')]
	public function testPublicSignProvidesTheExperimentalFeaturesGate(bool $enabled): void {
		$this->experimentalFeatures->method('isEnabled')->willReturn($enabled);
		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});
		$fileEntity = new FileEntity();
		$fileEntity->setId(5);
		$fileEntity->setName('small_valid');
		$fileEntity->setNodeId(50);
		$fileEntity->setNodeType('file');
		$signRequestEntity = new SignRequestEntity();
		$signRequestEntity->setFileId(5);
		$signRequestEntity->setUuid('sign-uuid');
		$signRequestEntity->setDescription('');
		$this->signFileService->method('getSignRequestByUuid')->willReturn($signRequestEntity);
		$this->signFileService->method('getFile')->willReturn($fileEntity);
		$this->controller->loadNextcloudFileFromUuid('sign-uuid');

		$this->controller->sign('sign-uuid');

		self::assertSame($enabled, $provided['experimental_features'] ?? null);
	}

	public static function provideExperimentalFeaturesStates(): array {
		return ['enabled' => [true], 'disabled' => [false]];
	}

	public function testIndexAllowsSelfWorkerSrcDomain(): void {
		$response = $this->controller->index();

		self::assertStringContainsString("worker-src 'self'", $response->getContentSecurityPolicy()->buildPolicy());
	}

	public static function validationModes(): array {
		return ['private' => [true], 'public' => [false]];
	}

	#[DataProvider('validationModes')]
	public function testPublicSignProvidesValidationModeAndAllowsSelfWorkerSrcDomain(bool $private): void {
		$this->privateValidation = $private;
		$state = [];
		$this->initialState->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $value) use (&$state): void {
			$state[$key] = $value;
		});
		$fileEntity = new FileEntity();
		$fileEntity->setId(5);
		$fileEntity->setName('small_valid');
		$fileEntity->setNodeId(50);
		$fileEntity->setNodeType('file');

		$signRequestEntity = new SignRequestEntity();
		$signRequestEntity->setFileId(5);
		$signRequestEntity->setUuid('sign-uuid');
		$signRequestEntity->setDescription('');
		$this->signFileService->method('getSignRequestByUuid')->willReturn($signRequestEntity);
		$this->signFileService->method('getFile')->willReturn($fileEntity);
		$this->controller->loadNextcloudFileFromUuid('sign-uuid');

		$response = $this->controller->sign('sign-uuid');
		self::assertSame($private, $state['validation_private']);

		self::assertStringContainsString("worker-src 'self'", $response->getContentSecurityPolicy()->buildPolicy());
	}

	/**
	 * The sign page trusts the backend to say whether the signer may act now,
	 * so its initial state carries `settings.canSign` of the file response.
	 */
	#[DataProvider('provideCanSign')]
	public function testPublicSignProvidesWhetherTheSignerMayActNow(array $settings, bool $expected): void {
		$this->fileSettings = $settings;
		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$fileEntity = new FileEntity();
		$fileEntity->setId(5);
		$fileEntity->setName('small_valid');
		$fileEntity->setNodeId(50);
		$fileEntity->setNodeType('file');
		$signRequestEntity = new SignRequestEntity();
		$signRequestEntity->setFileId(5);
		$signRequestEntity->setUuid('sign-uuid');
		$signRequestEntity->setDescription('');
		$this->signFileService->method('getSignRequestByUuid')->willReturn($signRequestEntity);
		$this->signFileService->method('getFile')->willReturn($fileEntity);
		$this->controller->loadNextcloudFileFromUuid('sign-uuid');

		$this->controller->sign('sign-uuid');

		self::assertSame($expected, $provided['canSign']);
	}

	public static function provideCanSign(): array {
		return [
			'the signer may act now' => [['canSign' => true], true],
			"not the signer's turn" => [['canSign' => false], false],
			'no capability in the response' => [[], false],
		];
	}

	#[DataProvider('provideSignerAuthentication')]
	public function testSavedEmailSignatureStateIsOnlyProvidedForAnonymousSigners(bool $authenticated): void {
		if (!$authenticated) {
			$this->signedInUser = null;
		}
		$request = new SignRequestEntity();
		$request->setFileId(5);
		$request->setUuid('sign-uuid');
		$file = new FileEntity();
		$file->setId(5);
		$file->setName('small_valid');
		$file->setNodeId(50);
		$file->setNodeType('file');
		$this->signFileService->method('getSignRequestByUuid')->willReturn($request);
		$this->signFileService->method('getFile')->willReturn($file);
		$this->controller->loadNextcloudFileFromUuid('sign-uuid');
		$this->emailSignerElementsService->expects($authenticated ? $this->never() : $this->once())
			->method('getSignerState')->with($request)->willReturn(['confirmMethod' => 'emailToken']);
		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$this->controller->sign('sign-uuid');

		if ($authenticated) {
			$this->assertArrayNotHasKey('email_signer_signature', $provided);
		} else {
			$this->assertSame(['confirmMethod' => 'emailToken'], $provided['email_signer_signature']);
		}
	}

	public static function provideSignerAuthentication(): array {
		return ['account signer' => [true], 'email signer' => [false]];
	}

	public function testIndexFPathRedirectsRegularUserAwayFromPoliciesWorkbench(): void {
		$this->accountService
			->expects($this->never())
			->method('getConfig')
		;

		$this->initialState
			->expects($this->never())
			->method('provideInitialState');

		$response = $this->controller->indexFPath('policies');

		self::assertInstanceOf(RedirectResponse::class, $response);
		self::assertStringContainsString('/apps/libresign/f/', $response->getRedirectURL());
	}

	public function testIncompleteRedirectsToInternalIndexWhenSetupBecomesOk(): void {
		$this->certificateEngine
			->expects($this->once())
			->method('isSetupOk')
			->willReturn(true);

		$response = $this->controller->incomplete();

		self::assertInstanceOf(RedirectResponse::class, $response);
		self::assertStringContainsString('/apps/libresign/f/', $response->getRedirectURL());
	}

	public function testIncompletePRedirectsToDefaultIndexWhenSetupBecomesOk(): void {
		$this->certificateEngine
			->expects($this->once())
			->method('isSetupOk')
			->willReturn(true);

		$response = $this->controller->incompleteP();

		self::assertInstanceOf(RedirectResponse::class, $response);
		self::assertStringContainsString('/apps/libresign/', $response->getRedirectURL());
		self::assertStringNotContainsString('/apps/libresign/f/', $response->getRedirectURL());
	}

	public function testValidationUsesExternalTemplate(): void {
		$response = $this->controller->validation();

		self::assertSame('external', $response->getTemplateName());
		self::assertSame(TemplateResponse::RENDER_AS_BASE, $response->getRenderAs());
	}

	public function testValidationRequireSetupOkUsesExternalTemplate(): void {
		$method = new \ReflectionMethod(PageController::class, 'validation');
		$attributes = $method->getAttributes(RequireSetupOk::class);

		self::assertCount(1, $attributes);
		self::assertSame('external', $attributes[0]->newInstance()->getTemplate());
	}

	public function testValidationFilePublicBootstrapsRequesterPoliciesWithoutUserScope(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(7);
		$fileEntity->setUuid('validation-file-uuid');
		$fileEntity->setName('validation-file.pdf');

		$fileService = $this->createMock(FileService::class);
		$fileService->method('setFileByUuid')->willReturnSelf();
		$fileService->method('setHost')->willReturnSelf();
		$fileService->method('setMe')->willReturnSelf();
		$fileService->method('setIdentifyMethodId')->willReturnSelf();
		$fileService->method('showVisibleElements')->willReturnSelf();
		$fileService->method('showSigners')->willReturnSelf();
		$fileService->method('showSettings')->willReturnSelf();
		$fileService->method('showMessages')->willReturnSelf();
		$fileService->method('showValidateFile')->willReturnSelf();
		$fileService->method('toArray')->willReturn([
			'requested_by' => [
				'userId' => 'admin',
			],
		]);

		$signFileService = $this->createMock(SignFileService::class);
		$signFileService->method('getFileByUuid')->willReturn($fileEntity);

		$initialState = $this->createMock(IInitialState::class);
		$policyService = $this->createMock(PolicyService::class);
		$policyService
			->expects($this->once())
			->method('resolveKnownPolicyStatesForUserIdWithoutUserScope')
			->with('admin')
			->willReturn([]);
		$policyService
			->expects($this->never())
			->method('resolveKnownPolicyStates');

		$capturedInitialState = [];
		$initialState
			->expects($this->atLeastOnce())
			->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$capturedInitialState): void {
				$capturedInitialState[$key] = $value;
			});

		$controller = new PageController(
			request: $this->request,
			userSession: $this->userSession,
			sessionService: $this->createStub(SessionService::class),
			initialState: $initialState,
			accountService: $this->accountService,
			certificateEngineFactory: $this->certificateEngineFactory,
			signFileService: $signFileService,
			requestSignatureService: \OCP\Server::get(RequestSignatureService::class),
			policyService: $policyService,
			validationEffectivePolicyService: new ValidationEffectivePolicyService($policyService),
			policyAuthorizationService: $this->policyAuthorizationService,
			signerElementsService: $this->signerElementsService,
			l10n: $this->createStub(IL10N::class),
			fileService: $fileService,
			fileListService: \OCP\Server::get(FileListService::class),
			fileMapper: \OCP\Server::get(\OCA\Libresign\Db\FileMapper::class),
			signRequestMapper: \OCP\Server::get(\OCA\Libresign\Db\SignRequestMapper::class),
			logger: \OCP\Server::get(LoggerInterface::class),
			signingRequestValidator: $this->createStub(SigningRequestValidator::class),
			eventDispatcher: $this->createStub(IEventDispatcher::class),
			urlGenerator: $this->urlGenerator,
			emailSignerElementsService: $this->createStub(EmailSignerElementsService::class),
			experimentalFeatures: $this->experimentalFeatures,
		);

		$response = $controller->validationFilePublic('validation-file-uuid');

		self::assertSame(['policies' => []], $capturedInitialState['effective_policies'] ?? null);
		self::assertSame('external', $response->getTemplateName());
		self::assertSame(TemplateResponse::RENDER_AS_BASE, $response->getRenderAs());
	}

}
