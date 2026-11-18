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
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\SignedCopy\SignedCopyAccessService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SignedCopyAccessServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private FileMapper&MockObject $fileMapper;
	private FolderService&MockObject $folderService;
	private ISecureRandom&MockObject $secureRandom;
	private ITimeFactory&MockObject $timeFactory;
	/** @var array<string, SignRequest> */
	private array $signRequests = [];
	/** @var array<int, FileEntity> */
	private array $files = [];
	private int $now = 1_800_000_000;
	private int $secretCounter = 0;

	public function setUp(): void {
		parent::setUp();
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);

		$this->signRequestMapper->method('getByUuidUncached')
			->willReturnCallback(fn (string $uuid): SignRequest => $this->signRequests[$uuid]
				?? throw new DoesNotExistException('missing'));
		$this->signRequestMapper->method('mutateMetadata')
			->willReturnCallback(function (SignRequest $signRequest, callable $mutator): SignRequest {
				$stored = $this->signRequests[$signRequest->getUuid()];
				$stored->setMetadata($mutator($stored->getMetadata() ?? []));
				return $stored;
			});
		$this->fileMapper->method('getById')
			->willReturnCallback(fn (int $id): FileEntity => $this->files[$id] ?? throw new DoesNotExistException('missing'));
		$this->secureRandom->method('generate')
			->willReturnCallback(fn (): string => 'secret' . (++$this->secretCounter));
		$this->timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
	}

	private function service(): SignedCopyAccessService {
		return new SignedCopyAccessService(
			$this->signRequestMapper,
			$this->fileMapper,
			$this->folderService,
			$this->secureRandom,
			$this->timeFactory,
		);
	}

	public function testRecipientOpensTheirSignedDocumentWithTheIssuedLink(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);

		$token = $this->service()->issue($signRequest, 30);
		$grant = $this->service()->resolve($token);

		$this->assertSame('sign-request-20.secret1', $token);
		$this->assertSame(20, $grant->signRequest->getId());
		$this->assertSame(2, $grant->document->getId());
	}

	public function testOnlyAHashOfTheSecretIsStored(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);

		$this->service()->issue($signRequest, 30);

		$stored = $signRequest->getMetadata()[SignedCopyAccessService::METADATA_KEY];
		$this->assertSame(hash('sha256', 'secret1'), $stored['hash']);
		$this->assertStringNotContainsString('secret1', json_encode($signRequest->getMetadata()));
		$this->assertSame($this->now + 30 * 86400, $stored['expiresAt']);
	}

	public function testReadsTheSignedNodeOfTheDocument(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);
		$node = $this->createMock(File::class);
		$this->folderService->expects($this->once())
			->method('getReadableNodeById')
			->with('requester', 902)
			->willReturn($node);

		$service = $this->service();
		$grant = $service->resolve($service->issue($signRequest, 30));

		$this->assertSame($node, $service->readSignedFile($grant));
	}

	public function testUnreadableSignedNodeIsDenied(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);
		$this->folderService->method('getReadableNodeById')->willReturn(null);

		$service = $this->service();
		$grant = $service->resolve($service->issue($signRequest, 30));

		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->readSignedFile($grant);
	}

	#[DataProvider('unauthorizedTokens')]
	public function testUnauthorizedTokensAreDenied(string $token): void {
		$this->addDocument(2);
		$this->service()->issue($this->addSignRequest(20, 2), 30);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$this->service()->resolve($token);
	}

	public static function unauthorizedTokens(): array {
		return [
			'empty' => [''],
			'no secret' => ['sign-request-20'],
			'empty secret' => ['sign-request-20.'],
			'wrong secret' => ['sign-request-20.guess'],
			'unknown sign request' => ['sign-request-99.secret1'],
			'the participant uuid alone' => ['sign-request-20'],
			'the document uuid' => ['file-2.secret1'],
		];
	}

	public function testLinkOfOneRecipientNeverOpensAnotherRecipientsDocument(): void {
		$this->addDocument(2);
		$this->addDocument(3);
		$first = $this->addSignRequest(20, 2);
		$second = $this->addSignRequest(30, 3);
		$service = $this->service();
		$firstToken = $service->issue($first, 30);
		$service->issue($second, 30);

		// The secret of the first recipient on the second recipient's request.
		[, $firstSecret] = explode('.', $firstToken);

		$this->assertSame(2, $service->resolve($firstToken)->document->getId());
		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve('sign-request-30.' . $firstSecret);
	}

	public function testRevokedLinkIsDenied(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);
		$service = $this->service();
		$token = $service->issue($signRequest, 30);
		$service->resolve($token);

		$service->revoke($signRequest);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve($token);
	}

	public function testRevokingWithoutAnIssuedLinkIsHarmless(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);

		$this->service()->revoke($signRequest);

		$this->assertSame([], $signRequest->getMetadata() ?? []);
	}

	public function testExpiredLinkIsDenied(): void {
		$this->addDocument(2);
		$service = $this->service();
		$token = $service->issue($this->addSignRequest(20, 2), 1);

		$this->now += 86400 - 1;
		$service->resolve($token);

		$this->now += 1;
		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve($token);
	}

	public function testIssuingANewLinkInvalidatesThePreviousOne(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2);
		$service = $this->service();
		$old = $service->issue($signRequest, 30);
		$new = $service->issue($signRequest, 30);

		$service->resolve($new);
		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve($old);
	}

	public function testExternalSignerOpensTheLinkWithoutAnAccount(): void {
		// The grant is checked from the token alone: no user session, no
		// validation policy and no participant uuid are involved.
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2, ['sendSignedCopy' => true]);
		$service = $this->service();

		$grant = $service->resolve($service->issue($signRequest, 7));

		$this->assertSame(2, $grant->document->getId());
	}

	public function testLinkIsDeniedWhenTheRecipientNeverSigned(): void {
		$this->addDocument(2);
		$signRequest = $this->addSignRequest(20, 2, signed: false);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$this->service()->issue($signRequest, 30);
	}

	public function testLinkIsDeniedWhenTheSignRequestWasRemoved(): void {
		$this->addDocument(2);
		$service = $this->service();
		$token = $service->issue($this->addSignRequest(20, 2), 30);

		unset($this->signRequests['sign-request-20']);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve($token);
	}

	public function testLinkIsDeniedForTheEnvelopeContainer(): void {
		// A sign request on the container would address every document.
		$this->addEnvelope(1);
		$signRequest = $this->addSignRequest(10, 1);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$this->service()->issue($signRequest, 30);
	}

	public function testEnvelopeChildOpensOnlyItsOwnDocumentOnceTheEnvelopeIsComplete(): void {
		$this->addEnvelope(1);
		$this->addDocument(2, 1);
		$this->addDocument(3, 1);
		$firstSigner = $this->addSignRequest(20, 2);
		$secondSigner = $this->addSignRequest(31, 3);
		$service = $this->service();

		$firstGrant = $service->resolve($service->issue($firstSigner, 30));
		$secondGrant = $service->resolve($service->issue($secondSigner, 30));

		$this->assertSame(2, $firstGrant->document->getId());
		$this->assertSame(3, $secondGrant->document->getId());
	}

	public function testEnvelopeChildIsDeniedWhileTheEnvelopeIsNotComplete(): void {
		$envelope = $this->addEnvelope(1);
		$this->addDocument(2, 1);
		$signRequest = $this->addSignRequest(20, 2);
		$service = $this->service();
		$token = $service->issue($signRequest, 30);
		$envelope->setStatus(FileStatus::PARTIAL_SIGNED->value);

		$this->expectException(SignedCopyAccessDeniedException::class);
		$service->resolve($token);
	}

	private function addEnvelope(int $id): FileEntity {
		$file = $this->newFile($id);
		$file->setNodeTypeEnum(NodeType::ENVELOPE);
		return $file;
	}

	private function addDocument(int $id, ?int $parentId = null): FileEntity {
		$file = $this->newFile($id);
		$file->setSignedNodeId(900 + $id);
		if ($parentId !== null) {
			$file->setParentFileId($parentId);
		}
		return $file;
	}

	private function newFile(int $id): FileEntity {
		$file = new FileEntity();
		$file->setId($id);
		$file->setUuid('file-' . $id);
		$file->setName('doc-' . $id . '.pdf');
		$file->setUserId('requester');
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setNodeTypeEnum(NodeType::FILE);
		$this->files[$id] = $file;
		return $file;
	}

	private function addSignRequest(int $id, int $fileId, array $metadata = [], bool $signed = true): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId($id);
		$signRequest->setFileId($fileId);
		$signRequest->setUuid('sign-request-' . $id);
		$signRequest->setDisplayName('Signer ' . $id);
		$signRequest->setParticipantRole('signer');
		$signRequest->setMetadata($metadata);
		if ($signed) {
			$signRequest->setSigned(new \DateTime());
		}
		$this->signRequests[$signRequest->getUuid()] = $signRequest;
		return $signRequest;
	}
}
