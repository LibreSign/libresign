<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller;

use Exception;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\IdDocsUploadValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Middleware\Attribute\RequireSignRequestUuid;
use OCA\Libresign\Service\IdDoc\IdDocRejectionService;
use OCA\Libresign\Service\IdDoc\IdDocsService;
use OCA\Libresign\Service\SignFileService;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\RequestHeader;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type LibresignActionErrorResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocFile from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocs from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocsApprovalListResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocsListResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocsUploadErrorResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignMessageResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignMessagesResponse from \OCA\Libresign\ResponseDefinitions
 */
class IdDocsController extends AEnvironmentAwareOCSController implements ISignatureUuid {
	use LibresignTrait;
	public function __construct(
		IRequest $request,
		protected SignFileService $signFileService,
		protected IL10N $l10n,
		protected IdDocsService $idDocsService,
		protected IdDocRejectionService $rejectionService,
		protected IUserSession $userSession,
		protected IdentityDocumentValidator $identityDocumentValidator,
		protected LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Add identification documents to user profile
	 *
	 * @param list<LibresignIdDocs> $files The list of files to add to profile
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, LibresignIdDocsUploadErrorResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignActionErrorResponse, array{}>
	 *
	 * 200: Certificate saved with success
	 * 401: No file provided or other problem with provided file
	 * 404: The sign request UUID is malformed or unknown
	 */
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequestHeader(name: 'libresign-sign-request-uuid', description: 'The UUID of the sign request, used to identify the request', indirect: true)]
	#[RequireSignRequestUuid(skipIfAuthenticated: true)]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/id-docs', requirements: ['apiVersion' => '(v1)'])]
	public function addFiles(array $files): DataResponse {
		try {
			if ($user = $this->userSession->getUser()) {
				$this->idDocsService->addIdDocs($files, $user);
			} elseif (($signRequest = $this->getSignRequestEntity()) instanceof SignRequest) {
				$this->idDocsService->addFilesToDocumentFolder($files, $signRequest);
			} else {
				throw new Exception('Invalid data');
			}
			return new DataResponse();
		} catch (\Exception $exception) {
			$exceptionData = $exception instanceof IdDocsUploadValidationException
				? json_decode($exception->getMessage())
				: null;
			if (is_object($exceptionData)
				&& isset($exceptionData->file, $exceptionData->message)
				&& is_int($exceptionData->file)
				&& is_string($exceptionData->message)
				&& in_array($exceptionData->type ?? 'danger', ['info', 'warning', 'danger'], true)) {
				$message = [
					'file' => $exceptionData->file,
					'type' => $exceptionData->type ?? 'danger',
					'message' => $exceptionData->message
				];
			} else {
				$this->logger->error('Failed to upload identity document', [
					'exception' => $exception,
				]);
				$message = [
					'file' => null,
					'type' => 'danger',
					// TRANSLATORS Generic error shown when uploading identity documents fails unexpectedly.
					'message' => $this->l10n->t('Unable to upload identification document.'),
				];
			}
			return new DataResponse(
				$message,
				Http::STATUS_UNAUTHORIZED
			);
		}
	}

