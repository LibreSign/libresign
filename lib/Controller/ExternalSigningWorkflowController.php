<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Exception\ExternalSigningFooterFailedException;
use OCA\Libresign\Exception\ExternalSigningInvalidCodeException;
use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Exception\ExternalSigningProviderUnavailableException;
use OCA\Libresign\Exception\ExternalSigningStampTextUnsupportedException;
use OCA\Libresign\Exception\ExternalSigningStampUnusableException;
use OCA\Libresign\Exception\ExternalSigningStorageLimitException;
use OCA\Libresign\Exception\ExternalSigningTimestampNotReadyException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureMissingException;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureOutdatedException;
use OCA\Libresign\ResponseDefinitions;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\Workflow;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\Bruteforce\IThrottler;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type LibresignErrorResponse from ResponseDefinitions
 * @psalm-import-type LibresignExternalSigningSession from ResponseDefinitions
 * @psalm-import-type LibresignExternalSigningAvailabilityResponse from ResponseDefinitions
 * @psalm-import-type LibresignExternalSigningStartResponse from ResponseDefinitions
 * @psalm-import-type LibresignExternalSigningStatusResponse from ResponseDefinitions
 * @psalm-import-type LibresignExternalSigningContinueResponse from ResponseDefinitions
 * @psalm-import-type LibresignSigningElement from ResponseDefinitions
 */
