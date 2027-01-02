<?php

/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Helper\FileUploadHelper;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\Envelope\EnvelopeFileRelocator;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Service\File\Pdf\PdfMetadataExtractor;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\SequentialSigningService;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;
use OCA\Libresign\Service\SignerRemovalService;
use OCA\Libresign\Service\SignRequest\SignRequestService;
use OCA\Libresign\Service\SignRequest\StatusCacheService;
use OCA\Libresign\Service\SignRequest\StatusService;
use OCA\Libresign\Service\SignRequest\StatusUpdatePolicy;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Webhook\NativeWebhookEventPublisher;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class RequestSignatureServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private FileService&MockObject $fileService;
	private IL10N&MockObject $l10n;
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodMapper&Stub $identifyMethodMapper;
	private IUser&MockObject $user;
	private IUserManager&Stub $userManager;
	private FolderService&Stub $folderService;
	private FileInputValidator&Stub $fileInputValidator;
	private SigningRequestValidator&Stub $signingRequestValidator;
	private SignerValidator&MockObject $signerValidator;
	private FileElementMapper&Stub $fileElementMapper;
	private FileElementService&MockObject $fileElementService;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private PdfMetadataExtractor&MockObject $pdfMetadataExtractor;
	private IMimeTypeDetector&Stub $mimeTypeDetector;
	private IClientService&Stub $client;
	private DocMdpHandler&Stub $docMdpHandler;
	private LoggerInterface&Stub $loggerInterface;
	private SequentialSigningService&MockObject $sequentialSigningService;
	private IAppConfig&Stub $appConfig;
	private FileStatusService&MockObject $fileStatusService;
	private SignerRemovalService&Stub $signerRemovalService;
	private DocMdpConfigService&Stub $docMdpConfigService;
	private EnvelopeService&MockObject $envelopeService;
	private EnvelopeFileRelocator&MockObject $envelopeFileRelocator;
	private FileUploadHelper&Stub $uploadHelper;
	private SignRequestService&MockObject $signRequestService;
	private FilePolicyApplier&MockObject $filePolicyApplier;
	private SignerGeolocationPolicyService&MockObject $signerGeolocationPolicyService;
	private \OCP\IDBConnection&MockObject $db;
	private \OCA\Libresign\Service\NotificationDeliveryService&Stub $notifications;
	private NativeWebhookEventPublisher&MockObject $webhooks;

	protected function setUp(): void {
		parent::setUp();
		$this->fileService = $this->createMock(FileService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodMapper = $this->createStub(IdentifyMethodMapper::class);
		$this->user = $this->createMock(IUser::class);
		$this->folderService = $this->createStub(FolderService::class);
		$this->userManager = $this->createStub(IUserManager::class);
		$this->folderService = $this->createMock(FolderService::class);
		$this->fileInputValidator = $this->createStub(FileInputValidator::class);
		$this->signingRequestValidator = $this->createStub(SigningRequestValidator::class);
		$this->signerValidator = $this->createMock(SignerValidator::class);
		$this->fileElementMapper = $this->createStub(FileElementMapper::class);
		$this->fileElementService = $this->createMock(FileElementService::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->pdfMetadataExtractor = $this->createMock(PdfMetadataExtractor::class);
		$this->mimeTypeDetector = $this->createStub(IMimeTypeDetector::class);
		$this->client = $this->createStub(IClientService::class);
		$this->docMdpHandler = $this->createStub(DocMdpHandler::class);
		$this->loggerInterface = $this->createStub(LoggerInterface::class);
		$this->sequentialSigningService = $this->createMock(SequentialSigningService::class);
		$this->appConfig = $this->createStub(IAppConfig::class);
		$this->fileStatusService = $this->createMock(FileStatusService::class);
		$this->signerRemovalService = $this->createStub(SignerRemovalService::class);
		$this->docMdpConfigService = $this->createStub(DocMdpConfigService::class);
		$this->envelopeService = $this->createMock(EnvelopeService::class);
		$this->envelopeFileRelocator = $this->createMock(EnvelopeFileRelocator::class);
		$this->uploadHelper = $this->createStub(FileUploadHelper::class);
		$this->signRequestService = $this->createMock(SignRequestService::class);
		$this->filePolicyApplier = $this->createMock(FilePolicyApplier::class);
		$this->signerGeolocationPolicyService = $this->createMock(SignerGeolocationPolicyService::class);
		$this->db = $this->createMock(\OCP\IDBConnection::class);
		$this->notifications = $this->createStub(\OCA\Libresign\Service\NotificationDeliveryService::class);
		$this->webhooks = $this->createMock(NativeWebhookEventPublisher::class);
	}

	/**
	 * @param string[] $methods
	 */
	private function getService(array $methods = []): RequestSignatureService|MockObject {
		if ($methods !== []) {
			return $this->getMockBuilder(RequestSignatureService::class)
				->setConstructorArgs([
					$this->fileService,
					$this->l10n,
					$this->identifyMethodService,
					$this->signRequestMapper,
					$this->userManager,
					$this->fileMapper,
					$this->identifyMethodMapper,
					$this->pdfMetadataExtractor,
					$this->fileElementService,
					$this->fileElementMapper,
					$this->folderService,
					$this->mimeTypeDetector,
					$this->fileInputValidator,
					$this->signingRequestValidator,
					$this->signerValidator,
					$this->client,
					$this->docMdpHandler,
					$this->loggerInterface,
					$this->sequentialSigningService,
					$this->appConfig,
					$this->fileStatusService,
					$this->docMdpConfigService,
					$this->envelopeService,
					$this->envelopeFileRelocator,
					$this->uploadHelper,
					$this->signRequestService,
					$this->filePolicyApplier,
					$this->signerGeolocationPolicyService,
					$this->signerRemovalService,
					$this->db,
					$this->notifications,
					$this->webhooks,
				])
				->onlyMethods($methods)
				->getMock();
		}

		return new RequestSignatureService(
			$this->fileService,
			$this->l10n,
			$this->identifyMethodService,
			$this->signRequestMapper,
			$this->userManager,
			$this->fileMapper,
			$this->identifyMethodMapper,
			$this->pdfMetadataExtractor,
			$this->fileElementService,
			$this->fileElementMapper,
			$this->folderService,
			$this->mimeTypeDetector,
			$this->fileInputValidator,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->client,
			$this->docMdpHandler,
			$this->loggerInterface,
			$this->sequentialSigningService,
			$this->appConfig,
			$this->fileStatusService,
			$this->docMdpConfigService,
			$this->envelopeService,
			$this->envelopeFileRelocator,
			$this->uploadHelper,
			$this->signRequestService,
			$this->filePolicyApplier,
			$this->signerGeolocationPolicyService,
			$this->signerRemovalService,
			$this->db,
			$this->notifications,
			$this->webhooks,
		);
	}

	/**
	 * saveFile() receives the node id already normalized to int by the
	 * workflow boundary and looks the existing LibreSign file up with it.
	 */
	public function testSaveFileReusesTheFileRegisteredForTheNodeId(): void {
		$service = $this->getService();

		$existing = new \OCA\Libresign\Db\File();
		$existing->setId(7);
		$existing->setNodeId(9007199254740993);
		$this->fileMapper->expects($this->once())
			->method('getByNodeId')
			->with(9007199254740993)
			->willReturn($existing);
		$this->fileMapper->method('getByIdForUpdate')->with(7)->willReturn($existing);
		$this->filePolicyApplier->expects($this->once())
			->method('syncAllPolicies')
			->with($existing, $this->anything());
		$this->fileStatusService->expects($this->once())
			->method('updateFileStatusIfUpgrade')
			->with($existing, 1)
			->willReturn($existing);
		$this->fileService->expects($this->never())->method('getNodeFromData');

		$result = $service->saveFile([
			'file' => ['nodeId' => 9007199254740993],
			'name' => 'contract',
			'status' => 1,
			'userManager' => $this->user,
		]);

		$this->assertSame($existing, $result);
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function identifiersOfAStoredRequest(): array {
		return [
			'by UUID' => [['uuid' => 'request-uuid']],
			'by node ID' => [['file' => ['nodeId' => 171]]],
		];
	}

	/** Somebody else sent the request after this save read it as a draft. */
	#[DataProvider('identifiersOfAStoredRequest')]
	public function testSaveFileWorksWithTheLockedRequestAndNotWithTheCopyReadBefore(array $identifier): void {
		$copy = $this->storedFile(7, FileStatus::DRAFT);
		$locked = $this->storedFile(7, FileStatus::ABLE_TO_SIGN);
		$this->fileMapper->method('getByUuid')->willReturn($copy);
		$this->fileMapper->method('getByNodeId')->willReturn($copy);
		$inTransaction = false;
		$this->db->method('beginTransaction')->willReturnCallback(static function () use (&$inTransaction): void {
			$inTransaction = true;
		});
		$this->fileMapper->method('getByIdForUpdate')->with(7)->willReturn($locked);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')
			->willReturnCallback(function (File $file) use (&$inTransaction): File {
				$this->assertTrue($inTransaction, 'The lock only lasts as long as a transaction.');
				return $file;
			});

		$saved = $this->getService()->saveFile([...$identifier, 'userManager' => $this->user]);

		$this->assertSame($locked, $saved);
	}

	public function testSendingAnEnvelopeSyncsThePoliciesOfItsLockedDocuments(): void {
		$envelope = $this->storedFile(7, FileStatus::DRAFT);
		$envelope->setNodeType('envelope');
		$locked = $this->storedFile(8, FileStatus::DRAFT);
		$this->fileMapper->method('getByUuid')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$this->storedFile(8, FileStatus::DRAFT)]);
		$this->fileMapper->method('getByIdForUpdate')
			->willReturnCallback(static fn (int $id): File => $id === 8 ? $locked : $envelope);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')->willReturnArgument(0);
		$synced = [];
		$this->filePolicyApplier->method('syncCoreFlowPolicies')
			->willReturnCallback(static function (File $file) use (&$synced): void {
				$synced[] = $file;
			});

		$this->getService()->saveFile(['uuid' => 'envelope-uuid', 'status' => FileStatus::ABLE_TO_SIGN->value]);

		$this->assertSame([$envelope, $locked], $synced);
	}

	/** @return array<string, array{0: string}> */
	public static function waysToSave(): array {
		return [
			'the request with its signers' => ['save'],
			'only the file' => ['saveFile'],
		];
	}

	#[DataProvider('waysToSave')]
	public function testAFailedSaveDropsTheCacheOfEverythingItMayHaveWritten(string $method): void {
		$envelope = $this->storedFile(7, FileStatus::DRAFT);
		$envelope->setNodeType('envelope');
		$document = $this->storedFile(8, FileStatus::DRAFT);
		$this->fileMapper->method('getByUuid')->willReturn($envelope);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$document]);
		$this->fileMapper->method('getByIdForUpdate')
			->willReturnCallback(static fn (int $id): File => $id === 8 ? $document : $envelope);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')
			->willThrowException(new \RuntimeException('the status could not be written'));
		$dropped = [];
		$this->fileMapper->method('invalidateCachedEntity')
			->willReturnCallback(static function (File $file) use (&$dropped): void {
				$dropped[] = $file;
			});

		try {
			$this->getService()->{$method}(['uuid' => 'envelope-uuid', 'status' => FileStatus::ABLE_TO_SIGN->value]);
			$this->fail('The save must fail.');
		} catch (\RuntimeException) {
			$this->assertSame([$envelope, $document], $dropped);
		}
	}

	private function storedFile(int $id, FileStatus $status): File {
		$file = new File();
		$file->setId($id);
		$file->setStatusEnum($status);
		return $file;
	}

	public function testSaveFileDoesNotCreateAnotherFileWhenTheRegisteredOneRefusesTheUpdate(): void {
		$existing = new \OCA\Libresign\Db\File();
		$existing->setId(7);
		$this->fileMapper->method('getByNodeId')->willReturn($existing);
		$this->fileMapper->method('getByIdForUpdate')->with(7)->willReturn($existing);
		$this->filePolicyApplier->method('syncAllPolicies')
			->willThrowException(new LibresignException('The signing order cannot be changed after the signing flow has started.', 422));
		$this->fileService->expects($this->never())->method('getNodeFromData');
		$this->filePolicyApplier->expects($this->never())->method('applyAll');
		$this->fileMapper->expects($this->never())->method('insert');

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(422);

		$this->getService()->saveFile([
			'file' => ['nodeId' => 171],
			'name' => 'contract',
			'userManager' => $this->user,
		]);
	}

	public function testSaveFileRefusesANodeRegisteredMoreThanOnceWithoutCreatingAnotherFile(): void {
		$this->fileMapper->method('getByNodeId')
			->willThrowException(new \OCP\AppFramework\Db\MultipleObjectsReturnedException('Did expect one result but found more in query: SELECT *'));
		$this->filePolicyApplier->expects($this->never())->method('syncAllPolicies');
		$this->fileService->expects($this->never())->method('getNodeFromData');
		$this->fileMapper->expects($this->never())->method('insert');

		try {
			$this->getService()->saveFile([
				'file' => ['nodeId' => 171],
				'name' => 'contract',
				'userManager' => $this->user,
			]);
			$this->fail('A node registered more than once must not be saved.');
		} catch (\OCA\Libresign\Exception\FileProcessingValidationException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertStringNotContainsString('SELECT', $e->getMessage());
		}
	}

	public function testSaveFileCreatesTheFileWhenTheNodeIsNotRegisteredYet(): void {
		$this->fileMapper->method('getByNodeId')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not found'));
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(171);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('contract');
		$this->fileService->method('getNodeFromData')->willReturn($node);
		$this->filePolicyApplier->expects($this->never())->method('syncAllPolicies');
		$this->filePolicyApplier->expects($this->once())->method('applyAll');
		$this->fileMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$file = $this->getService()->saveFile([
			'file' => ['nodeId' => 171],
			'name' => 'contract',
			'userManager' => $this->user,
		]);

		$this->assertSame(171, $file->getNodeId());
	}

	public function testANewRequestCreatedReadyToSignStartsWithItsPolicySnapshotFrozen(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(171);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('contract');
		$this->fileService->method('getNodeFromData')->willReturn($node);

		$calls = [];
		$this->fileStatusService->expects($this->once())
			->method('markPolicySnapshotFrozen')
			->willReturnCallback(function (\OCA\Libresign\Db\File $file, int $newStatus) use (&$calls): void {
				$calls[] = 'freeze:' . $newStatus;
			});
		$this->fileMapper->method('insert')
			->willReturnCallback(function (\OCA\Libresign\Db\File $file) use (&$calls): \OCA\Libresign\Db\File {
				$calls[] = 'insert';
				return $file;
			});

		$this->getService()->saveFile(['userManager' => $this->user, 'name' => 'contract']);

		$this->assertSame(['freeze:' . \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value, 'insert'], $calls);
	}

	public function testNewStorageNodeIsCreatedBeforeTransactionAndDeletedAfterSignerRollback(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(621);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('new-contract.pdf');
		$this->fileMapper->expects($this->once())->method('getByNodeId')
			->with(621)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('new node is not yet registered'));

		$inTransaction = false;
		$this->db->expects($this->once())->method('beginTransaction')->willReturnCallback(
			static function () use (&$inTransaction): void {
				$inTransaction = true;
			},
		);
		$this->fileService->expects($this->once())->method('getNodeFromData')
			->willReturnCallback(function (array $data) use (&$inTransaction, $node): \PHPUnit\Framework\MockObject\MockObject&\OCP\Files\File {
				$this->assertFalse($inTransaction, 'Storage creation must happen outside the database transaction');
				$this->assertSame('https://example.invalid/contract.pdf', ($data['file']['url'] ?? null));
				return $node;
			});
		$this->fileMapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->filePolicyApplier->expects($this->once())->method('applyAll')
			->with($this->anything(), $this->callback(
				static fn (array $data): bool => ($data['file']['fileNode'] ?? null) === $node
					&& !isset($data['file']['url'])
			));
		$this->signerValidator->method('normalizeRequestSigners')
			->willThrowException(new \RuntimeException('synthetic signer failure'));
		$this->db->expects($this->once())->method('rollBack')->willReturnCallback(
			static function () use (&$inTransaction): void {
				$inTransaction = false;
			},
		);
		$node->expects($this->once())->method('delete');
		$this->webhooks->expects($this->never())->method('requestReady');

		try {
			$this->getService()->save([
				'name' => 'new-contract',
				'userManager' => $this->user,
				'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
				'file' => ['url' => 'https://example.invalid/contract.pdf'],
				'signers' => [['identifyMethods' => []]],
			]);
			$this->fail('Signer persistence failure must abort the request');
		} catch (\RuntimeException $e) {
			$this->assertSame('synthetic signer failure', $e->getMessage());
		}
		$this->assertFalse($inTransaction);
	}

	public function testExistingStorageNodeIsNotDeletedAfterSignerRollback(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(622);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('existing-contract.pdf');
		$this->fileService->expects($this->once())->method('getNodeFromData')->willReturn($node);
		$this->fileMapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->signerValidator->method('normalizeRequestSigners')
			->willThrowException(new \RuntimeException('synthetic signer failure'));
		$this->db->expects($this->once())->method('rollBack');
		$node->expects($this->never())->method('delete');

		$this->expectException(\RuntimeException::class);
		$this->getService()->save([
			'name' => 'existing-contract',
			'userManager' => $this->user,
			'file' => ['path' => '/documents/existing-contract.pdf'],
			'signers' => [['identifyMethods' => []]],
		]);
	}

	public function testNewStorageNodeRemainsAvailableAfterCommit(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(623);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('new-contract.pdf');
		$this->fileMapper->expects($this->once())->method('getByNodeId')
			->with(623)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('new node is not yet registered'));

		$this->fileService->expects($this->once())->method('getNodeFromData')->willReturn($node);
		$this->fileMapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->db->expects($this->once())->method('commit');
		$node->expects($this->never())->method('delete');

		$result = $this->getService()->save([
			'name' => 'new-contract',
			'userManager' => $this->user,
			'file' => ['url' => 'https://example.invalid/contract.pdf'],
			'status' => \OCA\Libresign\Enum\FileStatus::DRAFT->value,
		]);

		$this->assertSame(623, $result->getNodeId());
	}

	public function testCreatedNodeIsRemovedIfFilePersistenceFailsBeforeEntityAssignment(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(624);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('new-contract.pdf');
		$this->fileMapper->expects($this->once())->method('getByNodeId')
			->with(624)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('new node is not yet registered'));

		$this->fileService->method('getNodeFromData')->willReturn($node);
		$this->filePolicyApplier->method('applyAll')->willThrowException(new \RuntimeException('policy persistence failed'));
		$this->db->expects($this->once())->method('rollBack');
		$node->expects($this->once())->method('delete');

		$this->expectException(\RuntimeException::class);
		$this->getService()->save([
			'name' => 'new-contract',
			'userManager' => $this->user,
			'file' => ['url' => 'https://example.invalid/contract.pdf'],
		]);
	}

	public function testReadyRequestEventIsPublishedOnlyAfterSignerTransactionCommits(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(41);
		$file->setUuid('ready-uuid');
		$file->setStatus(\OCA\Libresign\Enum\FileStatus::DRAFT->value);
		$this->fileMapper->method('getByUuid')->with('ready-uuid')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->with(41)->willReturn($file);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')
			->willReturnCallback(static function (File $file, int $status): File {
				$file->setStatus($status);
				return $file;
			});

		$committed = false;
		$this->db->expects($this->once())->method('commit')
			->willReturnCallback(static function () use (&$committed): void {
				$committed = true;
			});
		$this->webhooks->expects($this->once())->method('requestReady')
			->with($this->callback(static function (File $published) use (&$committed, $file): bool {
				return $committed && $published === $file
					&& $file->getStatus() === \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value;
			}));

		$this->assertSame($file, $this->getService()->save([
			'uuid' => 'ready-uuid',
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
		]));
	}

	public function testReadyStatusUpdateSharesTheSignerTransaction(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(41);
		$file->setUuid('transaction-uuid');
		$file->setStatus(\OCA\Libresign\Enum\FileStatus::DRAFT->value);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->with(41)->willReturn($file);
		$inTransaction = false;
		$this->db->expects($this->once())->method('beginTransaction')->willReturnCallback(
			static function () use (&$inTransaction): void {
				$inTransaction = true;
			},
		);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')->willReturnCallback(
			function (File $file, int $newStatus) use (&$inTransaction): File {
				$this->assertTrue($inTransaction, 'Ready status must be part of the signer transaction');
				$file->setStatus($newStatus);
				return $file;
			},
		);
		$this->db->method('commit')->willReturnCallback(
			static function () use (&$inTransaction): void {
				$inTransaction = false;
			},
		);

		$this->getService()->save([
			'uuid' => 'transaction-uuid',
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
		]);
		$this->assertFalse($inTransaction);
	}

	public function testReadyRequestNewInsertIsPublishedAfterCommit(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(501);
		$node->method('getExtension')->willReturn('');
		$node->method('getName')->willReturn('contract.pdf');
		$this->fileMapper->expects($this->once())->method('getByNodeId')
			->with(501)
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('new node is not yet registered'));

		$this->fileService->method('getNodeFromData')->willReturn($node);
		$this->fileMapper->method('insert')->willReturnArgument(0);
		$this->user->method('getUID')->willReturn('tester');
		$committed = false;
		$this->db->expects($this->once())->method('commit')->willReturnCallback(
			static function () use (&$committed): void {
				$committed = true;
			},
		);
		$this->fileStatusService->expects($this->once())->method('markReadyTransition');
		$this->webhooks->expects($this->once())->method('requestReady')->with(
			$this->callback(static function (File $file) use (&$committed): bool {
				return $committed
					&& $file->getStatus() === \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value
					&& $file->getUuid() !== '';
			}),
		);

		$this->getService()->save([
			'name' => 'contract',
			'userManager' => $this->user,
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
		]);
	}

	public function testReadyRequestEventIsNotPublishedWhenSignerPersistenceFails(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(41);
		$file->setUuid('ready-uuid');
		$file->setStatus(\OCA\Libresign\Enum\FileStatus::DRAFT->value);
		$this->fileMapper->method('getByUuid')->with('ready-uuid')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->with(41)->willReturn($file);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')
			->willReturnCallback(static function (File $file, int $status): File {
				$file->setStatus($status);
				return $file;
			});
		$this->signerValidator->method('normalizeRequestSigners')
			->willThrowException(new \RuntimeException('invalid signer'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->webhooks->expects($this->never())->method('requestReady');
		$this->expectException(\RuntimeException::class);

		$this->getService()->save([
			'uuid' => 'ready-uuid',
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
			'signers' => [['identifyMethods' => []]],
		]);
	}

	public function testNewEnvelopeReadyRequestPublishesAfterCommit(): void {
		$service = $this->getService(['saveFile']);
		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(51);
		$envelope->setUuid('envelope-ready');
		$envelope->setNodeType('envelope');
		$envelope->setStatus(\OCA\Libresign\Enum\FileStatus::DRAFT->value);
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(204);
		$node = $this->createMock(\OCP\Files\Node::class);
		$node->method('getName')->willReturn('contract.pdf');
		$node->method('getId')->willReturn(205);
		$this->user->method('getUID')->willReturn('synthetic-requester');
		$this->envelopeService->method('createEnvelope')->willReturn($envelope);
		$this->envelopeService->method('getEnvelopeFolder')->willReturn($folder);
		$this->envelopeService->method('addFileToEnvelope')->willReturn(new \OCA\Libresign\Db\File());
		$this->fileService->method('getNodeFromData')->willReturn($node);
		$this->envelopeFileRelocator->method('ensureFileInEnvelopeFolder')->willReturn($node);
		$service->method('saveFile')->willReturn(new \OCA\Libresign\Db\File());
		$this->fileStatusService->expects($this->once())->method('updateFileStatusIfUpgrade')
			->with($envelope, \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value)
			->willReturnCallback(static function ($file, int $status) {
				$file->setStatus($status);
				return $file;
			});
		$this->fileStatusService->expects($this->once())->method('propagateStatusToChildren')
			->with(51, \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value);
		$committed = false;
		$this->db->expects($this->once())->method('commit')->willReturnCallback(
			static function () use (&$committed): void {
				$committed = true;
			},
		);
		$this->webhooks->expects($this->once())->method('requestReady')->with(
			$this->callback(static function (File $file) use (&$committed, $envelope): bool {
				return $committed
					&& $file === $envelope
					&& $file->getStatus() === \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value;
			}),
		);

		$result = $service->saveEnvelope([
			'files' => [['name' => 'a.pdf', 'file' => ['path' => '/a.pdf']],
				['name' => 'b.pdf', 'file' => ['path' => '/b.pdf']]],
			'name' => 'Signed package',
			'userManager' => $this->user,
			'settings' => [],
			'signers' => [],
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
		]);

		$this->assertSame($envelope, $result['envelope']);
		$this->assertSame(\OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value, $envelope->getStatus());
	}

	public function testDeletingARequestKeepsTheFilesButRemovesEveryRecordLikeDeletingTheFile(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(31);
		$this->fileMapper->method('getById')->with(31)->willReturn($file);
		$this->fileService->expects($this->once())->method('delete')->with(31, false);

		$this->getService()->deleteRequestSignature(['file' => ['fileId' => 31]]);
	}

	public function testFailedSignerWriteCanBeRetriedWithoutLosingReadyEvent(): void {
		$storedStatus = \OCA\Libresign\Enum\FileStatus::DRAFT->value;
		$readStored = static function () use (&$storedStatus): File {
			$file = new \OCA\Libresign\Db\File();
			$file->setId(42);
			$file->setUuid('retry-ready');
			$file->setStatus($storedStatus);
			return $file;
		};
		$this->fileMapper->method('getByUuid')->willReturnCallback($readStored);
		$this->fileMapper->method('getByIdForUpdate')->willReturnCallback($readStored);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')->willReturnCallback(
			static function (File $file, int $newStatus) use (&$storedStatus): File {
				$file->setStatus($newStatus);
				$storedStatus = $newStatus;
				return $file;
			},
		);
		$this->db->expects($this->once())->method('rollBack')->willReturnCallback(
			static function () use (&$storedStatus): void {
				$storedStatus = \OCA\Libresign\Enum\FileStatus::DRAFT->value;
			},
		);
		$this->fileMapper->expects($this->once())->method('invalidateCachedEntity');
		$this->fileStatusService->expects($this->once())->method('invalidateCachedStatus');
		$calls = 0;
		$this->signerValidator->method('normalizeRequestSigners')->willReturnCallback(
			static function () use (&$calls): array {
				if (++$calls === 1) {
					throw new \RuntimeException('synthetic signer write failed');
				}
				return [];
			},
		);
		$this->db->expects($this->once())->method('commit');
		$this->webhooks->expects($this->once())->method('requestReady');
		$data = [
			'uuid' => 'retry-ready',
			'status' => \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value,
			'signers' => [['identifyMethods' => []]],
		];

		try {
			$this->getService()->save($data);
			$this->fail('The first attempt must fail before commit');
		} catch (\RuntimeException $e) {
			$this->assertSame('synthetic signer write failed', $e->getMessage());
			$this->assertSame(\OCA\Libresign\Enum\FileStatus::DRAFT->value, $storedStatus);
		}

		$this->getService()->save($data);
		$this->assertSame(\OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value, $storedStatus);
		$this->assertSame(3, $calls);
	}

	public function testSaveFilesUsesSaveForSingleFile(): void {
		$service = $this->getService(['save']);

		$fileEntity = new \OCA\Libresign\Db\File();
		$fileEntity->setId(123);

		$service->expects($this->once())
			->method('save')
			->willReturnCallback(function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				$this->assertSame('My File', $payload['name']);
				$this->assertSame(\OCA\Libresign\Enum\FileStatus::DRAFT->value, $payload['status']);
				$this->assertSame(['path' => '/docs'], $payload['settings']);
				$this->assertSame(['signature_flow' => 'parallel'], $payload['policyOverrides']);
				$this->assertSame(['type' => 'group', 'id' => 'finance'], $payload['policyActiveContext']);
				return $fileEntity;
			});

		$result = $service->saveFiles([
			'files' => [[
				'name' => 'My File',
				'uploadedFile' => 'payload',
			]],
			'name' => 'My File',
			'userManager' => $this->user,
			'settings' => ['path' => '/docs'],
			'policyOverrides' => ['signature_flow' => 'parallel'],
			'policyActiveContext' => ['type' => 'group', 'id' => 'finance'],
		]);

		$this->assertSame($fileEntity, $result['file']);
		$this->assertSame([$fileEntity], $result['children']);
	}

	#[DataProvider('providerBlankRequestedName')]
	public function testSaveFilesFallsBackToTheFileNameWhenNoNameWasRequested(?string $requestedName): void {
		$service = $this->getService(['save']);

		$fileEntity = new \OCA\Libresign\Db\File();
		$service->expects($this->once())
			->method('save')
			->willReturnCallback(function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				$this->assertSame('One', $payload['name']);
				return $fileEntity;
			});

		$service->saveFiles([
			'files' => [['name' => 'One', 'uploadedFile' => 'payload']],
			'name' => $requestedName,
			'userManager' => $this->user,
			'settings' => [],
		]);
	}

	public static function providerBlankRequestedName(): array {
		return [
			'empty string, the default of the upload endpoint' => [''],
			'only spaces' => ['   '],
			'null' => [null],
		];
	}

	public function testSaveFileRefusesAnEmptyNameInsteadOfFailingOnTheDatabase(): void {
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getId')->willReturn(171);
		$node->method('getExtension')->willReturn('pdf');
		$node->method('getName')->willReturn('.pdf');
		$this->fileService->method('getNodeFromData')->willReturn($node);
		$this->fileMapper->expects($this->never())->method('insert');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('File name is required');

		$this->getService()->saveFile([
			'userManager' => $this->user,
			'name' => '',
		]);
	}

	public function testSaveFilesUsesEnvelopeForMultipleFiles(): void {
		$service = $this->getService(['saveEnvelope']);

		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(77);
		$fileA = new \OCA\Libresign\Db\File();
		$fileB = new \OCA\Libresign\Db\File();

		$service->expects($this->once())
			->method('saveEnvelope')
			->willReturnCallback(function (array $payload) use ($envelope, $fileA, $fileB): array {
				$this->assertSame(['signature_flow' => 'parallel'], $payload['policyOverrides']);
				$this->assertSame(['type' => 'group', 'id' => 'finance'], $payload['policyActiveContext']);
				return [
					'envelope' => $envelope,
					'files' => [$fileA, $fileB],
				];
			});

		$result = $service->saveFiles([
			'files' => [
				['name' => 'A', 'uploadedFile' => 'payload-a'],
				['name' => 'B', 'uploadedFile' => 'payload-b'],
			],
			'name' => 'Envelope',
			'userManager' => $this->user,
			'settings' => [],
			'policyOverrides' => ['signature_flow' => 'parallel'],
			'policyActiveContext' => ['type' => 'group', 'id' => 'finance'],
		]);

		$this->assertSame($envelope, $result['file']);
		$this->assertSame([$fileA, $fileB], $result['children']);
	}

	public function testValidateNameIsMandatory():void {
		$this->expectExceptionMessage('File name is required');

		$this->getService()->validateNewRequestToFile([
			'file' => ['url' => 'qwert'],
			'userManager' => $this->user
		]);
	}

	public function testValidateEmptyUserCollection():void {
		$this->expectExceptionMessage('Empty signers list');

		$response = $this->createMock(IResponse::class);
		$response
			->method('getHeaders')
			->willReturn(['Content-Type' => ['application/pdf']]);
		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($response);

		$this->getService()->validateNewRequestToFile([
			'file' => ['url' => 'http://test.coop'],
			'name' => 'test',
			'userManager' => $this->user
		]);
	}

	public function testValidateEmptyUsersCollection():void {
		$this->expectExceptionMessage('Empty signers list');

		$this->getService()->validateNewRequestToFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'userManager' => $this->user
		]);
	}

	public function testValidateUserCollectionNotArray():void {
		$this->expectExceptionMessage('Signers list needs to be an array');

		$this->getService()->validateNewRequestToFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => 'asdfg',
			'userManager' => $this->user
		]);
	}

	public function testValidateUserEmptyCollection():void {
		$this->expectExceptionMessage('Empty signers list');

		$this->getService()->validateNewRequestToFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => null,
			'userManager' => $this->user
		]);
	}

	public function testValidateSuccess():void {
		$actual = $this->getService()->validateNewRequestToFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				['identifyMethods' => [['method' => 'email', 'value' => 'jhondoe@test.coop']]]
			],
			'userManager' => $this->user
		]);
		$this->assertNull($actual);
	}

	public function testValidateSignersAllowsIdentifyMethodsPayload(): void {
		$service = $this->getService();
		$service->validateSigners([
			'signers' => [
				[
					'identifyMethods' => [
						['method' => 'email', 'value' => 'test@example.com'],
					],
				],
			],
		]);
		$this->addToAssertionCount(1);
	}

	public function testValidateSignersRejectsLegacyIdentifyPayload(): void {
		$this->expectExceptionMessage('No identify methods for signer');
		$this->signerValidator
			->method('validateIdentifySigners')
			->willThrowException(new LibresignException('No identify methods for signer'));

		$service = $this->getService();
		$service->validateSigners([
			'signers' => [
				['identify' => ['email' => 'test@example.com']],
			],
		]);
	}

	public function testAssociateToSignersCreatesSignRequestsUsingIdentifyMethods(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$data = [
			'status' => 9,
			'signers' => [[
				'displayName' => 'John Doe',
				'description' => 'Needs review',
				'notify' => 0,
				'status' => 4,
				'signingOrder' => 3,
				'identifyMethods' => [
					['method' => 'email', 'value' => 'john@example.com'],
					['method' => 'account', 'value' => 'john'],
				],
			]],
		];

		$this->signerValidator
			->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);

		$this->signRequestMapper
			->method('getByFileId')
			->with(77)
			->willReturn([]);

		$this->identifyMethodService
			->expects($this->once())
			->method('clearCache');

		$this->sequentialSigningService
			->expects($this->once())
			->method('resetOrderCounter');

		$this->sequentialSigningService
			->expects($this->once())
			->method('determineSigningOrder')
			->with(3)
			->willReturn(3);

		$expectedCalls = [
			[['email' => 'john@example.com'], 'John Doe', 'Needs review', false, 77, 3, 9, 4],
			[['account' => 'john'], 'John Doe', 'Needs review', false, 77, 3, 9, 4],
		];

		$this->signRequestService
			->expects($this->exactly(2))
			->method('createOrUpdateSignRequest')
			->willReturnCallback(function (
				array $identifyMethods,
				string $displayName,
				?string $description,
				bool $notify,
				int $fileId,
				int $signingOrder,
				?int $fileStatus,
				?int $signerStatus,
				ParticipantRole $participantRole = ParticipantRole::SIGNER,
				?callable $afterPersist = null,
			) use (&$expectedCalls): SignRequest {
				$expectedCall = array_shift($expectedCalls);
				$this->assertNotNull($expectedCall);
				[$expectedIdentifyMethods, $expectedDisplayName, $expectedDescription, $expectedNotify, $expectedFileId, $expectedSigningOrder, $expectedFileStatus, $expectedSignerStatus] = $expectedCall;
				$this->assertSame($expectedIdentifyMethods, $identifyMethods);
				$this->assertSame($expectedDisplayName, $displayName);
				$this->assertSame($expectedDescription, $description);
				$this->assertSame($expectedNotify, $notify);
				$this->assertSame($expectedFileId, $fileId);
				$this->assertSame($expectedSigningOrder, $signingOrder);
				$this->assertSame($expectedFileStatus, $fileStatus);
				$this->assertSame($expectedSignerStatus, $signerStatus);

				return new SignRequest();
			});

		$actual = self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);

		$this->assertCount(2, $actual);
		$this->assertSame([], $expectedCalls);
	}

	public static function activationAfterSavingSignersProvider(): array {
		return [
			'request sent' => [FileStatus::ABLE_TO_SIGN->value, FileStatus::ABLE_TO_SIGN->value, true],
			'request partially signed' => [FileStatus::PARTIAL_SIGNED->value, FileStatus::PARTIAL_SIGNED->value, true],
			'request not sent yet' => [FileStatus::DRAFT->value, FileStatus::DRAFT->value, false],
			'sent request saved with a DRAFT payload' => [FileStatus::ABLE_TO_SIGN->value, FileStatus::DRAFT->value, false],
			'no status supplied' => [FileStatus::ABLE_TO_SIGN->value, null, true],
			'signed' => [FileStatus::SIGNED->value, FileStatus::ABLE_TO_SIGN->value, false],
			'deleted' => [FileStatus::DELETED->value, FileStatus::ABLE_TO_SIGN->value, false],
			'canceled' => [FileStatus::CANCELED->value, FileStatus::ABLE_TO_SIGN->value, false],
			'signing in progress' => [FileStatus::SIGNING_IN_PROGRESS->value, FileStatus::ABLE_TO_SIGN->value, true],
			'partially signed and sent again' => [FileStatus::PARTIAL_SIGNED->value, FileStatus::ABLE_TO_SIGN->value, true],
			'new envelope sent with its signers' => [FileStatus::DRAFT->value, FileStatus::ABLE_TO_SIGN->value, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('activationAfterSavingSignersProvider')]
	public function testSavingSignersActivatesTheOrderTheWorkflowHasReached(int $storedStatus, ?int $fileStatus, bool $activates): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);
		$file->setStatus($storedStatus);
		$data = [
			'status' => $fileStatus,
			'signers' => [
				['displayName' => 'Notified', 'signingOrder' => 2, 'identifyMethods' => [['method' => 'account', 'value' => 'notified']]],
				['displayName' => 'Silent', 'signingOrder' => 2, 'notify' => 0, 'identifyMethods' => [['method' => 'account', 'value' => 'silent']]],
			],
		];

		$this->signerValidator->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);
		$this->signRequestMapper->method('getByFileId')->with(77)->willReturn([]);
		$this->sequentialSigningService->method('determineSigningOrder')->willReturn(2);

		$saved = [];
		foreach ([11, 12] as $id) {
			$signRequest = new SignRequest();
			$signRequest->setId($id);
			$saved[] = $signRequest;
		}
		$this->signRequestService->method('createOrUpdateSignRequest')
			->willReturnOnConsecutiveCalls(...$saved);

		$this->sequentialSigningService->expects($activates ? $this->once() : $this->never())
			->method('activateCurrentOrder')
			->with(77)
			->willReturn($saved);

		$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$this->identifyMethodService->expects($activates ? $this->once() : $this->never())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(11)
			->willReturn(['account' => [$identifyMethod]]);
		$identifyMethod->expects($activates ? $this->once() : $this->never())
			->method('willNotifyUser')
			->with(true);
		$identifyMethod->expects($activates ? $this->once() : $this->never())
			->method('notify')
			->with($this->stringStartsWith('sign-request-write:'));

		self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);
	}

	public function testOrderedSendNotifiesOnlyTheSignerReadyAfterAllWrites(): void {
		$file = new File();
		$file->setId(77);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$later = new SignRequest();
		$later->setId(11);
		$later->setStatusEnum(SignRequestStatus::DRAFT);
		$first = new SignRequest();
		$first->setId(12);
		$first->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);

		$this->signerValidator->method('normalizeRequestSigners')->willReturnArgument(0);
		$this->sequentialSigningService->method('isOrderedNumericFlow')->willReturn(true);
		$this->sequentialSigningService->method('determineSigningOrder')->willReturnArgument(0);
		$this->signRequestMapper->method('getByFileId')->willReturnOnConsecutiveCalls([], [$later, $first], [$later, $first], [$later, $first]);
		$this->signRequestService->expects($this->exactly(2))->method('createOrUpdateSignRequest')
			->with($this->anything(), $this->anything(), $this->anything(), false)
			->willReturnOnConsecutiveCalls($later, $first);
		$this->sequentialSigningService->expects($this->once())->method('activateCurrentOrder')->willReturn([]);
		$method = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$this->identifyMethodService->expects($this->once())->method('getIdentifyMethodsFromSignRequestId')
			->with(12)->willReturn(['account' => [$method]]);
		$method->expects($this->once())->method('notify');
		self::invokePrivate($this->getService(), 'associateToSigners', [[
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'signers' => [
				['signingOrder' => 2, 'identifyMethods' => [['method' => 'account', 'value' => 'riley']]],
				['signingOrder' => 1, 'identifyMethods' => [['method' => 'account', 'value' => 'alex']]],
			],
		], $file]);
	}

	public static function failuresAfterActivationStarted(): array {
		return [
			'an activation update fails' => ['activation'],
			'notifying an activated signer fails' => ['notification'],
			'a later write of the save fails' => ['visible elements'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('failuresAfterActivationStarted')]
	public function testRollingBackASaveEvictsTheSignersItMayHaveActivatedFromTheCache(string $failingStep): void {
		$file = $this->storedFile(77, FileStatus::ABLE_TO_SIGN);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$this->fileMapper->method('getByIdForUpdate')->with(77)->willReturn($file);
		$this->fileStatusService->method('updateFileStatusIfUpgrade')->willReturnArgument(0);
		$this->signerValidator->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);
		$this->sequentialSigningService->method('determineSigningOrder')->willReturn(2);
		$next = new SignRequest();
		$next->setId(11);
		$next->setFileId(77);
		$next->setStatusEnum(SignRequestStatus::DRAFT);
		$signed = new SignRequest();
		$signed->setId(10);
		$signed->setStatusEnum(SignRequestStatus::SIGNED);
		$this->signRequestMapper->method('getByFileId')->willReturn([$signed, $next]);
		$this->signRequestMapper->method('getById')->willReturn($next);
		$this->signRequestService->method('createOrUpdateSignRequest')->willReturn($next);
		$failure = new \RuntimeException('synthetic ' . $failingStep . ' failure');
		$activation = $this->sequentialSigningService->expects($this->once())
			->method('activateCurrentOrder')
			->with(77);
		if ($failingStep === 'activation') {
			$activation->willThrowException($failure);
		} else {
			$activation->willReturn([$next]);
		}
		$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestId')->willReturn(['account' => [$identifyMethod]]);
		if ($failingStep === 'notification') {
			$identifyMethod->method('notify')->willThrowException($failure);
		}
		if ($failingStep === 'visible elements') {
			$this->fileElementService->method('saveVisibleElement')->willThrowException($failure);
		} else {
			$this->fileElementService->expects($this->never())->method('saveVisibleElement');
		}
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		// Only the signer that activation could change is evicted.
		$this->signRequestMapper->expects($this->once())
			->method('invalidateEntityCache')
			->with($this->identicalTo($next));

		try {
			$this->getService()->save([
				'uuid' => 'activation-rollback',
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => [['displayName' => 'Next', 'signingOrder' => 2, 'identifyMethods' => [['method' => 'account', 'value' => 'next']]]],
				'visibleElements' => [['type' => 'signature', 'fileId' => 77, 'signRequestId' => 11]],
			]);
			$this->fail('The failure must roll the save back.');
		} catch (\RuntimeException $e) {
			$this->assertSame($failure, $e);
		}
	}

	public function testAssociateToSignersSharesOneEventPerExplicitWriteAcrossIdentifyMethods(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);
		$data = [
			'status' => 1,
			'signers' => [[
				'displayName' => 'Signer',
				'identifyMethods' => [
					['method' => 'email', 'value' => 'signer@example.invalid'],
					['method' => 'account', 'value' => 'signer'],
				],
			]],
		];

		$this->signerValidator->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);
		$this->signRequestMapper->method('getByFileId')->with(77)->willReturn([]);
		$this->sequentialSigningService->method('determineSigningOrder')->willReturn(1);

		$events = [];
		$this->signRequestService->expects($this->exactly(4))
			->method('createOrUpdateSignRequest')
			->willReturnCallback(static function (
				array $identifyMethods,
				string $displayName,
				?string $description,
				bool $notify,
				int $fileId,
				int $signingOrder = 0,
				?int $fileStatus = null,
				?int $signerStatus = null,
				ParticipantRole $participantRole = ParticipantRole::SIGNER,
				?callable $afterPersist = null,
				?string $deliveryEventId = null,
			) use (&$events): SignRequest {
				$events[] = $deliveryEventId;
				return new SignRequest();
			});

		self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);
		self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);

		$this->assertCount(4, $events);
		$this->assertNotEmpty($events[0]);
		$this->assertSame($events[0], $events[1]);
		$this->assertNotSame($events[0], $events[2]);
		$this->assertSame($events[2], $events[3]);
	}

	public function testAssociateToSignersPersistsGeolocationRequirementForEachIdentifyMethod(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$data = [
			'status' => 9,
			'signers' => [[
				'displayName' => 'John Doe',
				'deviceGeolocationRequired' => true,
				'identifyMethods' => [
					['method' => 'email', 'value' => 'john@example.com'],
					['method' => 'account', 'value' => 'john'],
				],
			]],
		];

		$this->signerValidator
			->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);

		$this->signRequestMapper
			->method('getByFileId')
			->with(77)
			->willReturn([]);

		$this->identifyMethodService
			->method('clearCache');

		$this->sequentialSigningService
			->method('resetOrderCounter');

		$this->sequentialSigningService
			->method('determineSigningOrder')
			->willReturn(1);

		$signRequestCounter = 0;
		$this->signRequestService
			->method('createOrUpdateSignRequest')
			->willReturnCallback(function (
				array $identifyMethods,
				string $displayName,
				?string $description,
				bool $notify,
				int $fileId,
				int $signingOrder = 0,
				?int $fileStatus = null,
				?int $signerStatus = null,
				ParticipantRole $participantRole = ParticipantRole::SIGNER,
				?callable $afterPersist = null,
			) use (&$signRequestCounter): SignRequest {
				$signRequest = new SignRequest();
				$signRequest->setId(500 + ++$signRequestCounter);

				if ($afterPersist !== null) {
					$afterPersist($signRequest);
				}

				return $signRequest;
			});

		$this->signerGeolocationPolicyService
			->expects($this->exactly(2))
			->method('persistEffectiveRequirement')
			->with(
				$this->callback(static fn (SignRequest $signRequest): bool => in_array($signRequest->getId(), [501, 502], true)),
				$file,
				true,
			);

		$actual = self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);

		$this->assertCount(2, $actual);
	}

	public function testAssociateToSignersPreservesFrozenGeolocationWhenFlagOmitted(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$data = [
			'status' => 9,
			'signers' => [[
				'displayName' => 'John Doe',
				'identifyMethods' => [
					['method' => 'email', 'value' => 'john@example.com'],
				],
			]],
		];

		$this->signerValidator
			->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);

		$this->signRequestMapper
			->method('getByFileId')
			->with(77)
			->willReturn([]);

		$this->identifyMethodService
			->method('clearCache');

		$this->sequentialSigningService
			->method('resetOrderCounter');

		$this->sequentialSigningService
			->method('determineSigningOrder')
			->willReturn(1);

		$this->signRequestService
			->method('createOrUpdateSignRequest')
			->willReturnCallback(function (
				array $identifyMethods,
				string $displayName,
				?string $description,
				bool $notify,
				int $fileId,
				int $signingOrder = 0,
				?int $fileStatus = null,
				?int $signerStatus = null,
				ParticipantRole $participantRole = ParticipantRole::SIGNER,
				?callable $afterPersist = null,
			): SignRequest {
				$signRequest = new SignRequest();
				$signRequest->setId(601);
				$signRequest->setMetadata(['deviceGeolocationRequirement' => 'required']);

				if ($afterPersist !== null) {
					$afterPersist($signRequest);
				}

				return $signRequest;
			});

		$this->signerGeolocationPolicyService
			->expects($this->once())
			->method('getFrozenRequirement')
			->willReturn(\OCA\Libresign\Enum\SignerGeolocationMode::REQUIRED);

		$this->signerGeolocationPolicyService
			->expects($this->never())
			->method('persistEffectiveRequirement');

		$actual = self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);

		$this->assertCount(1, $actual);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerAssociateToSignersStoresSendSignedCopy')]
	public function testAssociateToSignersStoresSendSignedCopy(
		array $signerFields,
		array $staleLoadedMetadata,
		array $liveDatabaseMetadata,
		array $expectedPersistedMetadata,
		bool $expectsMutation,
	): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$data = [
			'status' => 9,
			'signers' => [[
				'displayName' => 'John Doe',
				'identifyMethods' => [
					['method' => 'email', 'value' => 'john@example.com'],
				],
				...$signerFields,
			]],
		];

		$this->signerValidator
			->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);
		$this->signRequestMapper
			->method('getByFileId')
			->willReturn([]);
		$this->sequentialSigningService
			->method('determineSigningOrder')
			->willReturn(1);

		$signRequest = new SignRequest();
		$signRequest->setId(701);
		$signRequest->setMetadata($staleLoadedMetadata);
		$this->signRequestService
			->method('createOrUpdateSignRequest')
			->willReturnCallback(function (
				array $identifyMethods,
				string $displayName,
				?string $description,
				bool $notify,
				int $fileId,
				int $signingOrder = 0,
				?int $fileStatus = null,
				?int $signerStatus = null,
				ParticipantRole $participantRole = ParticipantRole::SIGNER,
				?callable $afterPersist = null,
			) use ($signRequest): SignRequest {
				if ($afterPersist !== null) {
					$afterPersist($signRequest);
				}
				return $signRequest;
			});

		$persistedSnapshot = null;
		$this->signRequestMapper
			->expects($this->never())
			->method('update');
		$this->signRequestMapper
			->method('mutateMetadata')
			->willReturnCallback(static function (SignRequest $target, callable $mutator) use ($liveDatabaseMetadata, &$persistedSnapshot): SignRequest {
				$fromDb = new SignRequest();
				$fromDb->setId($target->getId());
				$fromDb->setMetadata($mutator($liveDatabaseMetadata));
				$persistedSnapshot = $fromDb->getMetadata();
				return $fromDb;
			});

		self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);

		if ($expectsMutation) {
			$this->assertSame($expectedPersistedMetadata, $persistedSnapshot);
			$this->assertSame($expectedPersistedMetadata, $signRequest->getMetadata());
		} else {
			$this->assertNull($persistedSnapshot);
			$this->assertSame($expectedPersistedMetadata, $signRequest->getMetadata());
		}
	}

	public static function providerAssociateToSignersStoresSendSignedCopy(): array {
		return [
			'enabled flag mutates live DB metadata and preserves concurrent grant' => [
				['sendSignedCopy' => true],
				['notify' => []],
				['notify' => [['method' => 'mail']], 'signed_copy' => ['secret_hash' => 'live-grant']],
				['notify' => [['method' => 'mail']], 'signed_copy' => ['secret_hash' => 'live-grant'], 'sendSignedCopy' => true],
				true,
			],
			'disabled flag removes stored choice while preserving concurrent grant' => [
				['sendSignedCopy' => false],
				['sendSignedCopy' => true],
				['sendSignedCopy' => true, 'notify' => [], 'signed_copy' => ['secret_hash' => 'live-grant']],
				['notify' => [], 'signed_copy' => ['secret_hash' => 'live-grant']],
				true,
			],
			'omitted flag leaves stored metadata untouched without mutating' => [
				[],
				['sendSignedCopy' => true],
				['sendSignedCopy' => true],
				['sendSignedCopy' => true],
				false,
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerAssociateToSignersForwardsSignerDescription')]
	public function testAssociateToSignersForwardsSignerDescription(array $signer, ?string $expectedDescription): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$data = [
			'signers' => [array_merge([
				'displayName' => 'John Doe',
				'identifyMethods' => [
					['method' => 'email', 'value' => 'john@example.com'],
				],
			], $signer)],
		];

		$this->signerValidator
			->method('normalizeRequestSigners')
			->willReturnCallback(static fn (array $signers): array => $signers);

		$this->signRequestMapper
			->method('getByFileId')
			->with(77)
			->willReturn([]);

		$this->sequentialSigningService
			->method('determineSigningOrder')
			->willReturn(1);

		$this->signRequestService
			->expects($this->once())
			->method('createOrUpdateSignRequest')
			->with(
				$this->anything(),
				$this->anything(),
				$this->identicalTo($expectedDescription),
			)
			->willReturn(new SignRequest());

		self::invokePrivate($this->getService(), 'associateToSigners', [$data, $file]);
	}

	public static function providerAssociateToSignersForwardsSignerDescription(): array {
		return [
			'omitted description keeps the current message' => [[], null],
			'null description keeps the current message' => [['description' => null], null],
			'empty description clears the current message' => [['description' => ''], ''],
			'new description replaces the current message' => [['description' => 'New message'], 'New message'],
		];
	}

	public function testDeleteIdentifyMethodIfNotExitsKeepsMatchingIdentifyMethods(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$signRequest = new SignRequest();
		$signRequest->setId(501);

		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('email');
		$entity->setIdentifierValue('john@example.com');

		$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($entity);

		$this->signerValidator
			->expects($this->once())
			->method('normalizeRequestSigners')
			->with([['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]])
			->willReturn([['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]]);

		$this->signRequestMapper
			->expects($this->once())
			->method('getByFileId')
			->with(77)
			->willReturn([$signRequest]);

		$this->identifyMethodService
			->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(501)
			->willReturn(['email' => [$identifyMethod]]);

		$service = $this->getMockBuilder(RequestSignatureService::class)
			->setConstructorArgs([
				$this->fileService,
				$this->l10n,
				$this->identifyMethodService,
				$this->signRequestMapper,
				$this->userManager,
				$this->fileMapper,
				$this->identifyMethodMapper,
				$this->pdfMetadataExtractor,
				$this->fileElementService,
				$this->fileElementMapper,
				$this->folderService,
				$this->mimeTypeDetector,
				$this->fileInputValidator,
				$this->signingRequestValidator,
				$this->signerValidator,
				$this->client,
				$this->docMdpHandler,
				$this->loggerInterface,
				$this->sequentialSigningService,
				$this->appConfig,
				$this->fileStatusService,
				$this->docMdpConfigService,
				$this->envelopeService,
				$this->envelopeFileRelocator,
				$this->uploadHelper,
				$this->signRequestService,
				$this->filePolicyApplier,
				$this->signerGeolocationPolicyService,
				$this->signerRemovalService,
				$this->createMock(\OCP\IDBConnection::class),
				$this->createMock(\OCA\Libresign\Service\NotificationDeliveryService::class),
				$this->webhooks,
			])
			->onlyMethods(['unassociateToUser'])
			->getMock();

		$service->expects($this->never())
			->method('unassociateToUser');

		self::invokePrivate($service, 'deleteIdentifyMethodIfNotExits', [
			[['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]],
			$file,
		]);
	}

	public function testDeleteIdentifyMethodIfNotExitsRemovesMissingIdentifyMethods(): void {
		$file = new \OCA\Libresign\Db\File();
		$file->setId(77);

		$signRequest = new SignRequest();
		$signRequest->setId(501);

		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('email');
		$entity->setIdentifierValue('old@example.com');

		$identifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($entity);

		$this->signerValidator
			->expects($this->once())
			->method('normalizeRequestSigners')
			->with([['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]])
			->willReturn([['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]]);

		$this->signRequestMapper
			->expects($this->once())
			->method('getByFileId')
			->with(77)
			->willReturn([$signRequest]);

		$this->identifyMethodService
			->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestId')
			->with(501)
			->willReturn(['email' => [$identifyMethod]]);

		$service = $this->getMockBuilder(RequestSignatureService::class)
			->setConstructorArgs([
				$this->fileService,
				$this->l10n,
				$this->identifyMethodService,
				$this->signRequestMapper,
				$this->userManager,
				$this->fileMapper,
				$this->identifyMethodMapper,
				$this->pdfMetadataExtractor,
				$this->fileElementService,
				$this->fileElementMapper,
				$this->folderService,
				$this->mimeTypeDetector,
				$this->fileInputValidator,
				$this->signingRequestValidator,
				$this->signerValidator,
				$this->client,
				$this->docMdpHandler,
				$this->loggerInterface,
				$this->sequentialSigningService,
				$this->appConfig,
				$this->fileStatusService,
				$this->docMdpConfigService,
				$this->envelopeService,
				$this->envelopeFileRelocator,
				$this->uploadHelper,
				$this->signRequestService,
				$this->filePolicyApplier,
				$this->signerGeolocationPolicyService,
				$this->signerRemovalService,
				$this->createMock(\OCP\IDBConnection::class),
				$this->createMock(\OCA\Libresign\Service\NotificationDeliveryService::class),
				$this->webhooks,
			])
			->onlyMethods(['unassociateToUser'])
			->getMock();

		$service->expects($this->once())
			->method('unassociateToUser')
			->with(77, 501);

		self::invokePrivate($service, 'deleteIdentifyMethodIfNotExits', [
			[['identifyMethods' => [['method' => 'email', 'value' => 'john@example.com']]]],
			$file,
		]);
	}

	#[DataProvider('dataGetFileMetadata')]
	public function testGetFileMetadata(string $extension, array $expected): void {
		$inputFile = $this->createMock(\OC\Files\Node\File::class);
		$inputFile
			->method('getExtension')
			->willReturn($extension);
		$this->pdfMetadataExtractor
			->method('setFile')
			->willReturn($this->pdfMetadataExtractor);
		$this->pdfMetadataExtractor
			->method('getPageDimensions')
			->willReturn(['isValid' => true]);
		$actual = self::invokePrivate($this->getService(), 'getFileMetadata', [$inputFile]);
		$this->assertEquals($expected, $actual);
	}

	public static function dataGetFileMetadata(): array {
		return [
			['pdfff', ['extension' => 'pdfff']],
			['', []],
			['PDF', ['extension' => 'pdf', 'isValid' => true, 'pdfVersion' => '']],
		];
	}

	#[DataProvider('dataSaveVisibleElements')]
	public function testSaveVisibleElements(array $elements):void {
		$libreSignFile = new \OCA\Libresign\Db\File();
		if ($elements !== []) {
			$libreSignFile->setId(1);
			$signRequest = new SignRequest();
			$signRequest->setFileId(1);
			$this->signRequestMapper->method('getById')->willReturn($signRequest);
			$this->fileElementService
				->expects($this->exactly(count($elements)))
				->method('saveVisibleElement');
		}
		$actual = self::invokePrivate($this->getService(), 'saveVisibleElements', [
			['visibleElements' => $elements], $libreSignFile
		]);
		$this->assertSameSize($elements, $actual);
	}

	public static function dataSaveVisibleElements():array {
		return [
			[[]],
			[[['fileId' => 1, 'signRequestId' => 1]]],
			[[['fileId' => 1, 'signRequestId' => 1], ['fileId' => 1, 'signRequestId' => 1]]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSaveVisibleElementsOfEnvelope')]
	public function testSaveVisibleElementsOfEnvelopeResolvesSignRequestId(
		int $inputSignRequestId,
		int $resolvedSignRequestFileId,
		int $expectedPersistedSignRequestId,
		array $childrenSignRequests,
		bool $shouldTranslate,
	): void {
		$libreSignFile = new \OCA\Libresign\Db\File();
		$libreSignFile->setId(544);
		$libreSignFile->setNodeType('envelope');

		$resolvedSignRequest = new SignRequest();
		$resolvedSignRequest->setId($inputSignRequestId);
		$resolvedSignRequest->setFileId($resolvedSignRequestFileId);

		$childFile = new \OCA\Libresign\Db\File();
		$childFile->setId(545);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$childFile]);

		$this->signRequestMapper
			->method('getById')
			->with($inputSignRequestId)
			->willReturn($resolvedSignRequest);

		if ($shouldTranslate) {
			$this->signRequestMapper
				->expects($this->once())
				->method('getByEnvelopeChildrenAndIdentifyMethod')
				->with(544, $inputSignRequestId)
				->willReturn($childrenSignRequests);
		} else {
			$this->signRequestMapper
				->expects($this->never())
				->method('getByEnvelopeChildrenAndIdentifyMethod');
		}

		$this->fileElementService
			->expects($this->once())
			->method('saveVisibleElement')
			->willReturnCallback(function (array $element) use ($expectedPersistedSignRequestId): \OCA\Libresign\Db\FileElement {
				$this->assertSame(545, $element['fileId']);
				$this->assertSame($expectedPersistedSignRequestId, $element['signRequestId']);
				return new FileElement();
			});

		$actual = self::invokePrivate($this->getService(), 'saveVisibleElements', [[
			'visibleElements' => [[
				'fileId' => 545,
				'signRequestId' => $inputSignRequestId,
				'coordinates' => ['page' => 1, 'left' => 100, 'top' => 20, 'width' => 300, 'height' => 100],
			]],
		], $libreSignFile]);

		$this->assertCount(1, $actual);
	}

	public static function providerSaveVisibleElementsOfEnvelope(): array {
		$childSignRequest603 = new SignRequest();
		$childSignRequest603->setId(603);
		$childSignRequest603->setFileId(545);

		$otherChildSignRequest = new SignRequest();
		$otherChildSignRequest->setId(999);
		$otherChildSignRequest->setFileId(999);

		return [
			'keeps child signRequestId when already points to file child' => [
				'inputSignRequestId' => 603,
				'resolvedSignRequestFileId' => 545,
				'expectedPersistedSignRequestId' => 603,
				'childrenSignRequests' => [],
				'shouldTranslate' => false,
			],
			'translates envelope signRequestId to matching child signRequestId' => [
				'inputSignRequestId' => 602,
				'resolvedSignRequestFileId' => 544,
				'expectedPersistedSignRequestId' => 603,
				'childrenSignRequests' => [$otherChildSignRequest, $childSignRequest603],
				'shouldTranslate' => true,
			],
		];
	}

	public function testParallelFlowIgnoresSignerDraftStatusWhenFileIsAbleToSign(): void {
		$sequentialSigningService = $this->createMock(SequentialSigningService::class);
		$sequentialSigningService
			->method('isOrderedNumericFlow')
			->willReturn(false); // Parallel flow

		$fileStatusService = $this->createStub(FileStatusService::class);
		$statusCacheService = $this->createStub(StatusCacheService::class);
		$statusService = new StatusService(
			$sequentialSigningService,
			$fileStatusService,
			$statusCacheService,
			new StatusUpdatePolicy()
		);

		// File status is ABLE_TO_SIGN (1)
		$fileStatus = \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value;

		// Signer status is DRAFT (0) - as sent by frontend
		$signerStatus = \OCA\Libresign\Enum\SignRequestStatus::DRAFT->value;

		$result = $statusService->determineInitialStatus(
			1, // signingOrder
			123, // fileId
			$fileStatus,
			$signerStatus,
			null, // currentStatus
		);

		// In parallel flow with ABLE_TO_SIGN file status, signer should be ABLE_TO_SIGN
		$this->assertSame(
			\OCA\Libresign\Enum\SignRequestStatus::ABLE_TO_SIGN,
			$result,
			'Parallel flow should set all signers to ABLE_TO_SIGN when file status is ABLE_TO_SIGN'
		);
	}

	public function testOrderedFlowRespectsSigningOrderWhenFileIsAbleToSign(): void {
		$sequentialSigningService = $this->createMock(SequentialSigningService::class);
		$sequentialSigningService
			->method('isOrderedNumericFlow')
			->willReturn(true); // Ordered flow

		$fileStatusService = $this->createStub(FileStatusService::class);
		$statusCacheService = $this->createStub(StatusCacheService::class);
		$statusService = new StatusService(
			$sequentialSigningService,
			$fileStatusService,
			$statusCacheService,
			new StatusUpdatePolicy()
		);

		$fileStatus = \OCA\Libresign\Enum\FileStatus::ABLE_TO_SIGN->value;
		$signerStatus = \OCA\Libresign\Enum\SignRequestStatus::DRAFT->value;

		// First signer (order 1) should be ABLE_TO_SIGN
		$result1 = $statusService->determineInitialStatus(
			1, 123, $fileStatus, $signerStatus, null
		);
		$this->assertSame(
			\OCA\Libresign\Enum\SignRequestStatus::ABLE_TO_SIGN,
			$result1,
			'First signer in ordered flow should be ABLE_TO_SIGN'
		);

		// Second signer (order 2) should remain DRAFT
		$result2 = $statusService->determineInitialStatus(
			2, 123, $fileStatus, $signerStatus, null
		);
		$this->assertSame(
			\OCA\Libresign\Enum\SignRequestStatus::DRAFT,
			$result2,
			'Second signer in ordered flow should remain DRAFT until first signs'
		);
	}

	/**
	 * Regression test for issue #7343.
	 *
	 * processFileData() must extract the inner `file` descriptor
	 * and pass it to FileService::getNodeFromData(), not the whole
	 * item (which would create a double-nested `file.file.path`
	 * and trigger "No file source provided").
	 */
	public function testSaveEnvelopeExtractsFileDescriptorFromNestedFilesArrayItems(): void {
		$service = $this->getService(['saveFile']);

		$envelope = new \OCA\Libresign\Db\File();
		$envelope->setId(10);

		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(99);

		$nodeA = $this->createStub(\OCP\Files\Node::class);
		$nodeB = $this->createStub(\OCP\Files\Node::class);

		$childA = new \OCA\Libresign\Db\File();
		$childA->setId(11);
		$childB = new \OCA\Libresign\Db\File();
		$childB->setId(12);

		$this->user->method('getUID')->willReturn('testuser');
		$this->envelopeService->method('validateEnvelopeConstraints');
		$this->envelopeService->method('createEnvelope')->willReturn($envelope);
		$this->envelopeService->method('getEnvelopeFolder')->willReturn($folder);
		$this->envelopeService->method('addFileToEnvelope')->willReturn(new \OCA\Libresign\Db\File());

		// KEY assertion: getNodeFromData must receive the inner file descriptor,
		// not the doubled-nested wrapper { file: { path }, name }.
		$this->fileService->expects($this->exactly(2))
			->method('getNodeFromData')
			->with($this->callback(fn (array $data): bool => isset($data['file']['path']) && !isset($data['file']['file'])))
			->willReturnOnConsecutiveCalls($nodeA, $nodeB);

		$this->envelopeFileRelocator->method('ensureFileInEnvelopeFolder')
			->willReturnOnConsecutiveCalls($nodeA, $nodeB);

		$service->method('saveFile')->willReturnOnConsecutiveCalls($childA, $childB);

		$result = $service->saveEnvelope([
			'files' => [
				['file' => ['path' => '/A/file1.pdf'], 'name' => 'file1'],
				['file' => ['path' => '/B/file2.pdf'], 'name' => 'file2'],
			],
			'name' => 'My Envelope',
			'userManager' => $this->user,
			'settings' => [],
			'signers' => [],
			'status' => \OCA\Libresign\Enum\FileStatus::DRAFT->value,
			'visibleElements' => [],
		]);

		$this->assertSame($envelope, $result['envelope']);
		$this->assertCount(2, $result['files']);
	}
}