	/**
	 * Delete file from account
	 *
	 * @param int $nodeId the nodeId of file to be delete
	 * @param string|null $uuid Sign request UUID for unauthenticated access
	 *
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, LibresignMessagesResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignActionErrorResponse, array{}>
	 *
	 * 200: File deleted with success
	 * 401: Failure to delete file from account
	 * 404: The sign request UUID is malformed or unknown
	 */
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequestHeader(name: 'libresign-sign-request-uuid', description: 'The UUID of the sign request, used to identify the request', indirect: true)]
	#[RequireSignRequestUuid(skipIfAuthenticated: true)]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/{apiVersion}/id-docs/{nodeId}', requirements: ['apiVersion' => '(v1)'])]
	public function delete(int $nodeId, ?string $uuid = null): DataResponse {
		try {
			if ($user = $this->userSession->getUser()) {
				$this->idDocsService->deleteIdDoc($nodeId, $user);
			} elseif (($signRequest = $this->getSignRequestEntity()) instanceof SignRequest) {
				$this->idDocsService->deleteIdDocBySignRequest($nodeId, $signRequest);
			} else {
				throw new Exception('Invalid data');
			}
			return new DataResponse();
		} catch (\Exception $exception) {
			return new DataResponse(
				[
					'messages' => [
						$exception->getMessage(),
					],
				],
				Http::STATUS_UNAUTHORIZED,
			);
		}
	}

	/**
	 * Reject a submitted identification document, preserving the decision for audit.
	 *
	 * @param int $nodeId ID of the submitted identification document node.
	 * @param string $reason Reason supplied by the authorized approver.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{rejected: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_INTERNAL_SERVER_ERROR, LibresignMessageResponse, array{}>
	 *
	 * 200: Rejection recorded; notification queued if the signer has a supported delivery channel
	 * 400: Invalid reason, unauthorized reviewer, or document already reviewed
	 * 500: Failed to process the rejection due to an unexpected server error
	 */
	#[NoAdminRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/id-docs/{nodeId}/reject', requirements: ['apiVersion' => '(v1)'])]
	public function reject(int $nodeId, string $reason): DataResponse {
		try {
			$this->rejectionService->reject($nodeId, $reason, $this->userSession->getUser());
			return new DataResponse(['rejected' => true]);
		} catch (LibresignException $exception) {
			return new DataResponse(['message' => $exception->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $exception) {
			$this->logger->error('Failed to reject identification document', ['exception' => $exception]);
			// TRANSLATORS Generic error when rejecting an identification document fails unexpectedly.
			return new DataResponse(['message' => $this->l10n->t('Unable to reject identification document.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * List files of unauthenticated account
	 *
	 * @param string|null $userId User ID to filter by
	 * @param int|null $signRequestId Sign request ID to filter by
	 * @param int|null $page the number of page to return
	 * @param int|null $length Total of elements to return
	 * @return DataResponse<Http::STATUS_OK, LibresignIdDocsListResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignMessageResponse|LibresignActionErrorResponse, array{}>
	 *
	 * 200: Certificate saved with success
	 * 404: No file provided or other problem with provided file, or the sign request UUID is malformed or unknown
	 */
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[NoCSRFRequired]
	#[RequestHeader(name: 'libresign-sign-request-uuid', description: 'The UUID of the sign request, used to identify the request', indirect: true)]
	#[RequireSignRequestUuid(skipIfAuthenticated: true)]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'GET', url: '/api/{apiVersion}/id-docs', requirements: ['apiVersion' => '(v1)'])]
	public function listUnauthenticatedSignerDocuments(
		?string $userId = null,
		?int $signRequestId = null,
		?int $page = null,
		?int $length = null,
	): DataResponse {
		try {
			if ($user = $this->userSession->getUser()) {
				$userId = $user->getUID();
			} elseif (($signRequest = $this->getSignRequestEntity()) instanceof SignRequest) {
				$signRequestId = $signRequest->getId();
			} elseif (!$userId && !$signRequestId) {
				throw new Exception('Invalid data');
			}

			$filter = array_filter([
				'userId' => $userId,
				'signRequestId' => $signRequestId,
			], static fn (string|int|null $var): bool => $var !== null);

			$return = $this->idDocsService->list($filter, $page, $length);
			return new DataResponse($return, Http::STATUS_OK);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage()
				],
				Http::STATUS_NOT_FOUND
			);
		}
	}

	/**
	 * List files that need to be approved
	 *
	 * @param string|null $userId User ID to filter by
	 * @param int|null $signRequestId Sign request ID to filter by
	 * @param int|null $page the number of page to return
	 * @param int|null $length Total of elements to return
	 * @param string|null $sortBy Sort field (e.g., 'owner', 'file_type', 'status')
	 * @param string|null $sortOrder Sort order (ASC or DESC)
	 * @return DataResponse<Http::STATUS_OK, LibresignIdDocsApprovalListResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignMessageResponse, array{}>
	 *
	 * 200: OK
	 * 404: Account not found
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'GET', url: '/api/{apiVersion}/id-docs/approval/list', requirements: ['apiVersion' => '(v1)'])]
	public function listToApproval(
		?string $userId = null,
		?int $signRequestId = null,
		?int $page = null,
		?int $length = null,
		?string $sortBy = null,
		?string $sortOrder = null,
	): DataResponse {
		try {
			$this->identityDocumentValidator->userCanApproveValidationDocuments($this->userSession->getUser());
			$filter = array_filter([
				'userId' => $userId,
				'signRequestId' => $signRequestId,
			], static fn (string|int|null $var): bool => $var !== null);
			$sort = [];
			if ($sortBy !== null) {
				$sort[$sortBy] = $sortOrder ?? 'DESC';
			}
			$return = $this->idDocsService->list($filter, $page, $length, $sort, includeReviewer: true);
			return new DataResponse($return, Http::STATUS_OK);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage()
				],
				Http::STATUS_NOT_FOUND
			);
		}
	}
}
