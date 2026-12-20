<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Middleware\Attribute\RequireManager;
use OCA\Libresign\Service\File\FileListService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\RequestSignatureWorkflowService;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type LibresignNewFile from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignRequestPolicy from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignNewSigner from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignDetailedFile from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignDetailedFileResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignActionErrorResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignMessageResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignFolderSettings from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignSettings from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignVisibleElement from \OCA\Libresign\ResponseDefinitions
 */
class RequestSignatureController extends AEnvironmentAwareOCSController {
	public function __construct(
		IRequest $request,
		protected IL10N $l10n,
		protected IUserSession $userSession,
		protected FileListService $fileListService,
		protected SigningRequestValidator $signingRequestValidator,
		protected RequestSignatureService $requestSignatureService,
		private RequestSignatureWorkflowService $requestSignatureWorkflowService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Preview participants from a UTF-8 CSV without changing the draft
	 * @param string $uuid Existing draft document UUID
	 * @param string $csv CSV content with email and optional name and role headers
	 * @return DataResponse<Http::STATUS_OK, array{rows: list<array{record: int, signer: array{identifyMethods: list<array{method: string, value: string}>, displayName: string, participantRole: string}, errors: list<string>}>}, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse, array{}>
	 *
	 * 200: Validated preview
	 * 422: Invalid input or draft
	 */
	#[NoAdminRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/request-signature/{uuid}/csv/preview', requirements: ['apiVersion' => '(v1)'])]
	public function previewCsvParticipants(string $uuid, string $csv): DataResponse {
		try {
			$user = $this->userSession->getUser();
			if ($user === null) {
				throw new LibresignException('Authentication required');
			}
			return new DataResponse($this->requestSignatureWorkflowService->previewCsvParticipants($user, $uuid, $csv));
		} catch (LibresignException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * Explicitly import selected CSV data records into the current draft
	 * @param string $uuid Existing draft document UUID
	 * @param string $csv Original CSV content, revalidated on import
	 * @param list<int> $records One-based data record numbers to import
	 * @return DataResponse<Http::STATUS_OK, LibresignDetailedFileResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse, array{}>
	 *
	 * 200: Updated draft, without invitations
	 * 422: Invalid input or draft
	 */
	#[NoAdminRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/request-signature/{uuid}/csv/import', requirements: ['apiVersion' => '(v1)'])]
	public function importCsvParticipants(string $uuid, string $csv, array $records): DataResponse {
		try {
			$user = $this->userSession->getUser();
			if ($user === null) {
				throw new LibresignException('Authentication required');
			}
			$file = $this->requestSignatureWorkflowService->importCsvParticipants($user, $uuid, $csv, $records);
			return new DataResponse($this->fileListService->formatFileWithChildren($file, [], $user));
		} catch (LibresignException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * Request signature
	 *
	 * Request that a file be signed by a list of signers.
	 * Each signer in the signers array can optionally include a 'signingOrder' field
	 * to control the order of signatures when ordered signing flow is enabled.
	 * The returned `data` always includes `filesCount` and `files`.
	 * For `nodeType=file`, `filesCount=1` and `files` contains the current file.
	 * For `nodeType=envelope`, `files` contains envelope child files.
	 *
	 * @param list<LibresignNewSigner> $signers Collection of signers who must sign the document. Use identifyMethods as the canonical format. Other supported fields: displayName, description, notify, signingOrder, status, deviceGeolocationRequired
	 * @param string $name The name of file to sign
	 * @param LibresignFolderSettings $settings Settings to define how and where the file should be stored
	 * @param LibresignNewFile $file File object. Supports nodeId (a non-negative integer or its canonical decimal string, as Nextcloud node ids can exceed a JavaScript number), url, base64 or path.
	 * @param list<LibresignNewFile> $files Multiple files to create an envelope (optional, use either file or files). Each file supports nodeId, url, base64 or path.
	 * @param integer|null $status Numeric code of status * 0 - no signers * 1 - signed * 2 - pending
	 * @param LibresignRequestPolicy|null $policy Structured policy payload with request-level overrides and active context.
	 * @return DataResponse<Http::STATUS_OK, LibresignDetailedFileResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse|LibresignActionErrorResponse, array{}>
	 *
	 * 200: OK
	 * 422: Unauthorized
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/request-signature', requirements: ['apiVersion' => '(v1)'])]
	public function requestSignature(
		array $signers = [],
		string $name = '',
		array $settings = [],
		array $file = [],
		array $files = [],
		?int $status = 1,
		?array $policy = null,
	): DataResponse {
		try {
			$user = $this->userSession->getUser();
			$result = $this->requestSignatureWorkflowService->createRequest(
				$user,
				$file,
				$files,
				$name,
				$settings,
				$signers,
				$status,
				$policy,
			);

			$fileData = $this->fileListService->formatFileWithChildren($result['file'], $result['children'], $user);
			return new DataResponse($fileData, Http::STATUS_OK);
		} catch (LibresignException $e) {
			$errorMessage = $e->getMessage();
			$decoded = json_decode($errorMessage, true);
			if (json_last_error() === JSON_ERROR_NONE && isset($decoded['errors'])) {
				$errorMessage = $decoded['errors'][0]['message'] ?? $errorMessage;
			}
			return new DataResponse(
				[
					'message' => $errorMessage,
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		} catch (\Throwable $th) {
			$errorMessage = $th->getMessage();
			return new DataResponse(
				[
					'message' => $errorMessage,
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}
	}

	/**
	 * Updates signatures data
	 *
	 * It is necessary to inform the UUID of the file and a list of signers.
	 *
	 * @param list<LibresignNewSigner>|null $signers Collection of signers who must sign the document. Use identifyMethods as the canonical format.
	 * @param string|null $uuid UUID of sign request. The signer UUID is what the person receives via email when asked to sign. This is not the file UUID.
	 * @param list<LibresignVisibleElement>|null $visibleElements Visible elements on document
	 * @param LibresignNewFile|null $file File object. Supports nodeId (a non-negative integer or its canonical decimal string), url, base64 or path when creating a new request.
	 * @param integer|null $status Numeric code of status * 0 - no signers * 1 - signed * 2 - pending
	 * @param LibresignRequestPolicy|null $policy Structured policy payload with request-level overrides and active context.
	 * @param string|null $name The name of file to sign
	 * @param LibresignFolderSettings $settings Settings to define how and where the file should be stored
	 * @param list<LibresignNewFile> $files Multiple files to create an envelope (optional, use either file or files). Each file supports nodeId, url, base64 or path.
	 * @return DataResponse<Http::STATUS_OK, LibresignDetailedFileResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse|LibresignActionErrorResponse, array{}>
	 *
	 * 200: OK
	 * 422: Unauthorized
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'PATCH', url: '/api/{apiVersion}/request-signature', requirements: ['apiVersion' => '(v1)'])]
	public function updateSignatureRequest(
		?array $signers = [],
		?string $uuid = null,
		?array $visibleElements = null,
		?array $file = null,
		?int $status = null,
		?array $policy = null,
		?string $name = null,
		array $settings = [],
		array $files = [],
	): DataResponse {
		try {
			$user = $this->userSession->getUser();
			$signers = is_array($signers) ? $signers : [];
			$file = is_array($file) ? $file : [];

			if (empty($uuid)) {
				$result = $this->requestSignatureWorkflowService->createRequest(
					$user,
					$file,
					$files,
					$name,
					$settings,
					$signers,
					$status,
					$policy,
					$visibleElements
				);

				$fileData = $this->fileListService->formatFileWithChildren($result['file'], $result['children'], $user);
				return new DataResponse($fileData, Http::STATUS_OK);
			}

			$result = $this->requestSignatureWorkflowService->updateExistingRequest(
				$user,
				$signers,
				$uuid,
				$visibleElements,
				$file,
				$status,
				$policy,
				$name,
				$settings,
			);

			$fileData = $this->fileListService->formatFileWithChildren($result['file'], $result['children'], $user);
			return new DataResponse($fileData, Http::STATUS_OK);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage(),
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}
	}

	/**
	 * Delete sign request
	 *
	 * You can only request exclusion as any sign
	 *
	 * @param integer $fileId LibreSign file ID
	 * @param integer $signRequestId The sign request id
	 * @return DataResponse<Http::STATUS_OK, LibresignMessageResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse|LibresignActionErrorResponse, array{}>
	 *
	 * 200: OK
	 * 422: Failed
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/{apiVersion}/sign/file_id/{fileId}/{signRequestId}', requirements: ['apiVersion' => '(v1)'])]
	public function removeSigner(int $fileId, int $signRequestId): DataResponse {
		try {
			$data = [
				'userManager' => $this->userSession->getUser(),
				'file' => [
					'fileId' => $fileId
				]
			];
			$this->signingRequestValidator->validateExistingFile($data);
			$this->signingRequestValidator->validateWorkflowIsNotClosedByFileId($fileId);
			$this->signingRequestValidator->validateIsSignerOfFile($signRequestId, $fileId);
			$this->requestSignatureService->unassociateToUser($fileId, $signRequestId);
		} catch (LibresignException $e) {
			return new DataResponse(
				['message' => $e->getMessage()],
				Http::STATUS_UNPROCESSABLE_ENTITY,
			);
		}
		return new DataResponse(
			[
				// TRANSLATORS Success message shown after creating or updating a signature request for one or more documents.
				'message' => $this->l10n->t('Success')
			],
			Http::STATUS_OK
		);
	}

	/**
	 * Delete sign request
	 *
	 * You can only request exclusion as any sign
	 *
	 * @param integer $fileId LibreSign file ID
	 * @return DataResponse<Http::STATUS_OK, LibresignMessageResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse|LibresignActionErrorResponse, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, LibresignMessageResponse, array{}>
	 *
	 * 200: OK
	 * 422: Failed
	 * 500: Unexpected failure
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[RequireManager]
	#[OpenAPI(tags: ['requests'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/{apiVersion}/sign/file_id/{fileId}', requirements: ['apiVersion' => '(v1)'])]
	public function deleteSignatureRequest(int $fileId): DataResponse {
		try {
			$data = [
				'userManager' => $this->userSession->getUser(),
				'file' => [
					'fileId' => $fileId
				]
			];
			$this->signingRequestValidator->validateExistingFile($data);
			$this->requestSignatureService->deleteRequestSignature($data);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage(),
				],
				$th instanceof LibresignException
					? Http::STATUS_UNPROCESSABLE_ENTITY
					: Http::STATUS_INTERNAL_SERVER_ERROR,
			);
		}
		return new DataResponse(
			[
				// TRANSLATORS Success message shown after creating or updating a signature request for one or more documents.
				'message' => $this->l10n->t('Success')
			],
			Http::STATUS_OK
		);
	}

}
