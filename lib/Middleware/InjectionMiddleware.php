<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Middleware;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Controller\AEnvironmentAwareOCSController;
use OCA\Libresign\Controller\AEnvironmentPageAwareController;
use OCA\Libresign\Controller\ISignatureUuid;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Middleware\Attribute\CanSignRequestUuid;
use OCA\Libresign\Middleware\Attribute\PrivateValidation;
use OCA\Libresign\Middleware\Attribute\RequireFileAccess;
use OCA\Libresign\Middleware\Attribute\RequireManager;
use OCA\Libresign\Middleware\Attribute\RequireParticipantUuid;
use OCA\Libresign\Middleware\Attribute\RequireSetupOk;
use OCA\Libresign\Middleware\Attribute\RequireSigner;
use OCA\Libresign\Middleware\Attribute\RequireSignerUuid;
use OCA\Libresign\Middleware\Attribute\RequireSignRequestUuid;
use OCA\Libresign\Service\FileAccessService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ValidationAccess\ValidationAccessPolicy;
use OCA\Libresign\Service\UuidResolverService;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;

class InjectionMiddleware extends Middleware {
	/** Statuses that a response built from an exception can have */
	private const array EXCEPTION_STATUSES = [
		Http::STATUS_SEE_OTHER,
		Http::STATUS_BAD_REQUEST,
		Http::STATUS_UNAUTHORIZED,
		Http::STATUS_PAYMENT_REQUIRED,
		Http::STATUS_FORBIDDEN,
		Http::STATUS_NOT_FOUND,
		Http::STATUS_METHOD_NOT_ALLOWED,
		Http::STATUS_NOT_ACCEPTABLE,
		Http::STATUS_PROXY_AUTHENTICATION_REQUIRED,
		Http::STATUS_REQUEST_TIMEOUT,
		Http::STATUS_CONFLICT,
		Http::STATUS_GONE,
		Http::STATUS_LENGTH_REQUIRED,
		Http::STATUS_PRECONDITION_FAILED,
		Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
		Http::STATUS_REQUEST_URI_TOO_LONG,
		Http::STATUS_UNSUPPORTED_MEDIA_TYPE,
		Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE,
		Http::STATUS_EXPECTATION_FAILED,
		Http::STATUS_IM_A_TEAPOT,
		Http::STATUS_UNPROCESSABLE_ENTITY,
		Http::STATUS_LOCKED,
		Http::STATUS_FAILED_DEPENDENCY,
		Http::STATUS_UPGRADE_REQUIRED,
		Http::STATUS_PRECONDITION_REQUIRED,
		Http::STATUS_TOO_MANY_REQUESTS,
		Http::STATUS_REQUEST_HEADER_FIELDS_TOO_LARGE,
		Http::STATUS_INTERNAL_SERVER_ERROR,
		Http::STATUS_NOT_IMPLEMENTED,
		Http::STATUS_BAD_GATEWAY,
		Http::STATUS_SERVICE_UNAVAILABLE,
		Http::STATUS_GATEWAY_TIMEOUT,
		Http::STATUS_HTTP_VERSION_NOT_SUPPORTED,
		Http::STATUS_VARIANT_ALSO_NEGOTIATES,
		Http::STATUS_INSUFFICIENT_STORAGE,
		Http::STATUS_LOOP_DETECTED,
		Http::STATUS_BANDWIDTH_LIMIT_EXCEEDED,
		Http::STATUS_NOT_EXTENDED,
		Http::STATUS_NETWORK_AUTHENTICATION_REQUIRED,
	];

	private ?bool $isLoggedIn = null;
	private ?bool $isValidationUrlPrivate = null;

	public function __construct(
		private IRequest $request,
		private ISession $session,
		private IUserSession $userSession,
		private SigningRequestValidator $signingRequestValidator,
		private SignerValidator $signerValidator,
		private SignRequestMapper $signRequestMapper,
		private CertificateEngineFactory $certificateEngineFactory,
		private FileMapper $fileMapper,
		private IInitialState $initialState,
		private FileAccessService $fileAccessService,
		private UuidResolverService $uuidResolverService,
		private PolicyService $policyService,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		protected ?string $userId,
	) {
	}

