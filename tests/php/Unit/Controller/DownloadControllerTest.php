<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OCA\Libresign\Controller\DownloadController;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Middleware\Attribute\PrivateValidation;
use OCA\Libresign\Service\SignedCopy\SignedCopyAccessService;
use OCA\Libresign\Service\SignedCopy\SignedCopyGrant;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\Files\File;
use OCP\IRequest;

final class DownloadControllerTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignedCopyAccessService $accessService;

	private function controller(): DownloadController {
		$this->accessService = $this->createMock(SignedCopyAccessService::class);
		return new DownloadController($this->createMock(IRequest::class), $this->accessService);
	}

	public function testServesTheSignedFileForAValidToken(): void {
		$controller = $this->controller();
		$grant = new SignedCopyGrant(new SignRequest(), new FileEntity());
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('application/pdf');
		$this->accessService->method('resolve')->with('good.token')->willReturn($grant);
		$this->accessService->method('readSignedFile')->with($grant)->willReturn($file);

		$response = $controller->signedCopy('good.token');

		$this->assertInstanceOf(FileDisplayResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAnyRefusalAnswersNotFoundWithoutDetail(): void {
		$controller = $this->controller();
		$this->accessService->method('resolve')->willThrowException(new SignedCopyAccessDeniedException());

		$response = $controller->signedCopy('revoked.token');

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame([], $response->getData());
	}

	public function testRouteIsPublicAndIndependentOfThePrivateValidationSetting(): void {
		// External signers have no account: the token is the credential, so
		// the private validation redirect must not apply to this route.
		$method = new \ReflectionMethod(DownloadController::class, 'signedCopy');

		$this->assertNotEmpty($method->getAttributes(PublicPage::class));
		$this->assertSame([], $method->getAttributes(PrivateValidation::class));
	}
}
