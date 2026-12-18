<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\SignedCopy\SignedCopyAccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\IRequest;

/**
 * Opens the signed document that a completion mail links to. The token in
 * the link is the only credential: it is recipient-specific, expires and can
 * be revoked, so it works for external signers even when the validation
 * pages are private, and never reaches any other document.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DownloadController extends Controller {
	public function __construct(
		IRequest $request,
		private SignedCopyAccessService $accessService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Serve the signed document of one recipient
	 *
	 * @param string $token Access token received by email
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string}>|DataResponse<Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 *
	 * 200: OK
	 * 404: Unknown, expired or revoked link
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/p/signed-copy/{token}')]
	public function signedCopy(string $token): FileDisplayResponse|DataResponse {
		try {
			$grant = $this->accessService->resolve($token);
			$file = $this->accessService->readSignedFile($grant);
		} catch (SignedCopyAccessDeniedException) {
			// The same answer for every refusal: no hint about why.
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}
		return new FileDisplayResponse($file, Http::STATUS_OK, ['Content-Type' => $file->getMimeType()]);
	}
}