	/**
	 * @throws \Exception
	 */
	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		$this->isLoggedIn = null;
		$this->isValidationUrlPrivate = null;

		if ($controller instanceof AEnvironmentAwareOCSController) {
			$apiVersion = $this->request->getParam('apiVersion');
			/** @var AEnvironmentAwareOCSController $controller */
			$controller->setAPIVersion((int)substr((string)$apiVersion, 1));
		}

		$reflectionMethod = new \ReflectionMethod($controller, $methodName);

		if (!empty($reflectionMethod->getAttributes(RequireManager::class))) {
			$this->getLoggedIn();
		}

		if (!empty($reflectionMethod->getAttributes(RequireSigner::class))) {
			$this->requireSigner();
		}
		if (!empty($reflectionMethod->getAttributes(RequireSignerUuid::class))) {
			$this->requireSignerUuid();
		}
		$this->requireSetupOk($reflectionMethod);
		$this->privateValidation($reflectionMethod);

		if (!empty($reflectionMethod->getAttributes(RequireFileAccess::class))) {
			$this->requireFileAccess($reflectionMethod);
		}

		$this->handleUuid($controller, $reflectionMethod);
	}

	private function privateValidation(\ReflectionMethod $reflectionMethod): void {
		$attributes = $reflectionMethod->getAttributes(PrivateValidation::class);
		if ($attributes === []) {
			return;
		}

		/** @var PrivateValidation $privateValidation */
		$privateValidation = current($attributes)->newInstance();
		if ($this->isLoggedIn() || !$this->isValidationUrlPrivate()) {
			return;
		}

		if ($privateValidation->allowParticipantOfFile() && $this->isParticipantOfRequestedFile()) {
			return;
		}

		if (!$privateValidation->allowValidSignRequestUuid()) {
			$this->throwPrivateValidationRedirect($this->request->getRawPathInfo());
		}

		$uuid = $this->getUuidFromRequest();
		if ($uuid) {
			try {
				$this->signRequestMapper->getByUuid($uuid);
				return; // sign-request UUID is valid, allow access
			} catch (\Throwable) {
			}

			try {
				$this->fileMapper->getByUuid($uuid);
				return; // file UUID is valid, allow access
			} catch (\Throwable) {
			}
		}
		$this->throwPrivateValidationRedirect($this->request->getRawPathInfo());
	}

	private function isLoggedIn(): bool {
		$this->isLoggedIn ??= $this->userSession->isLoggedIn();
		return $this->isLoggedIn;
	}

	private function isValidationUrlPrivate(): bool {
		$this->isValidationUrlPrivate ??= $this->policyService
			->resolve(ValidationAccessPolicy::KEY)
			->getEffectiveValueAsBool();

		return $this->isValidationUrlPrivate;
	}

	private function throwPrivateValidationRedirect(?string $redirectUrl): void {
		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_REDIRECT,
			// TRANSLATORS Error shown to anonymous users when a private validation URL requires authentication before continuing.
			'errors' => [$this->l10n->t('You are not logged in. Please log in.')],
			'redirect' => $this->urlGenerator->linkToRoute('core.login.showLoginForm', [
				'redirect_url' => $redirectUrl,
			]),
		]), Http::STATUS_UNAUTHORIZED);
	}

	private function handleUuid(Controller $controller, \ReflectionMethod $reflectionMethod): void {
		if (!$controller instanceof ISignatureUuid) {
			return;
		}

		$uuid = $this->getUuidFromRequest();
		$this->maintainSessionConsistencyWithUuid($uuid);

		if (!empty($reflectionMethod->getAttributes(CanSignRequestUuid::class))) {
			/** @var AEnvironmentPageAwareController $controller */
			$controller->validateRenewSigner(
				uuid: $uuid,
			);
			/** @var AEnvironmentPageAwareController $controller */
			$controller->loadNextcloudFileFromUuid(
				uuid: $uuid,
			);
		}

		if (!empty($reflectionMethod->getAttributes(RequireSignRequestUuid::class))) {
			$attribute = current($reflectionMethod->getAttributes(RequireSignRequestUuid::class));
			/** @var RequireSignRequestUuid $requirement */
			$requirement = $attribute->newInstance();
			$this->redirectSignedToValidationIfNeeded($requirement);
			$this->authorizeRequiredUuid(
				controller: $controller,
				reflectionMethod: $reflectionMethod,
				uuid: $uuid,
				skipIfAuthenticated: $requirement->skipIfAuthenticated(),
				allowIdDocs: $requirement->allowIdDocs(),
				validateUuid: static function (string $uuid) use ($controller): void {
					$controller->validateSignRequestUuid(uuid: $uuid);
				},
			);
		}

		if (!empty($reflectionMethod->getAttributes(RequireParticipantUuid::class))) {
			$attribute = current($reflectionMethod->getAttributes(RequireParticipantUuid::class));
			/** @var RequireParticipantUuid $requirement */
			$requirement = $attribute->newInstance();
			$this->authorizeRequiredUuid(
				controller: $controller,
				reflectionMethod: $reflectionMethod,
				uuid: $uuid,
				skipIfAuthenticated: $requirement->skipIfAuthenticated(),
				allowIdDocs: $requirement->allowIdDocs(),
				validateUuid: static function (string $uuid) use ($controller): void {
					$controller->validateParticipantUuid(uuid: $uuid);
				},
			);
		}
	}

	/**
	 * @param callable(string): void $validateUuid
	 */
	private function authorizeRequiredUuid(
		ISignatureUuid $controller,
		\ReflectionMethod $reflectionMethod,
		string $uuid,
		bool $skipIfAuthenticated,
		bool $allowIdDocs,
		callable $validateUuid,
	): void {
		if ($this->shouldForcePrivateValidationRedirect($reflectionMethod)) {
			$this->throwPrivateValidationRedirect($this->request->getRawPathInfo());
		}

		$user = $this->userSession->getUser();
		$isIdDocApproval = $allowIdDocs && $this->request->getParam('idDocApproval') === 'true';

		if ($skipIfAuthenticated && $user instanceof IUser) {
			return;
		}

		if ($isIdDocApproval) {
			$resolution = $this->uuidResolverService->resolveUuidForUser($uuid, $user);
			/** @var AEnvironmentPageAwareController $controller */
			$controller->loadIdDocApprovalFromResolution($resolution);
			return;
		}

		$validateUuid($uuid);
		$controller->loadNextcloudFileFromUuid(uuid: $uuid);
	}

	private function shouldForcePrivateValidationRedirect(\ReflectionMethod $reflectionMethod): bool {
		$attributes = $reflectionMethod->getAttributes(PrivateValidation::class);
		if ($attributes === []) {
			return false;
		}

		if ($this->isLoggedIn() || !$this->isValidationUrlPrivate()) {
			return false;
		}

		/** @var PrivateValidation $privateValidation */
		$privateValidation = current($attributes)->newInstance();
		return !$privateValidation->allowValidSignRequestUuid();
	}

	private function isParticipantOfRequestedFile(): bool {
		$signRequestUuid = $this->request->getParam('signRequestUuid');
		$fileUuid = $this->request->getParam('uuid');

		return is_string($signRequestUuid) && is_string($fileUuid)
			&& $this->fileAccessService->signRequestCanAccessFile($signRequestUuid, $fileUuid);
	}

	private function getUuidFromRequest(): ?string {
		return $this->request->getParam('uuid', $this->request->getHeader('libresign-sign-request-uuid'));
	}

	/**
	 * Maintain session consistency when sign request UUID is provided
	 *
	 * For unauthenticated requests with a sign request UUID header,
	 * store the UUID in the session to ensure consistent session ID
	 * across multiple HTTP requests. Each request without authentication
	 * would otherwise create a new session ID, causing data lookup failures.
	 *
	 * @param string|null $uuid The sign request UUID from request header
	 */
	private function maintainSessionConsistencyWithUuid(?string $uuid): void {
		if ($uuid && !($this->userSession->getUser() instanceof IUser)) {
			if ($this->session->get('libresign-uuid') !== $uuid) {
				$this->session->set('libresign-uuid', $uuid);
			}
		}
	}

	private function getLoggedIn(): void {
		$user = $this->userSession->getUser();
		if (!$user instanceof IUser) {
			// TRANSLATORS Error shown when an anonymous user tries to create a signature request, an action allowed only for authenticated users with permission.
			throw new \Exception($this->l10n->t('You are not allowed to create signature requests'), Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$this->signingRequestValidator->canRequestSign($user);
	}

	private function requireSigner(): void {
		$uuid = $this->getUuidFromRequest();

		try {
			$user = $this->userSession->getUser();
			$isIdDocApproval = $this->request->getParam('idDocApproval') === 'true';

			if ($isIdDocApproval) {
				$this->uuidResolverService->resolveUuidForUser($uuid, $user);
			} else {
				$this->signerValidator->validateSigner($uuid, $user);
			}
		} catch (LibresignException $e) {
			throw new LibresignException($e->getMessage(), previous: $e);
		}
	}

	private function requireSignerUuid(): void {
		$uuid = $this->getUuidFromRequest();

		try {
			$this->signerValidator->validateSignerUuid($uuid);
		} catch (LibresignException $e) {
			throw new LibresignException($e->getMessage(), previous: $e);
		}
	}

	private function requireFileAccess(\ReflectionMethod $reflectionMethod): void {
		$attributes = $reflectionMethod->getAttributes(RequireFileAccess::class);
		$attribute = current($attributes);
		/** @var RequireFileAccess $requirement */
		$requirement = $attribute->newInstance();

		$identifier = $requirement->getIdentifier();

		try {
			$hasAccess = match ($identifier) {
				'nodeId' => $this->fileAccessService->userCanAccessFileByNodeId((int)$this->request->getParam('nodeId', -1)),
				'fileId' => $this->fileAccessService->userCanAccessFileById((int)$this->request->getParam('fileId', -1)),
				default => throw new \InvalidArgumentException('Unsupported file access identifier: ' . $identifier),
			};
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_DO_NOTHING,
				'errors' => [],
			]), Http::STATUS_NOT_FOUND);
		}

		if ($hasAccess) {
			return;
		}

		throw new LibresignException(json_encode([]), Http::STATUS_FORBIDDEN);
	}

	private function redirectSignedToValidationIfNeeded(RequireSignRequestUuid $requirement): void {
		if (!$requirement->redirectIfSignedToValidation()) {
			return;
		}

		$uuid = $this->getUuidFromRequest();
		if (!$uuid) {
			return;
		}

		try {
			$signRequest = $this->signRequestMapper->getByUuid($uuid);
			if ($signRequest->getStatusEnum() !== SignRequestStatus::SIGNED && !$signRequest->isObserver()) {
				return;
			}
			$file = $this->fileMapper->getById($signRequest->getFileId());
			$fileUuid = $file->getUuid();
		} catch (\Throwable) {
			return;
		}

		$path = $this->request->getRawPathInfo();
		$redirectUrl = str_contains($path, '/p/')
			? $this->urlGenerator->linkToRouteAbsolute('libresign.page.validationFilePublic', [
				'uuid' => $fileUuid,
			])
			: $this->urlGenerator->linkToRouteAbsolute('libresign.page.indexFPath', [
				'path' => 'validation/' . $fileUuid,
			]);

		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_REDIRECT,
			'redirect' => $redirectUrl,
		]), Http::STATUS_SEE_OTHER);
	}

	private function requireSetupOk(\ReflectionMethod $reflectionMethod): void {
		$attribute = $reflectionMethod->getAttributes(RequireSetupOk::class);
		if ($attribute === []) {
			return;
		}
		$attribute = current($attribute);
		if (!$this->certificateEngineFactory->getEngine()->isSetupOk()) {
			$requireSetupOk = $attribute->newInstance();
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_INCOMPLETE_SETUP,
				'template' => $requireSetupOk->getTemplate(),
			]));
		}
	}

	/**
	 * @param Controller $controller
	 * @param string $methodName
	 * @return Response<Http::STATUS_*, array<string, mixed>>
	 * @throws \Exception
	 */
	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (str_contains($this->request->getHeader('Accept'), 'html')) {
			if (!$exception instanceof LibresignException) {
				$this->logger->error('Unexpected exception in LibreSign middleware', [
					'exception' => $exception,
					'app' => Application::APP_ID,
				]);
			}

			$template = 'external';
			if ($this->isJson($exception->getMessage())) {
				$settings = json_decode($exception->getMessage(), true);
				if (isset($settings['action']) && $settings['action'] === JSActions::ACTION_REDIRECT && isset($settings['redirect'])) {
					if (isset($settings['errors'])) {
						$this->session->set('loginMessages', [
							[], $settings['errors'],
						]);
					}
					return new RedirectResponse($settings['redirect']);
				}
				foreach ($settings as $key => $value) {
					if ($key === 'template') {
						$template = $value;
						continue;
					}
					$this->initialState->provideInitialState($key, $value);
				}
			} else {
				$this->initialState->provideInitialState('error', ['message' => $exception->getMessage()]);
			}

			Util::addScript(Application::APP_ID, 'libresign-' . $template);
			Util::addStyle(Application::APP_ID, 'libresign-' . $template);
			$response = new TemplateResponse(
				appName: Application::APP_ID,
				templateName: $template,
				renderAs: $this->getRenderAsFromTemplate($template),
				status: $this->getStatusCodeFromException($exception)
			);

			$policy = new ContentSecurityPolicy();
			$policy->addAllowedFrameDomain("'self'");
			$response->setContentSecurityPolicy($policy);
			return $response;
		}
		if ($exception instanceof LibresignException) {
			if ($this->isJson($exception->getMessage())) {
				$body = json_decode($exception->getMessage());
			} else {
				$body = [
					'message' => $exception->getMessage(),
				];
			}
			if ($controller instanceof \OCP\AppFramework\OCSController) {
				$format = $this->request->getParam('format');

				// if none is given try the first Accept header
				if ($format === null) {
					$headers = $this->request->getHeader('Accept');
					$format = $controller->getResponderByHTTPHeader($headers, 'json');
				}

				$response = new DataResponse(
					data: $body,
					statusCode: $this->getStatusCodeFromException($exception)
				);
				if ($format !== null) {
					$response = $controller->buildResponse($response, $format);
				} else {
					$response = $controller->buildResponse($response);
				}
			} else {
				$response = new JSONResponse(
					data: $body,
					statusCode: $this->getStatusCodeFromException($exception)
				);
			}
			return $response;
		}

		throw $exception;
	}

	private function getRenderAsFromTemplate(string $template): string {
		if ($template === 'external') {
			return TemplateResponse::RENDER_AS_BASE;
		}
		return TemplateResponse::RENDER_AS_USER;
	}

	/**
	 * The code of an exception is not always an HTTP status.
	 *
	 * @return Http::STATUS_*
	 */
	private function getStatusCodeFromException(\Exception $exception): int {
		$status = $exception instanceof LibresignException
			? $exception->getHttpStatus()
			: (int)$exception->getCode();

		return in_array($status, self::EXCEPTION_STATUSES, true)
			? $status
			: Http::STATUS_UNPROCESSABLE_ENTITY;
	}

	protected function isJson(string $string): bool {
		json_decode($string);
		return json_last_error() === JSON_ERROR_NONE;
	}
}
