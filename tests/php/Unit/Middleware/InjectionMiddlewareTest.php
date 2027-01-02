<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Middleware;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Services\InitialState;
use OC\InitialStateService;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Exception\PageException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Middleware\Attribute\PrivateValidation;
use OCA\Libresign\Middleware\Attribute\RequireSignRequestUuid;
use OCA\Libresign\Middleware\InjectionMiddleware;
use OCA\Libresign\Service\FileAccessService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ValidationAccess\ValidationAccessPolicy;
use OCA\Libresign\Service\UuidResolverService;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

final class PrivateValidationBypassController extends Controller {
	#[PrivateValidation(allowValidSignRequestUuid: true)]
	#[RequireSignRequestUuid]
	public function sign(): void {
	}
}

final class PrivateValidationProtectedController extends Controller {
	#[PrivateValidation]
	#[RequireSignRequestUuid]
	public function validation(): void {
	}
}

final class PrivateValidationFallbackProtectedController extends Controller {
	#[PrivateValidation]
	public function show(): void {
	}
}

final class PrivateValidationParticipantController extends Controller {
	#[PrivateValidation(allowParticipantOfFile: true)]
	public function getPdf(): void {
	}
}

final class InjectionMiddlewareTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IRequest&MockObject $request;
	private ISession&MockObject $session;
	private IUserSession&MockObject $userSession;
	private SigningRequestValidator&Stub $signingRequestValidator;
	private SignerValidator&Stub $signerValidator;
	private SignRequestMapper&MockObject $signRequestMapper;
	private CertificateEngineFactory $certificateEngineFactory;
	private FileMapper&Stub $fileMapper;
	private IInitialState $initialState;
	private FileAccessService&Stub $fileAccessService;
	private UuidResolverService&Stub $uuidResolverService;
	private PolicyService&MockObject $policyService;
	private IL10N&MockObject $l10n;
	private IURLGenerator&MockObject $urlGenerator;
	private LoggerInterface&MockObject $logger;
	private ?string $userId = null;

	private InitialStateService $initialStateService;

	#[\Override]
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->session = $this->createMock(ISession::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->signingRequestValidator = $this->createStub(SigningRequestValidator::class);
		$this->signerValidator = $this->createStub(SignerValidator::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$this->fileMapper = $this->createStub(FileMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->initialStateService = new InitialStateService(
			$this->createMock(LoggerInterface::class),
			$this->createMock(Coordinator::class),
			$this->createMock(ContainerInterface::class)
		);
		$this->initialState = new InitialState($this->initialStateService, 'libresign');
		$this->fileAccessService = $this->createStub(FileAccessService::class);
		$this->uuidResolverService = $this->createStub(UuidResolverService::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->userId = null;
	}

	/** @return array<string, string> */
	private function getProvidedInitialStates(): array {
		if (!method_exists($this->initialStateService, 'getInitialStatesJson')) {
			return $this->initialStateService->getInitialStates();
		}
		$statesByApp = json_decode($this->initialStateService->getInitialStatesJson(), true, 512, JSON_THROW_ON_ERROR);
		$states = [];
		foreach ($statesByApp as $appId => $statesByKey) {
			foreach ($statesByKey as $key => $value) {
				$states[$appId . '-' . $key] = json_encode($value, JSON_THROW_ON_ERROR);
			}
		}
		return $states;
	}

	/** @return array<string, array{string|null, string, string|null}> */
	public static function uuidSourceProvider(): array {
		return [
			'header without route UUID' => [null, 'header-uuid', 'header-uuid'],
			'route UUID without header' => ['route-uuid', '', 'route-uuid'],
			'route UUID takes precedence over header' => ['route-uuid', 'header-uuid', 'route-uuid'],
			'neither source provided' => [null, '', ''],
			'unsupported UUID is forwarded to the authorization validator' => [null, 'invalid-uuid', 'invalid-uuid'],
		];
	}

	#[DataProvider('uuidSourceProvider')]
	public function testUuidSourcePrecedence(?string $routeUuid, string $headerUuid, ?string $expectedUuid): void {
		$this->request->expects($this->once())
			->method('getHeader')
			->with('libresign-sign-request-uuid')
			->willReturn($headerUuid);
		$this->request->expects($this->once())
			->method('getParam')
			->with('uuid', $headerUuid)
			->willReturn($routeUuid ?? $headerUuid);

		self::assertSame($expectedUuid, self::invokePrivate($this->getInjectionMiddleware(), 'getUuidFromRequest'));
	}

	public function testGuestSigningUuidReplacesEarlierRequestInSession(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->session->expects($this->atLeastOnce())->method('get')->with('libresign-uuid')->willReturn('earlier-sign-request');
		$this->session->expects($this->once())->method('set')->with('libresign-uuid', 'current-sign-request');

		self::invokePrivate($this->getInjectionMiddleware(), 'maintainSessionConsistencyWithUuid', ['current-sign-request']);
	}

	public function testAuthenticatedRequestDoesNotReplaceGuestSigningUuid(): void {
		$this->userSession->method('getUser')->willReturn($this->createStub(\OCP\IUser::class));
		$this->session->expects($this->never())->method('set');

		self::invokePrivate($this->getInjectionMiddleware(), 'maintainSessionConsistencyWithUuid', ['current-sign-request']);
	}

	public function getInjectionMiddleware(): InjectionMiddleware {
		return new InjectionMiddleware(
			$this->request,
			$this->session,
			$this->userSession,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->signRequestMapper,
			$this->certificateEngineFactory,
			$this->fileMapper,
			$this->initialState,
			$this->fileAccessService,
			$this->uuidResolverService,
			$this->policyService,
			$this->l10n,
			$this->urlGenerator,
			$this->logger,
			$this->userId,
		);
	}

	#[DataProvider('providerAfterException')]
	public function testAfterException(string $message, int $code, string $exception, callable $expected): void {
		$controller = $this->createStub(Controller::class);
		$methodName = 'fake';
		try {
			throw new $exception($message, $code);
		} catch (\Throwable $exception) {
		}
		if ($exception instanceof PageException) {
			$this->request->expects($this->atLeastOnce())
				->method('getHeader')
				->with('Accept')
				->willReturn('text/html');
		}
		$injectionMiddleware = $this->getInjectionMiddleware();
		$actual = $injectionMiddleware->afterException($controller, $methodName, $exception);
		$expected($this, $message, $code, $actual);
	}

	public static function providerAfterException(): array {
		return [
			[
				json_encode(['action' => 1000]), Http::STATUS_BAD_REQUEST, LibresignException::class,
				function (self $self, $message, int $code, $actual):void {
					/** @var JSONResponse $actual */
					$self->assertInstanceOf(
						JSONResponse::class,
						$actual,
						'The response need to be JSONResponse'
					);
					$self->assertJsonStringEqualsJsonString(
						$message,
						json_encode($actual->getData()),
						'Invalid response json content'
					);
					$self->assertEquals(
						$code,
						$actual->getStatus(),
						'Invalid response status code'
					);
				},
			],
			[
				'a text here', Http::STATUS_BAD_REQUEST, LibresignException::class,
				function (self $self, $message, int $code, $actual):void {
					/** @var JSONResponse $actual */
					$self->assertInstanceOf(
						JSONResponse::class,
						$actual,
						'The response need to be JSONResponse'
					);
					$self->assertJsonStringEqualsJsonString(
						json_encode(['message' => $message]),
						json_encode($actual->getData()),
						'Invalid response json content'
					);
					$self->assertEquals(
						$code,
						$actual->getStatus(),
						'Invalid response status code'
					);
				},
			],
			[
				'a text here', Http::STATUS_BAD_REQUEST, PageException::class,
				function (self $self, $message, int $code, $actual):void {
					/** @var TemplateResponse $actual */
					$self->assertInstanceOf(
						TemplateResponse::class,
						$actual,
						'The response need to be TemplateResponse'
					);
					$states = $self->getProvidedInitialStates();
					$self->assertArrayHasKey('libresign-error', $states);
					$self->assertJsonStringEqualsJsonString(
						json_encode(['message' => $message]),
						$states['libresign-error'],
						'Invalid response params content'
					);
					$self->assertEquals(
						$code,
						$actual->getStatus(),
						'Invalid response status code'
					);
				},
			],
			[
				json_encode(['action' => 1000]), Http::STATUS_BAD_REQUEST, PageException::class,
				function (self $self, $message, int $code, $actual):void {
					/** @var TemplateResponse $actual */
					$self->assertInstanceOf(
						TemplateResponse::class,
						$actual,
						'The response need to be TemplateResponse'
					);
					$states = $self->getProvidedInitialStates();
					$self->assertJsonStringEqualsJsonString(
						json_encode([
							'libresign-action' => '1000',
						]),
						json_encode($states),
						'Invalid response params content'
					);
					$self->assertEquals(
						$code,
						$actual->getStatus(),
						'Invalid response status code'
					);
				},
			],
			[
				json_encode(['action' => 1000, 'redirect' => 'http://fake.url']), Http::STATUS_BAD_REQUEST, PageException::class,
				function (self $self, $message, int $code, $actual):void {
					/** @var RedirectResponse $actual */
					$self->assertInstanceOf(
						RedirectResponse::class,
						$actual,
						'The response need to be RedirectResponse'
					);
					$self->assertEquals(
						'http://fake.url',
						$actual->getRedirectURL(),
						'Invalid redirect URL'
					);
					$self->assertEquals(
						303,
						$actual->getStatus(),
						'Invalid response status code'
					);
				},
			],
		];
	}
	public function testAfterExceptionLogsUnexpectedHtmlExceptions(): void {
		$controller = $this->createStub(Controller::class);

		$this->request
			->expects($this->once())
			->method('getHeader')
			->with('Accept')
			->willReturn('text/html');

		$this->logger
			->expects($this->once())
			->method('error')
			->with(
				'Unexpected exception in LibreSign middleware',
				$this->callback(static function (array $context): bool {
					self::assertSame('libresign', ($context['app'] ?? null));
					self::assertInstanceOf(\Exception::class, ($context['exception'] ?? null));
					return true;
				})
			);

		$response = $this->getInjectionMiddleware()->afterException(
			$controller,
			'fake',
			new \Exception('boom', 0)
		);

		$this->assertInstanceOf(TemplateResponse::class, $response);
	}

	#[DataProvider('provideUnexpectedExceptionCodes')]
	public function testAfterExceptionOnlyUsesValidHttpStatusesInErrorPages(int $code, int $expectedStatus): void {
		$this->request->expects($this->atLeastOnce())
			->method('getHeader')
			->with('Accept')
			->willReturn('text/html');

		$response = $this->getInjectionMiddleware()->afterException(
			$this->createStub(Controller::class),
			'fake',
			new \Exception('boom', $code),
		);

		$this->assertSame($expectedStatus, $response->getStatus());
	}

	public static function provideUnexpectedExceptionCodes(): array {
		return [
			'no code' => [0, Http::STATUS_UNPROCESSABLE_ENTITY],
			'HTTP status' => [Http::STATUS_LOCKED, Http::STATUS_LOCKED],
			'database error code' => [1062, Http::STATUS_UNPROCESSABLE_ENTITY],
			'negative code' => [-1, Http::STATUS_UNPROCESSABLE_ENTITY],
			'status that is not an error' => [Http::STATUS_OK, Http::STATUS_UNPROCESSABLE_ENTITY],
		];
	}

	#[DataProvider('provideLibresignExceptionStatuses')]
	public function testAfterExceptionUsesTheHttpStatusOfJsonResponses(LibresignException $exception, int $expectedStatus): void {
		$response = $this->getInjectionMiddleware()->afterException(
			$this->createStub(Controller::class),
			'fake',
			$exception,
		);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame($expectedStatus, $response->getStatus());
		$this->assertSame(['message' => 'a text here'], $response->getData());
	}

	#[DataProvider('provideLibresignExceptionStatuses')]
	public function testAfterExceptionUsesTheHttpStatusOfOcsResponses(LibresignException $exception, int $expectedStatus): void {
		$controller = $this->createMock(OCSController::class);
		$controller->method('getResponderByHTTPHeader')->willReturn('json');
		$built = new JSONResponse();
		$controller
			->expects($this->once())
			->method('buildResponse')->willReturnCallback(function (DataResponse $response) use ($expectedStatus, $built): \OCP\AppFramework\Http\JSONResponse {
				$this->assertSame($expectedStatus, $response->getStatus());
				$this->assertSame(['message' => 'a text here'], $response->getData());
				return $built;
			});

		$response = $this->getInjectionMiddleware()->afterException($controller, 'fake', $exception);

		$this->assertSame($built, $response);
	}

	#[DataProvider('provideLibresignExceptionStatuses')]
	public function testAfterExceptionUsesTheHttpStatusOfHtmlResponses(LibresignException $exception, int $expectedStatus): void {
		$this->request->expects($this->atLeastOnce())
			->method('getHeader')
			->with('Accept')
			->willReturn('text/html');

		$response = $this->getInjectionMiddleware()->afterException(
			$this->createStub(Controller::class),
			'fake',
			$exception,
		);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame($expectedStatus, $response->getStatus());
		$this->assertJsonStringEqualsJsonString(
			json_encode(['message' => 'a text here']),
			$this->getProvidedInitialStates()['libresign-error'],
		);
	}

	public static function provideLibresignExceptionStatuses(): array {
		return [
			'legacy, no code' => [new LibresignException('a text here'), Http::STATUS_UNPROCESSABLE_ENTITY],
			'legacy, status as code' => [new LibresignException('a text here', Http::STATUS_NOT_FOUND), Http::STATUS_NOT_FOUND],
			'code that is not an HTTP status' => [new LibresignException('a text here', 1), Http::STATUS_UNPROCESSABLE_ENTITY],
			'explicit status without code' => [
				new LibresignException('a text here', httpStatus: Http::STATUS_FORBIDDEN),
				Http::STATUS_FORBIDDEN,
			],
			'explicit status with a semantic code' => [
				new LibresignException('a text here', 4220, httpStatus: Http::STATUS_BAD_REQUEST),
				Http::STATUS_BAD_REQUEST,
			],
		];
	}

	public function testBeforeControllerAllowsUnauthenticatedAccessWithValidUuidWhenAttributeEnablesBypass(): void {
		$controller = new PrivateValidationBypassController('libresign', $this->request);
		$resolvedPolicy = (new ResolvedPolicy())
			->setEffectiveValue(true);

		$this->userSession
			->expects($this->once())
			->method('isLoggedIn')
			->willReturn(false);

		$this->policyService
			->expects($this->once())
			->method('resolve')
			->with(ValidationAccessPolicy::KEY)
			->willReturn($resolvedPolicy);

		$this->request
			->expects($this->once())
			->method('getParam')
			->willReturnCallback(fn (string $key, $default = null) => match ($key) {
				'uuid' => 'valid-uuid',
				default => $default,
			});

		$this->request
			->expects($this->once())
			->method('getHeader')
			->with('libresign-sign-request-uuid')
			->willReturn('');

		$this->signRequestMapper
			->expects($this->once())
			->method('getByUuid')
			->with('valid-uuid')
			->willReturn($this->createStub(SignRequest::class));

		$injectionMiddleware = $this->getInjectionMiddleware();
		$injectionMiddleware->beforeController($controller, 'sign');

		$this->addToAssertionCount(1);
	}

	public function testBeforeControllerRedirectsUnauthenticatedAccessWhenAttributeDoesNotEnableBypass(): void {
		$controller = new PrivateValidationProtectedController('libresign', $this->request);
		$resolvedPolicy = (new ResolvedPolicy())
			->setEffectiveValue(true);

		$this->userSession
			->expects($this->once())
			->method('isLoggedIn')
			->willReturn(false);

		$this->policyService
			->expects($this->once())
			->method('resolve')
			->with(ValidationAccessPolicy::KEY)
			->willReturn($resolvedPolicy);

		$this->request
			->expects($this->once())
			->method('getRawPathInfo')
			->willReturn('/apps/libresign/validation/valid-uuid');

		$this->l10n
			->expects($this->once())
			->method('t')
			->with('You are not logged in. Please log in.')
			->willReturn('You are not logged in. Please log in.');

		$this->urlGenerator
			->expects($this->once())
			->method('linkToRoute')
			->with('core.login.showLoginForm', [
				'redirect_url' => '/apps/libresign/validation/valid-uuid',
			])
			->willReturn('/index.php/login?redirect_url=/apps/libresign/validation/valid-uuid');

		$this->signRequestMapper
			->expects($this->never())
			->method('getByUuid');

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(Http::STATUS_UNAUTHORIZED);

		$injectionMiddleware = $this->getInjectionMiddleware();
		$injectionMiddleware->beforeController($controller, 'validation');
	}

	#[DataProvider('provideParticipantOfFileScenarios')]
	public function testPrivateFileRequiresSignRequestOfThatFile(mixed $signRequestUuid, bool $canAccess, bool $isAllowed): void {
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->policyService->expects($this->atLeastOnce())->method('resolve')
			->with(ValidationAccessPolicy::KEY)
			->willReturn((new ResolvedPolicy())->setEffectiveValue(true));
		$this->request->method('getParam')
			->willReturnCallback(fn (string $key, $default = null) => match ($key) {
				'uuid' => 'file-uuid',
				'signRequestUuid' => $signRequestUuid,
				default => $default,
			});
		$fileAccessService = $this->createMock(FileAccessService::class);
		$fileAccessService->expects(is_string($signRequestUuid) ? $this->once() : $this->never())
			->method('signRequestCanAccessFile')
			->with($signRequestUuid, 'file-uuid')
			->willReturn($canAccess);
		$this->fileAccessService = $fileAccessService;
		$this->l10n->method('t')->willReturnArgument(0);

		if (!$isAllowed) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionCode(Http::STATUS_UNAUTHORIZED);
		}

		$this->getInjectionMiddleware()->beforeController(
			new PrivateValidationParticipantController('libresign', $this->request),
			'getPdf',
		);

		$this->addToAssertionCount(1);
	}

	public static function provideParticipantOfFileScenarios(): array {
		return [
			'participant of the file' => ['sign-request-uuid', true, true],
			'participant of another file' => ['other-sign-request-uuid', false, false],
			'file UUID alone' => [null, false, false],
			'not a string' => [['sign-request-uuid'], false, false],
		];
	}

	public function testBeforeControllerRedirectsProtectedValidationPathWithoutResolvedRouteName(): void {
		$controller = new PrivateValidationFallbackProtectedController('libresign', $this->request);
		$resolvedPolicy = (new ResolvedPolicy())
			->setEffectiveValue(true);

		$this->userSession
			->expects($this->once())
			->method('isLoggedIn')
			->willReturn(false);

		$this->policyService
			->expects($this->once())
			->method('resolve')
			->with(ValidationAccessPolicy::KEY)
			->willReturn($resolvedPolicy);

		$this->request
			->expects($this->once())
			->method('getRawPathInfo')
			->willReturn('/apps/libresign/validation/fakeuuid-6037-47be-9d9e-3d90b9d0a3ea');

		$this->l10n
			->expects($this->once())
			->method('t')
			->with('You are not logged in. Please log in.')
			->willReturn('You are not logged in. Please log in.');

		$this->urlGenerator
			->expects($this->once())
			->method('linkToRoute')
			->with('core.login.showLoginForm', [
				'redirect_url' => '/apps/libresign/validation/fakeuuid-6037-47be-9d9e-3d90b9d0a3ea',
			])
			->willReturn('/index.php/login?redirect_url=/apps/libresign/validation/fakeuuid-6037-47be-9d9e-3d90b9d0a3ea');

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(Http::STATUS_UNAUTHORIZED);

		$injectionMiddleware = $this->getInjectionMiddleware();
		$injectionMiddleware->beforeController($controller, 'show');
	}
}