final class ExternalSigningWorkflowController extends AEnvironmentAwareOCSController {
	private const string CODE_THROTTLE_ACTION = 'libresign_external_signing_code';
	private const array PENDING_STATES = [
		SessionState::AUTHORIZATION_PENDING->value,
		SessionState::SIGNING_PENDING->value,
		SessionState::UNCERTAIN->value,
	];

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private ExperimentalFeaturesService $experimentalFeatures,
		private Workflow $workflow,
		private LoggerInterface $logger,
		private IThrottler $throttler,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * List the remote signing integrations, or the credentials of one integration, offered to an authorized signer
	 *
	 * @param string $uuid Signer sign request UUID
	 * @param string $method Signature method bound to the signer
	 * @param string $identifyValue Identity bound to the signer
	 * @param string $token Signer verification code, empty for an authenticated account; never sent in the URL
	 * @param string $integrationId Integration whose credentials are listed; omit to list the integrations
	 * @return DataResponse<Http::STATUS_OK, LibresignExternalSigningAvailabilityResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, LibresignErrorResponse, array{}>
	 *
	 * 200: Integrations or credentials offered to the signer
	 * 400: Invalid parameters
	 * 403: Signer authorization denied
	 * 404: External signing unavailable or request not found
	 * 409: Integration or request unavailable
	 * 500: Server error
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 10, period: 60)]
	#[UserRateLimit(limit: 30, period: 60)]
	#[BruteForceProtection(action: self::CODE_THROTTLE_ACTION)]
	#[OpenAPI(tags: ['signing'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/signing/external/{uuid}/availability', requirements: ['apiVersion' => '(v1)'])]
	public function availability(string $uuid, string $method, string $identifyValue, #[\SensitiveParameter] string $token, string $integrationId = ''): DataResponse {
		return $this->respond($uuid, fn (): array => $this->workflow->availability($uuid, $method, $identifyValue, $token, $integrationId), false);
	}

	/**
	 * Prepare the remote signature of the signing request with an offered credential
	 *
	 * @param string $uuid Signer sign request UUID
	 * @param string $method Signature method bound to the signer
	 * @param string $identifyValue Identity bound to the signer
	 * @param string $token Signer verification code, empty for an authenticated account; never sent in the URL
	 * @param string $integrationId Integration offered to the signer
	 * @param string $credentialId Credential offered by the integration
	 * @param string $attemptId Idempotency key chosen by the client; it grants no access
	 * @param string $placement Displayed field as id:page:llx:lly:urx:ury, empty when no field was displayed
	 * @param list<LibresignSigningElement> $elements Visible signature of the signer, required when the signer has a field and draws the signature
	 * @return DataResponse<Http::STATUS_OK, LibresignExternalSigningStartResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_SERVICE_UNAVAILABLE, LibresignErrorResponse, array{}>
	 *
	 * 200: Signing session prepared, or the session of the same attempt
	 * 400: Invalid parameters, credential not offered, visible signature missing, outdated, impossible to create or with text the font cannot write, footer that could not be added, preparation too large or PDF that cannot be timestamped
	 * 403: Signer authorization denied
	 * 404: External signing unavailable or request not found
	 * 409: Session, integration or document conflict
	 * 500: Server error
	 * 503: The timestamp service is not ready; nothing was prepared
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 4, period: 60)]
	#[UserRateLimit(limit: 8, period: 60)]
	#[BruteForceProtection(action: self::CODE_THROTTLE_ACTION)]
	#[OpenAPI(tags: ['signing'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/signing/external/{uuid}/sessions', requirements: ['apiVersion' => '(v1)'])]
	public function start(string $uuid, string $method, string $identifyValue, #[\SensitiveParameter] string $token,
		string $integrationId, string $credentialId, string $attemptId, array $elements = [], string $placement = ''): DataResponse {
		return $this->respond($uuid, fn (): array => ['session' => self::publicSession(
			$this->workflow->start($uuid, $method, $identifyValue, $token, $integrationId, $credentialId, $attemptId, $elements, $placement),
		)], false, true);
	}

	/**
	 * Submit a prepared signing session once, or report the result already known
	 *
	 * A pending or uncertain submission is reported and never submitted again.
	 *
	 * @param string $uuid Signer sign request UUID
	 * @param string $method Signature method bound to the signer
	 * @param string $identifyValue Identity bound to the signer
	 * @param string $token Signer verification code, empty for an authenticated account; never sent in the URL
	 * @param string $sessionId Signing session returned when it was prepared
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_ACCEPTED, LibresignExternalSigningContinueResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_SERVICE_UNAVAILABLE, LibresignErrorResponse, array{}>
	 *
	 * 200: Signed PDF published, or the session reached a final state
	 * 202: Signature pending or outcome uncertain; do not submit again
	 * 400: Invalid parameters
	 * 403: Signer authorization denied
	 * 404: External signing unavailable or session not found
	 * 409: Session, integration or document conflict
	 * 500: Server error
	 * 503: The timestamp service or the signing service is unavailable; a signature already received is kept, otherwise nothing was submitted
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 5, period: 60)]
	#[UserRateLimit(limit: 12, period: 60)]
	#[BruteForceProtection(action: self::CODE_THROTTLE_ACTION)]
	#[OpenAPI(tags: ['signing'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/signing/external/{uuid}/continue', requirements: ['apiVersion' => '(v1)'])]
	public function continue(string $uuid, string $method, string $identifyValue, #[\SensitiveParameter] string $token, string $sessionId): DataResponse {
		return $this->respond($uuid, function () use ($uuid, $method, $identifyValue, $token, $sessionId): array {
			$result = $this->workflow->continue($uuid, $method, $identifyValue, $token, $sessionId);
			return ['session' => self::publicSession($result['session']), 'publication' => $result['publication']];
		}, true, true);
	}

	/**
	 * Read the signing session of an authorized signer without signing
	 *
	 * @param string $uuid Signer sign request UUID
	 * @param string $method Signature method bound to the signer
	 * @param string $identifyValue Identity bound to the signer
	 * @param string $token Signer verification code, empty for an authenticated account; never sent in the URL
	 * @param string $sessionId Signing session to read; omit to read the current one
	 * @param string $attemptId Idempotency key of the preparation, when the session is unknown
	 * @return DataResponse<Http::STATUS_OK, LibresignExternalSigningStatusResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, LibresignErrorResponse, array{}>
	 *
	 * 200: Signing session, or null when there is none
	 * 400: Invalid parameters
	 * 403: Signer authorization denied
	 * 404: External signing unavailable or request not found
	 * 409: Integration or request unavailable
	 * 500: Server error
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[UserRateLimit(limit: 90, period: 60)]
	#[BruteForceProtection(action: self::CODE_THROTTLE_ACTION)]
	#[OpenAPI(tags: ['signing'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/signing/external/{uuid}/status', requirements: ['apiVersion' => '(v1)'])]
	public function status(string $uuid, string $method, string $identifyValue, #[\SensitiveParameter] string $token,
		string $sessionId = '', string $attemptId = ''): DataResponse {
		return $this->respond($uuid, function () use ($uuid, $method, $identifyValue, $token, $sessionId, $attemptId): array {
			$session = $this->workflow->status($uuid, $method, $identifyValue, $token, $sessionId, $attemptId);
			return ['session' => $session === null ? null : self::publicSession($session)];
		}, false);
	}

	/**
	 * @param array<string, int|string> $session
	 * @return LibresignExternalSigningSession
	 */
	private static function publicSession(array $session): array {
		return [
			'id' => (string)$session['id'],
			'status' => (string)$session['status'],
			'revision' => (int)$session['revision'],
			'integrationId' => (string)$session['integrationId'],
			'credentialId' => (string)$session['credentialId'],
			'certificateSha256' => (string)$session['certificateSha256'],
			'expiresAt' => (string)$session['expiresAt'],
		];
	}

	/**
	 * @template TData of array
	 * @template TMayBePending of bool
	 * @template TNeedsTimestamp of bool
	 * @param callable(): TData $operation
	 * @param TMayBePending $mayBePending
	 * @param TNeedsTimestamp $needsTimestamp
	 * @return DataResponse<(TMayBePending is true ? Http::STATUS_OK|Http::STATUS_ACCEPTED : Http::STATUS_OK), TData, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR|(TNeedsTimestamp is true ? Http::STATUS_SERVICE_UNAVAILABLE : Http::STATUS_INTERNAL_SERVER_ERROR), LibresignErrorResponse, array{}>
	 */
	private function respond(string $uuid, callable $operation, bool $mayBePending, bool $needsTimestamp = false): DataResponse {
		if (!$this->experimentalFeatures->isEnabled()) {
			return new DataResponse(['error' => 'External signing is not available'], Http::STATUS_NOT_FOUND);
		}
		$query = parse_url($this->request->getRequestUri(), PHP_URL_QUERY);
		if (is_string($query)) {
			parse_str($query, $parameters);
			if (array_key_exists('token', $parameters)) {
				return new DataResponse(['error' => 'Invalid external signing request'], Http::STATUS_BAD_REQUEST);
			}
		}
		if ($this->userSession->getUser() !== null && !$this->request->passesCSRFCheck()) {
			return new DataResponse(['error' => 'External signing authorization required'], Http::STATUS_FORBIDDEN);
		}
		try {
			$result = $operation();
			$pending = $mayBePending && in_array($result['session']['status'] ?? '', self::PENDING_STATES, true);
			$this->clearCodeAttempts($uuid);
			return new DataResponse($result, $pending ? Http::STATUS_ACCEPTED : Http::STATUS_OK);
		} catch (\OutOfBoundsException) {
			return new DataResponse(['error' => 'External signing request not found'], Http::STATUS_NOT_FOUND);
		} catch (ExternalSigningStorageLimitException $exception) {
			$this->logger->warning('External signing preparation exceeds the database max_allowed_packet; raise it to accept this document', [
				'requiredBytes' => $exception->requiredBytes,
				'limitBytes' => $exception->limitBytes,
			]);
			return new DataResponse(['error' => 'external_signing_preparation_too_large'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningPreparationTooLargeException) {
			return new DataResponse(['error' => 'external_signing_preparation_too_large'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningVisibleSignatureMissingException) {
			return new DataResponse(['error' => 'external_signing_visible_signature_missing'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningVisibleSignatureOutdatedException) {
			return new DataResponse(['error' => 'external_signing_visible_signature_outdated'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningStampTextUnsupportedException) {
			return new DataResponse(['error' => 'external_signing_stamp_text_unsupported'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningStampUnusableException $exception) {
			$this->logger->error('The visible signature could not be created; nothing was sent to the signing service', [
				'reason' => ($exception->getPrevious() ?? $exception)->getMessage(),
			]);
			return new DataResponse(['error' => 'external_signing_stamp_unusable'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningFooterFailedException $exception) {
			$this->logger->error('The footer could not be added to the document; nothing was sent to the signing service', [
				'reason' => ($exception->getPrevious() ?? $exception)->getMessage(),
			]);
			return new DataResponse(['error' => 'external_signing_footer_failed'], Http::STATUS_BAD_REQUEST);
		} catch (\InvalidArgumentException) {
			return new DataResponse(['error' => 'Invalid external signing request'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningInvalidCodeException) {
			$response = new DataResponse(['error' => 'external_signing_invalid_code'], Http::STATUS_FORBIDDEN);
			$response->throttle(['signRequestUuid' => $uuid]);
			return $response;
		} catch (ExternalSigningAccessDeniedException) {
			return new DataResponse(['error' => 'External signing authorization required'], Http::STATUS_FORBIDDEN);
		} catch (ExternalSigningTimestampUnavailableException $exception) {
			$this->logger->warning('The timestamp service did not return a usable document timestamp; the received signature is kept for another attempt', [
				'reason' => ($exception->getPrevious() ?? $exception)->getMessage(),
			]);
			return new DataResponse(['error' => 'external_signing_timestamp_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (ExternalSigningTimestampNotReadyException $exception) {
			$this->logger->warning('The timestamp service is not usable; nothing was sent to the signing service', [
				'reason' => ($exception->getPrevious() ?? $exception)->getMessage(),
			]);
			return new DataResponse(['error' => 'external_signing_timestamp_not_ready'], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (ExternalSigningTimestampUnsupportedException) {
			return new DataResponse(['error' => 'external_signing_timestamp_unsupported'], Http::STATUS_BAD_REQUEST);
		} catch (ExternalSigningProviderUnavailableException $exception) {
			$previous = $exception->getPrevious() ?? $exception;
			$this->logger->warning('The signing service was unavailable before the signature was submitted', ['exceptionClass' => $previous::class]);
			return new DataResponse(['error' => 'external_signing_provider_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\DomainException) {
			return new DataResponse(['error' => 'External signing request unavailable or conflicted'], Http::STATUS_CONFLICT);
		} catch (\Throwable $exception) {
			$this->logger->error('External signing request failed', ['exceptionClass' => $exception::class]);
			return new DataResponse(['error' => 'External signing temporarily unavailable'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function clearCodeAttempts(string $uuid): void {
		try {
			$this->throttler->resetDelay($this->request->getRemoteAddress(), self::CODE_THROTTLE_ACTION, ['signRequestUuid' => $uuid]);
		} catch (\Throwable $exception) {
			$this->logger->warning('Could not clear the throttled external signing code attempts', ['exceptionClass' => $exception::class]);
		}
	}
}
