<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\SignedCopy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\SignedCopy\SignedCopyAccessService;
use OCA\Libresign\Service\SignedCopy\SignedCopyLinkService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;

final class SignedCopyLinkServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private FileMapper&MockObject $fileMapper;
	private SignedCopyAccessService&MockObject $accessService;
	private IURLGenerator&MockObject $urlGenerator;
	/** @var array<int, SignRequest> */
	private array $signRequests = [];
	/** @var array<int, FileEntity> */
	private array $files = [];

	public function setUp(): void {
		parent::setUp();
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->accessService = $this->createMock(SignedCopyAccessService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->signRequestMapper->method('getById')
			->willReturnCallback(fn (int $id): SignRequest => $this->signRequests[$id] ?? throw new DoesNotExistException('x'));
		$this->fileMapper->method('getById')
			->willReturnCallback(fn (int $id): FileEntity => $this->files[$id] ?? throw new DoesNotExistException('x'));
		$this->accessService->method('issue')
			->willReturnCallback(fn (SignRequest $s, int $days): string => 'token-' . $s->getId() . '-' . $days);
		$this->urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $args): string => 'https://cloud.example.com/' . $route . '/' . $args['token']);
	}

	private function service(): SignedCopyLinkService {
		return new SignedCopyLinkService($this->signRequestMapper, $this->fileMapper, $this->accessService, $this->urlGenerator);
	}

	public function testOneLinkPerDocumentTheRecipientSigned(): void {
		$envelope = $this->addFile(1);
		$this->addFile(2, 1);
		$this->addFile(3, 1);
		$this->addSignRequest(20, 2);
		$this->addSignRequest(30, 3);

		$links = $this->service()->build($envelope, [20, 30], 14);

		$this->assertSame([
			['name' => 'doc-2.pdf', 'url' => 'https://cloud.example.com/libresign.download.signedCopy/token-20-14'],
			['name' => 'doc-3.pdf', 'url' => 'https://cloud.example.com/libresign.download.signedCopy/token-30-14'],
		], $links);
	}

	public function testDocumentsOutsideTheRequestAreNeverLinked(): void {
		$envelope = $this->addFile(1);
		$this->addFile(2, 1);
		$this->addFile(7); // unrelated request
		$this->addSignRequest(20, 2);
		$this->addSignRequest(70, 7);

		$links = $this->service()->build($envelope, [20, 70], 30);

		$this->assertCount(1, $links);
		$this->assertSame('doc-2.pdf', $links[0]['name']);
	}

	public function testRecipientWithoutASignRequestOnADocumentGetsNoLinkForIt(): void {
		$envelope = $this->addFile(1);
		$this->addFile(2, 1);
		$this->addFile(3, 1);
		$this->addSignRequest(20, 2);

		$links = $this->service()->build($envelope, [20], 30);

		$this->assertSame(['doc-2.pdf'], array_column($links, 'name'));
	}

	public function testStandaloneDocumentIsLinked(): void {
		$file = $this->addFile(1);
		$this->addSignRequest(10, 1);

		$this->assertCount(1, $this->service()->build($file, [10], 30));
	}

	public function testIneligibleSignRequestIsSkipped(): void {
		$file = $this->addFile(1);
		$this->addSignRequest(10, 1);
		$this->addSignRequest(11, 1);
		$accessService = $this->createMock(SignedCopyAccessService::class);
		$accessService->method('issue')
			->willReturnCallback(fn (SignRequest $s): string => $s->getId() === 10
				? throw new SignedCopyAccessDeniedException()
				: 'token-11');
		$service = new SignedCopyLinkService($this->signRequestMapper, $this->fileMapper, $accessService, $this->urlGenerator);

		$this->assertCount(1, $service->build($file, [10, 11], 30));
	}

	public function testNothingToLinkFailsTheDelivery(): void {
		$file = $this->addFile(1);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$this->service()->build($file, [99], 30);
	}

	private function addFile(int $id, ?int $parentId = null): FileEntity {
		$file = new FileEntity();
		$file->setId($id);
		$file->setName('doc-' . $id . '.pdf');
		if ($parentId !== null) {
			$file->setParentFileId($parentId);
		}
		return $this->files[$id] = $file;
	}

	private function addSignRequest(int $id, int $fileId): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId($id);
		$signRequest->setFileId($fileId);
		return $this->signRequests[$id] = $signRequest;
	}
}
