<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\File\FileListService;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\SignatureRejectionPolicyConfig;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionPolicyService;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionVisibilityService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\Files\File as NodeFile;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

final class FileListServiceTest extends TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private FileElementService&MockObject $fileElementService;
	private FileMapper&MockObject $fileMapper;
	private IURLGenerator&MockObject $urlGenerator;
	private IAppConfig&MockObject $appConfig;
	private IL10N&Stub $l10n;
	private IUserManager&MockObject $userManager;
	private FolderService&MockObject $folderService;
	private SignatureRejectionVisibilityService $signatureRejectionVisibilityService;
	/** @var array<string, mixed> */
	private ?SignatureRejectionPolicyConfig $rejectionPolicy = null;
	private IUser&MockObject $user;

	public function setUp(): void {
		parent::setUp();

		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->fileElementService = $this->createMock(FileElementService::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->l10n = $this->createStub(IL10N::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->folderService = $this->createMock(FolderService::class);
		$signatureRejectionPolicyService = $this->createMock(SignatureRejectionPolicyService::class);
		$signatureRejectionPolicyService->method('getConfig')->willReturnCallback(fn (): SignatureRejectionPolicyConfig => $this->rejectionPolicy ?? SignatureRejectionPolicyConfig::defaults());
		$visibilityL10n = $this->createMock(IL10N::class);
		$visibilityL10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$this->signatureRejectionVisibilityService = new SignatureRejectionVisibilityService($signatureRejectionPolicyService, $visibilityL10n);

		$this->user = $this->createMock(IUser::class);
	}

	private function getService(): FileListService {
		return new FileListService(
			$this->signRequestMapper,
			$this->identifyMethodService,
			$this->fileElementService,
			$this->fileMapper,
			$this->urlGenerator,
			$this->appConfig,
			$this->l10n,
			$this->userManager,
			$this->folderService,
			$this->signatureRejectionVisibilityService,
		);
	}

	public function testPublicFileMetadataExcludesInternalReadyTransitionId(): void {
		$file = self::createFileEntity(1, 'file', 'contract.pdf', [
			'ready_event_id' => 'private-transition-identifier',
			'filesCount' => 1,
			'purpose' => 'signature',
		]);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$summary = $service->formatSingleFile($this->user, $file);
		$details = $service->formatFileWithChildren($file, [], $this->user);

		foreach ([$summary, $details] as $response) {
			$this->assertArrayNotHasKey('ready_event_id', $response['metadata']);
			$this->assertSame('signature', $response['metadata']['purpose']);
		}
		$this->assertSame('private-transition-identifier', $file->getMetadata()['ready_event_id']);
	}

	#[DataProvider('provideNodeTypeScenarios')]
	public function testFormatSingleFileStructureByNodeType(
		string $nodeType,
		array $metadata,
		int $expectedFilesCount,
		bool $expectFilesArrayEmpty,
	): void {
		$file = self::createFileEntity(1, $nodeType, 'document.pdf', $metadata);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertArrayHasKey('nodeType', $result);
		$this->assertEquals($nodeType, $result['nodeType']);
		$this->assertEquals($expectedFilesCount, $result['filesCount']);
		$this->assertArrayHasKey('files', $result);

		if ($expectFilesArrayEmpty) {
			$this->assertEmpty($result['files']);
		} else {
			$this->assertNotEmpty($result['files']);
			$this->assertEquals($file->getId(), $result['files'][0]['fileId']);
		}
	}

	public static function provideNodeTypeScenarios(): array {
		return [
			'simple file has single file in array' => ['file', [], 1, false],
			'envelope without metadata has zero count' => ['envelope', [], 0, true],
			'envelope with metadata reflects count' => ['envelope', ['filesCount' => 3], 3, true],
		];
	}

	public function testIdFieldUsesNodeIdInsteadOfFileId(): void {
		$file = self::createFileEntity(123, 'file', 'doc.pdf');
		$file->setNodeId(456);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertEquals(123, $result['id']);
		$this->assertEquals(456, $result['nodeId']);
		$this->assertArrayNotHasKey('fileId', $result);
	}

	#[DataProvider('provideSignatureFlowScenarios')]
	public function testSignatureFlowConvertedToEnum(int $numericFlow, string $expectedEnumValue): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setSignatureFlow($numericFlow);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertEquals($expectedEnumValue, $result['signatureFlow']);
	}

	public static function provideSignatureFlowScenarios(): array {
		return [
			'none' => [0, 'none'],
			'parallel' => [1, 'parallel'],
			'ordered numeric' => [2, 'ordered_numeric'],
		];
	}

	/** @param array<string, mixed> $metadata */
	#[DataProvider('providePolicySnapshotFreezeStates')]
	public function testEveryFilePayloadTellsWhetherThePolicySnapshotIsFrozen(int $status, array $metadata, bool $expected): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf', $metadata);
		$file->setStatus($status);
		$this->appConfig->method('getValueInt')->willReturn(100);
		$this->signRequestMapper->method('getFilesAssociatedFilesWithMe')->willReturn([
			'data' => [$file],
			'pagination' => new class {
				public function setRouteName(string $routeName): void {
				}

				public function getPagination(int $page, int $length, array $filter): array {
					return [];
				}
			},
		]);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$service = $this->getService();

		$this->assertSame($expected, $service->formatSingleFile($this->user, $file)['policySnapshotFrozen']);
		$this->assertSame($expected, $service->formatFileWithChildren($file, [], $this->user)['policySnapshotFrozen']);
		$summaries = $service->listAssociatedFilesOfSignFlow($this->user, 1, 100, [], [], false);
		$this->assertSame($expected, $summaries['data'][0]['policySnapshotFrozen']);
	}

	public function testTheSignPagePayloadDoesNotTellWhetherThePolicySnapshotIsFrozen(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$service = $this->getService();

		$this->assertArrayNotHasKey('policySnapshotFrozen', $service->formatSingleFileForSignRequest($file));
		$this->assertArrayNotHasKey('policySnapshotFrozen', $service->formatEnvelopeChildFilesForSignRequest([$file], [])[0]);
	}

	public function testEveryFilePayloadOfADraftDocumentTellsItIsFrozenWhenItsEnvelopeWasSent(): void {
		$envelope = self::createFileEntity(50, 'envelope', 'envelope', ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00']);
		$envelope->setStatus(0);
		$documents = [self::createFileEntity(1, 'file', 'a.pdf'), self::createFileEntity(2, 'file', 'b.pdf')];
		foreach ($documents as $document) {
			$document->setStatus(0);
			$document->setParentFileId(50);
		}
		$this->fileMapper->method('getById')->with(50)->willReturn($envelope);
		$this->appConfig->method('getValueInt')->willReturn(100);
		$this->signRequestMapper->method('getFilesAssociatedFilesWithMe')->willReturn([
			'data' => $documents,
			'pagination' => new class {
				public function setRouteName(string $routeName): void {
				}

				public function getPagination(int $page, int $length, array $filter): array {
					return [];
				}
			},
		]);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getByFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$service = $this->getService();

		$this->assertTrue($service->formatSingleFile($this->user, $documents[0])['policySnapshotFrozen']);
		$this->assertTrue($service->formatFileWithChildren($documents[0], [], $this->user)['policySnapshotFrozen']);
		foreach ([false, true] as $details) {
			$list = $service->listAssociatedFilesOfSignFlow($this->user, 1, 100, ['parentFileId' => 50], [], $details);
			$this->assertSame([true, true], array_column($list['data'], 'policySnapshotFrozen'));
		}
	}

	public function testAListPageLoadsEachEnvelopeOnceAndReusesTheOnesItAlreadyHas(): void {
		$listedEnvelope = self::createFileEntity(50, 'envelope', 'listed');
		$documents = [];
		foreach ([[1, 50], [2, 60], [3, 60]] as [$id, $parentId]) {
			$documents[] = $document = self::createFileEntity($id, 'file', $id . '.pdf');
			$document->setParentFileId($parentId);
		}
		$this->fileMapper->expects($this->once())->method('getById')->with(60)
			->willReturn(self::createFileEntity(60, 'envelope', 'other'));
		$this->appConfig->method('getValueInt')->willReturn(100);
		$this->signRequestMapper->method('getFilesAssociatedFilesWithMe')->willReturn([
			'data' => [$listedEnvelope, ...$documents],
			'pagination' => new class {
				public function setRouteName(string $routeName): void {
				}

				public function getPagination(int $page, int $length, array $filter): array {
					return [];
				}
			},
		]);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);

		$list = $this->getService()->listAssociatedFilesOfSignFlow($this->user, 1, 100, [], [], false);

		$this->assertCount(4, $list['data']);
	}

	public static function providePolicySnapshotFreezeStates(): array {
		return [
			'draft never sent' => [0, [], false],
			'sent request that returned to draft' => [0, ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'], true],
			'sent before the freeze was recorded' => [1, [], true],
		];
	}

	public function testFileWithoutSignersUsesStatusMapping(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setStatus(0); // DRAFT status

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$this->fileMapper->method('getTextOfStatus')->with(0)->willReturn('Draft');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertEmpty($result['signers']);
		$this->assertEquals('Draft', $result['statusText']);
		$this->assertEquals(0, $result['signersCount']);
		$this->assertEmpty($result['visibleElements']);
	}

	public function testDocMdpLevelIncludedInSingleFileResponse(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setDocmdpLevel(1);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertEquals(1, $result['docmdpLevel']);
	}

	public function testDraftFileWithSignersHasConsistentStatusText(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setStatus(0); // DRAFT status

		$signer = $this->createSigner(100, 1);

		$identifyMethod = $this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'test-user');

		$this->user->method('getUID')->willReturn('other-user');

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$this->fileMapper->method('getTextOfStatus')->with(0)->willReturn('Draft');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertNotEmpty($result['signers']);
		$this->assertEquals('Draft', $result['statusText']);
		$this->assertEquals(1, $result['signersCount']);
	}

	public function testStatusTextIsConsistentBetweenFormattingMethods(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setStatus(0); // DRAFT status

		$signer = $this->createSigner(100, 1);

		$identifyMethod = $this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'test-user');

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$this->fileMapper->method('getTextOfStatus')->with(0)->willReturn('Draft');

		$service = $this->getService();

		$result1 = $service->formatSingleFile($this->user, $file);

		$result2 = $service->formatFileWithChildren($file, [], $this->user);

		$this->assertEquals('Draft', $result1['statusText']);
		$this->assertEquals('Draft', $result2['statusText']);
	}

	#[DataProvider('provideSignersCountValues')]
	public function testSignersCountIsAccurateWithVariousQuantities(int $signerCount): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signers = [];
		for ($i = 0; $i < $signerCount; $i++) {
			$signers[] = $this->createSigner(100 + $i, 1, $i + 1);
		}

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn($signers);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertCount($signerCount, $result['signers']);
		$this->assertEquals($signerCount, $result['signersCount']);
	}

	public static function provideSignersCountValues(): array {
		return [
			'no signers' => [0],
			'single signer' => [1],
			'two signers' => [2],
			'three signers' => [3],
			'five signers' => [5],
			'ten signers' => [10],
		];
	}

	public function testSignersAreSortedBySigningOrderThenById(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signers = [
			$this->createSigner(100, 1, 2), // Last by order
			$this->createSigner(101, 1, 1), // First by order, first by ID
			$this->createSigner(102, 1, 1), // First by order, second by ID
		];

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn($signers);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertCount(3, $result['signers']);
		$this->assertEquals(101, $result['signers'][0]['signRequestId']);
		$this->assertEquals(102, $result['signers'][1]['signRequestId']);
		$this->assertEquals(100, $result['signers'][2]['signRequestId']);
	}

	public function testVisibleElementsAreMergedFromMultipleSigners(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf', ['d' => [['h' => 800]]]);

		$signers = [
			$this->createSigner(100, 1),
			$this->createSigner(101, 1),
		];

		$element1 = $this->createFileElement(100, 1);
		$element2 = $this->createFileElement(101, 1);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn($signers);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([
			100 => [$element1],
			101 => [$element2],
		]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$this->fileElementService->method('formatVisibleElements')->willReturnCallback(
			fn (array $elements): array => array_map(fn ($el): array => ['signRequestId' => $el->getSignRequestId()], $elements)
		);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertCount(2, $result['visibleElements']);
	}

	public function testSignerIdentifiedAsCurrentUserHasUrlField(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setUuid('uuid-signer');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'test-user'
		);

		$this->user->method('getUID')->willReturn('test-user');

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$mockIdentifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$mockIdentifyMethod->method('getSignatureMethods')->willReturn([]);
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($mockIdentifyMethod);

		$this->urlGenerator->method('linkToRoute')->willReturn('https://example.com/sign?uuid=uuid-signer');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertArrayHasKey('url', $result);
		$this->assertStringContainsString('uuid-signer', $result['url']);
	}

	#[DataProvider('provideSignerUuidExposureScenarios')]
	public function testSignRequestUuidIsScopedToCurrentSigner(
		string $currentUserId,
		bool $expectSignerScopedUuid,
	): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setUuid('sign-request-uuid');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn($currentUserId);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		if ($expectSignerScopedUuid) {
			$this->mockSignatureMethodsResolution();
			$this->urlGenerator->method('linkToRoute')->willReturn('https://example.com/sign?uuid=sign-request-uuid');
		}

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertArrayNotHasKey('signUuid', $result);
		$this->assertCount(1, $result['signers']);
		$this->assertArrayNotHasKey('sign_uuid', $result['signers'][0]);

		if ($expectSignerScopedUuid) {
			$this->assertSame('sign-request-uuid', $result['signers'][0]['sign_request_uuid']);
			$this->assertArrayHasKey('url', $result);
			$this->assertStringContainsString('sign-request-uuid', $result['url']);
			return;
		}

		$this->assertArrayNotHasKey('sign_request_uuid', $result['signers'][0]);
	}

	public static function provideSignerUuidExposureScenarios(): array {
		return [
			'current signer gets signer-scoped sign request uuid' => ['signer-user', true],
			'other viewer does not get signer-scoped sign request uuid' => ['other-user', false],
		];
	}

	public function testDetailedFileDoesNotExposeSignRequestUuidAtRoot(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setUuid('sign-request-uuid');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('signer-user');

		$this->signRequestMapper->method('getByFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$this->mockSignatureMethodsResolution();
		$this->urlGenerator->method('linkToRoute')->willReturn('https://example.com/sign?uuid=sign-request-uuid');

		$service = $this->getService();
		$result = $service->formatFileWithChildren($file, [], $this->user);

		$this->assertArrayNotHasKey('signUuid', $result);
		$this->assertSame('sign-request-uuid', $result['signers'][0]['sign_request_uuid']);
		$this->assertArrayNotHasKey('sign_uuid', $result['signers'][0]);
		$this->assertArrayHasKey('url', $result);
		$this->assertStringContainsString('sign-request-uuid', $result['url']);
	}

	public function testSummaryListDoesNotExposeSignRequestUuidAtRoot(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setUuid('sign-request-uuid');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('signer-user');
		$this->appConfig->method('getValueInt')->willReturn(100);
		$this->signRequestMapper->method('getFilesAssociatedFilesWithMe')->willReturn([
			'data' => [$file],
			'pagination' => new class {
				public function setRouteName(string $routeName): void {
				}

				public function getPagination(int $page, int $length, array $filter): array {
					return [
						'total' => 1,
						'current' => null,
						'next' => null,
						'prev' => null,
						'last' => null,
						'first' => null,
					];
				}
			},
		]);
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Status text');

		$service = $this->getService();
		$result = $service->listAssociatedFilesOfSignFlow($this->user, 1, 100, [], [], false);

		$this->assertCount(1, $result['data']);
		$this->assertArrayNotHasKey('signUuid', $result['data'][0]);
	}

	public function testRequestedByIncludesUserDisplayName(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setUserId('creator-user');

		$mockUser = $this->createMock(IUser::class);
		$mockUser->method('getDisplayName')->willReturn('Creator Name');

		$this->userManager->method('get')->with('creator-user')->willReturn($mockUser);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertEquals('creator-user', $result['requested_by']['userId']);
		$this->assertEquals('Creator Name', $result['requested_by']['displayName']);
	}

	public function testCreatedAtIsFormattedInUTC(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setCreatedAt(new \DateTime('2025-01-15 10:30:00', new \DateTimeZone('America/New_York')));

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertStringContainsString('+00:00', $result['created_at']);
	}

	public function testSignerDisplayNamePreservedWhenIdentifyMethodIsAccount(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setDisplayName('Admin Display');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'admin'
		);

		$mockCreatorUser = $this->createMock(IUser::class);
		$mockCreatorUser->method('getDisplayName')->willReturn('Creator Display');
		$mockAdminUser = $this->createMock(IUser::class);
		$mockAdminUser->method('getDisplayName')->willReturn('Admin Name');

		$this->userManager->expects($this->atLeastOnce())->method('get')->willReturnMap([
			['creator123', $mockCreatorUser],
			['admin', $mockAdminUser],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame('Admin Display', $result['signers'][0]['displayName']);
	}

	public function testSignerDisplayNameFallsBackToUserWhenEmpty(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setDisplayName('');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'admin'
		);

		$mockCreatorUser = $this->createMock(IUser::class);
		$mockCreatorUser->method('getDisplayName')->willReturn('Creator Display');
		$mockAdminUser = $this->createMock(IUser::class);
		$mockAdminUser->method('getDisplayName')->willReturn('Admin Name');

		$this->userManager->expects($this->atLeast(2))->method('get')->willReturnMap([
			['creator123', $mockCreatorUser],
			['admin', $mockAdminUser],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame('Admin Name', $result['signers'][0]['displayName']);
	}

	public function testSignerDisplayNameFallsBackWhenMatchesAccountIdentifier(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(100, 1);
		$signer->setDisplayName('admin');

		$identifyMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'admin'
		);

		$mockCreatorUser = $this->createMock(IUser::class);
		$mockCreatorUser->method('getDisplayName')->willReturn('Creator Display');
		$mockAdminUser = $this->createMock(IUser::class);
		$mockAdminUser->method('getDisplayName')->willReturn('Admin Name');

		$this->userManager->expects($this->atLeast(2))->method('get')->willReturnMap([
			['creator123', $mockCreatorUser],
			['admin', $mockAdminUser],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([100 => [$identifyMethod]]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame('Admin Name', $result['signers'][0]['displayName']);
	}

	public function testDocMdpLevelIncludedInChildFilesResponse(): void {
		$main = self::createFileEntity(1, 'envelope', 'envelope.pdf');
		$main->setDocmdpLevel(1);
		$child = self::createFileEntity(2, 'file', 'child.pdf');
		$child->setDocmdpLevel(2);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->fileElementService->method('getByFileIds')->willReturn([]);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Draft');

		$mockUser = $this->createMock(IUser::class);
		$mockUser->method('getDisplayName')->willReturn('Requester');
		$this->userManager->method('get')->willReturn($mockUser);

		$service = $this->getService();
		$result = $service->formatFileWithChildren($main, [$child], $this->user);

		$this->assertEquals(1, $result['docmdpLevel']);
		$this->assertEquals(2, $result['files'][0]['docmdpLevel']);
	}

	public function testDetailedFileIncludesSize(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);

		$fileNode = $this->createMock(NodeFile::class);
		$fileNode->method('getSize')->willReturn(4096);
		$this->folderService->method('getReadableNodeById')->with('creator123', 100)->willReturn($fileNode);

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame(4096, $result['size']);
		$this->assertSame(4096, $result['files'][0]['size']);
	}

	public function testFormatSingleFileOmitsSignerMetadataWithoutGeolocationData(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'remote-address' => '127.0.0.1',
			'user-agent' => 'Mozilla/5.0',
			'certificate_info' => ['serialNumber' => 'abc123'],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertArrayNotHasKey('metadata', $result['signers'][0]);
	}

	public function testFormatSingleFileExposesOnlyGeolocationSignerMetadata(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'remote-address' => '127.0.0.1',
			'user-agent' => 'Mozilla/5.0',
			'deviceGeolocationRequirement' => 'required',
			'geolocation' => [
				'device' => [
					'status' => 'collected',
					'latitude' => -23.5505,
					'longitude' => -46.6333,
				],
			],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame([
			'deviceGeolocationRequirement' => 'required',
			'geolocation' => [
				'device' => [
					'status' => 'collected',
					'latitude' => -23.5505,
					'longitude' => -46.6333,
				],
			],
		], $result['signers'][0]['metadata']);
	}

	public function testFormatSingleFileIgnoresInvalidOptionalGeolocationRequirement(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'deviceGeolocationRequirement' => 'optional',
			'geolocation' => [
				'device' => [
					'status' => 'collected',
					'latitude' => -23.5505,
					'longitude' => -46.6333,
				],
			],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame([
			'geolocation' => [
				'device' => [
					'status' => 'collected',
					'latitude' => -23.5505,
					'longitude' => -46.6333,
				],
			],
		], $result['signers'][0]['metadata']);
	}

	public function testFormatSingleFileHidesSourceIpFromOtherViewers(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'geolocation' => [
				'ip' => [
					'status' => 'resolved',
					'sourceIp' => '200.100.50.25',
					'countryCode' => 'BR',
					'city' => 'São Paulo',
				],
			],
		]);

		$this->user->method('getUID')->willReturn('other-signer');
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame([
			'geolocation' => [
				'ip' => [
					'status' => 'resolved',
					'countryCode' => 'BR',
					'city' => 'São Paulo',
				],
			],
		], $result['signers'][0]['metadata']);
	}

	public function testFormatSingleFileExposesSourceIpToRequester(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'geolocation' => [
				'ip' => [
					'status' => 'resolved',
					'sourceIp' => '200.100.50.25',
					'countryCode' => 'BR',
				],
			],
		]);

		$this->user->method('getUID')->willReturn('creator123');
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$this->assertSame([
			'geolocation' => [
				'ip' => [
					'status' => 'resolved',
					'sourceIp' => '200.100.50.25',
					'countryCode' => 'BR',
				],
			],
		], $result['signers'][0]['metadata']);
	}

	public function testEnvelopeDetailedFileIncludesAggregateSize(): void {
		$main = self::createFileEntity(1, 'envelope', 'envelope.pdf', ['filesCount' => 2]);
		$childA = self::createFileEntity(2, 'file', 'child-a.pdf');
		$childB = self::createFileEntity(3, 'file', 'child-b.pdf');

		$this->signRequestMapper->method('getByFileId')->with(1)->willReturn([]);
		$this->signRequestMapper->method('getByMultipleFileId')->with([2, 3])->willReturn([]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([]);
		$this->fileMapper->method('getTextOfStatus')->willReturn('Draft');

		$fileNodeA = $this->createMock(NodeFile::class);
		$fileNodeA->method('getSize')->willReturn(1024);
		$fileNodeB = $this->createMock(NodeFile::class);
		$fileNodeB->method('getSize')->willReturn(2048);
		$this->folderService->expects($this->atLeast(2))->method('getReadableNodeById')->willReturnMap([
			['creator123', 200, $fileNodeA],
			['creator123', 300, $fileNodeB],
		]);

		$mockUser = $this->createMock(IUser::class);
		$mockUser->method('getDisplayName')->willReturn('Requester');
		$this->userManager->method('get')->willReturn($mockUser);

		$service = $this->getService();
		$result = $service->formatFileWithChildren($main, [$childA, $childB], $this->user);

		$this->assertSame(3072, $result['size']);
		$this->assertSame(1024, $result['files'][0]['size']);
		$this->assertSame(2048, $result['files'][1]['size']);
	}

	public function testObserverCurrentUserCannotSignInSummary(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$observer = $this->createSigner(100, 1);
		$observer->setParticipantRole('observer');
		$observer->setStatus(4);

		$signer = $this->createSigner(200, 1);
		$signer->setParticipantRole('signer');
		$signer->setStatus(1);

		$observerMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'observer-user'
		);
		$signerMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('observer-user');
		$this->fileMapper->method('getTextOfStatus')->willReturn('able to sign');

		$service = $this->getService();
		$method = new \ReflectionMethod(FileListService::class, 'formatSingleFileSummary');
		$result = $method->invoke(
			$service,
			$file,
			[$observer, $signer],
			[
				100 => [$observerMethod],
				200 => [$signerMethod],
			],
			$this->user,
		);

		$this->assertFalse($result['canSign']);
	}

	public function testSignerCurrentUserCanSignInSummary(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(200, 1);
		$signer->setParticipantRole('signer');
		$signer->setStatus(1);

		$signerMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('signer-user');
		$this->fileMapper->method('getTextOfStatus')->willReturn('able to sign');

		$service = $this->getService();
		$method = new \ReflectionMethod(FileListService::class, 'formatSingleFileSummary');
		$result = $method->invoke(
			$service,
			$file,
			[$signer],
			[
				200 => [$signerMethod],
			],
			$this->user,
		);

		$this->assertTrue($result['canSign']);
	}

	public function testASignerWhoRejectedCannotSignInSummary(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');

		$signer = $this->createSigner(200, 1);
		$signer->setParticipantRole('signer');
		$signer->setStatus(SignRequestStatus::REJECTED->value);

		$signerMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('signer-user');
		$this->fileMapper->method('getTextOfStatus')->willReturn('partially signed');

		$service = $this->getService();
		$method = new \ReflectionMethod(FileListService::class, 'formatSingleFileSummary');
		$result = $method->invoke(
			$service,
			$file,
			[$signer],
			[
				200 => [$signerMethod],
			],
			$this->user,
		);

		$this->assertFalse($result['canSign']);
	}

	/**
	 * A rejected signer never signs, so a sequential flow must not keep waiting
	 * for their turn: the signer who comes next is the one who may act.
	 */
	public function testARejectedSignerDoesNotHoldTheTurnInASequentialFlow(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$file->setSignatureFlow(SignatureFlow::ORDERED_NUMERIC->toNumeric());

		$rejected = $this->createSigner(100, 1);
		$rejected->setParticipantRole('signer');
		$rejected->setStatus(SignRequestStatus::REJECTED->value);
		$rejected->setSigningOrder(1);

		$next = $this->createSigner(200, 1);
		$next->setParticipantRole('signer');
		$next->setStatus(SignRequestStatus::ABLE_TO_SIGN->value);
		$next->setSigningOrder(2);

		$rejectedMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'rejected-user'
		);
		$nextMethod = $this->createIdentifyMethod(
			IdentifyMethodService::IDENTIFY_ACCOUNT,
			'signer-user'
		);

		$this->user->method('getUID')->willReturn('signer-user');
		$this->fileMapper->method('getTextOfStatus')->willReturn('partially signed');

		$service = $this->getService();
		$method = new \ReflectionMethod(FileListService::class, 'formatSingleFileSummary');
		$result = $method->invoke(
			$service,
			$file,
			[$rejected, $next],
			[
				100 => [$rejectedMethod],
				200 => [$nextMethod],
			],
			$this->user,
		);

		$this->assertTrue($result['canSign']);
	}

	/**
	 * A file of `creator123` with a rejected, a pending and a signed signer,
	 * identified by account (`rejecter`, `pending`, `done`).
	 *
	 * @return array{0: File, 1: SignRequest[]}
	 */
	private function fileWithRejectedPendingAndSignedSigners(): array {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signers = [];
		$identifyMethods = [];
		foreach ([[71, 'rejecter', SignRequestStatus::REJECTED], [72, 'pending', SignRequestStatus::ABLE_TO_SIGN], [73, 'done', SignRequestStatus::SIGNED]] as [$id, $uid, $status]) {
			$signer = $this->createSigner($id, 1);
			$signer->setStatusEnum($status);
			if ($status === SignRequestStatus::REJECTED) {
				$signer->setRejectedAt(new \DateTime('2026-09-13T12:00:00Z'));
			}
			if ($status === SignRequestStatus::SIGNED) {
				$signer->setSigned(new \DateTime('2026-09-12T12:00:00Z'));
			}
			$signers[] = $signer;
			$identifyMethods[$id] = [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, $uid)];
		}
		$this->signRequestMapper->method('getByMultipleFileId')->willReturn($signers);
		$this->signRequestMapper->method('getByFileId')->willReturn($signers);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn($identifyMethods);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->mockSignatureMethodsResolution();
		return [$file, $signers];
	}

	/** @return array<int, array{displayStatus: string, status: int|null, statusText: string, rejection: array|null}> */
	private static function presentedById(array $signers): array {
		$byId = [];
		foreach ($signers as $signer) {
			$byId[$signer['signRequestId']] = [
				'displayStatus' => $signer['displayStatus'],
				'status' => $signer['status'] ?? null,
				'statusText' => $signer['statusText'],
				'rejection' => $signer['rejection'] ?? null,
			];
		}
		return $byId;
	}

	private const array REDACTED = ['displayStatus' => 'not_signed', 'status' => null, 'statusText' => 'Not signed', 'rejection' => null];
	private const array SIGNED = ['displayStatus' => 'signed', 'status' => 2, 'statusText' => 'Signed', 'rejection' => null];

	/**
	 * Regression #8388: the detailed file, the file with children and the
	 * child summary all redact every unsigned signer for a viewer who may
	 * not know about the rejection, so the rejecter cannot be told apart.
	 */
	public function testAHiddenRejectionRedactsEveryUnsignedSignerOnEveryPath(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$this->user->method('getUID')->willReturn('someone-else');
		$service = $this->getService();

		$detailed = $service->formatSingleFile($this->user, $file);
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($detailed['signers']));
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($detailed['files'][0]['signers']));

		$withChildren = $service->formatFileWithChildren($file, [], $this->user);
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($withChildren['signers']));
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($withChildren['files'][0]['signers']));

		$anonymous = $service->formatFileWithChildren($file, [], null);
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($anonymous['signers']));
	}

	public function testTheRequesterSeesTheRealStateAndTheRejectionOnEveryPath(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$this->user->method('getUID')->willReturn('creator123');
		$service = $this->getService();

		$expected = [
			71 => ['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00']],
			72 => ['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null],
			73 => self::SIGNED,
		];
		$detailed = $service->formatSingleFile($this->user, $file);
		$this->assertSame($expected, self::presentedById($detailed['signers']));
		$this->assertSame($expected, self::presentedById($detailed['files'][0]['signers']));
		$withChildren = $service->formatFileWithChildren($file, [], $this->user);
		$this->assertSame($expected, self::presentedById($withChildren['signers']));
	}

	/**
	 * The pending signer is still marked as `me`, but their own status is
	 * redacted like the others: a real status there would tell them who
	 * rejected by comparison.
	 */
	public function testThePendingSignerIsRedactedLikeTheOthersWhileTheRejectionStaysHidden(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$this->user->method('getUID')->willReturn('pending');

		$detailed = $this->getService()->formatSingleFile($this->user, $file);

		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($detailed['signers']));
		$this->assertTrue($detailed['signers'][array_search(72, array_column($detailed['signers'], 'signRequestId'), true)]['me']);
	}

	public function testARejectionSharedWithTheParticipantsReachesTheOtherSignerOnEveryPath(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'participants', commentVisibility: 'requester');
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$this->user->method('getUID')->willReturn('pending');
		$service = $this->getService();
		$expected = [
			71 => ['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00']],
			72 => ['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null],
			73 => self::SIGNED,
		];

		$detailed = $service->formatSingleFile($this->user, $file);
		$this->assertSame($expected, self::presentedById($detailed['signers']));
		$this->assertSame($expected, self::presentedById($detailed['files'][0]['signers']));

		$withChildren = $service->formatFileWithChildren($file, [], $this->user);
		$this->assertSame($expected, self::presentedById($withChildren['signers']));

		$anonymous = $service->formatFileWithChildren($file, [], null);
		$this->assertSame([71 => self::REDACTED, 72 => self::REDACTED, 73 => self::SIGNED], self::presentedById($anonymous['signers']));
	}

	public function testAPublicRejectionStatusIsPresentedAsRejectedToAnotherViewer(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'public', commentVisibility: 'requester');
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$this->user->method('getUID')->willReturn('someone-else');

		$detailed = $this->getService()->formatSingleFile($this->user, $file);

		$this->assertSame([
			71 => ['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00']],
			72 => ['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null],
			73 => self::SIGNED,
		], self::presentedById($detailed['signers']));
	}

	// ── certificate_info exposure tests ─────────────────────────────────────────

	public function testCertificateInfoIsIncludedInSignerMetadataWhenViewerIsSigner(): void {
		$certificateInfo = [
			'serialNumber' => '1234567890',
			'serialNumberHex' => 'ABCDEF01',
			'hash' => 'sha256:abcdef123456',
			'subject' => ['C' => 'BR', 'O' => 'LibreSign', 'CN' => 'John Doe'],
		];

		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata(['certificate_info' => $certificateInfo]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([
			100 => [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'viewer1')],
		]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');
		$this->mockSignatureMethodsResolution();
		$this->user->method('getUID')->willReturn('viewer1');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayHasKey('certificate_info', $signerMetadata);
		$this->assertSame($certificateInfo, $signerMetadata['certificate_info']);
	}

	public function testCertificateInfoIsIncludedWhenViewerIsRequester(): void {
		$certificateInfo = [
			'serialNumber' => '0987654321',
		];

		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata(['certificate_info' => $certificateInfo]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([
			100 => [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'other-user')],
		]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->mockSignatureMethodsResolution();
		// Viewer is the requester (file userId = 'creator123') but not the signer
		$this->user->method('getUID')->willReturn('creator123');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayHasKey('certificate_info', $signerMetadata);
		$this->assertSame($certificateInfo, $signerMetadata['certificate_info']);
	}

	public function testCertificateInfoIsHiddenFromNonSignerNonRequesterViewer(): void {
		$certificateInfo = [
			'serialNumber' => '1111111111',
		];

		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata(['certificate_info' => $certificateInfo]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([
			100 => [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'somebody-else')],
		]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->mockSignatureMethodsResolution();
		// Viewer is neither the signer nor the requester (file userId = 'creator123')
		$this->user->method('getUID')->willReturn('stranger');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayNotHasKey('certificate_info', $signerMetadata);
	}

	public function testCertificateInfoIsOmittedWhenNoCertificateDataInMetadata(): void {
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata(['remote-address' => '10.0.0.1']);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([
			100 => [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'viewer1')],
		]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');
		$this->mockSignatureMethodsResolution();
		$this->user->method('getUID')->willReturn('viewer1');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayNotHasKey('certificate_info', $signerMetadata);
	}

	public function testCertificateInfoOnlyIncludesValidFields(): void {
		// Only some fields are present — the rest should be omitted
		$file = self::createFileEntity(1, 'file', 'doc.pdf');
		$signer = $this->createSigner(100, 1);
		$signer->setMetadata([
			'certificate_info' => [
				'serialNumber' => '42',
				'serialNumberHex' => '2A',
			],
		]);

		$this->signRequestMapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->signRequestMapper->method('getIdentifyMethodsFromSigners')->willReturn([
			100 => [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT, 'viewer1')],
		]);
		$this->signRequestMapper->method('getVisibleElementsFromSigners')->willReturn([]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('signed');
		$this->mockSignatureMethodsResolution();
		$this->user->method('getUID')->willReturn('viewer1');

		$service = $this->getService();
		$result = $service->formatSingleFile($this->user, $file);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$certificateInfo = $signerMetadata['certificate_info'] ?? [];
		$this->assertSame('42', $certificateInfo['serialNumber']);
		$this->assertSame('2A', $certificateInfo['serialNumberHex']);
		$this->assertArrayNotHasKey('hash', $certificateInfo);
		$this->assertArrayNotHasKey('subject', $certificateInfo);
	}

	public function testEnrichValidatedFileSignersExposesCertificateInfoToViewer(): void {
		$signRequest = $this->createSigner(100, 1);
		$signRequest->setMetadata([
			'certificate_info' => ['serialNumber' => '555'],
			'deviceGeolocationRequirement' => 'required',
		]);

		$this->signRequestMapper->method('getById')->with(100)->willReturn($signRequest);
		$this->user->method('getUID')->willReturn('admin');

		$file = [
			'requested_by' => ['userId' => 'admin', 'displayName' => 'Admin'],
			'signers' => [[
				'signRequestId' => 100,
				'me' => true,
				'displayName' => 'Admin',
			]],
		];

		$service = $this->getService();
		$result = $service->enrichValidatedFileSignersGeolocationMetadata($file, $this->user);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayHasKey('certificate_info', $signerMetadata);
		$this->assertSame('555', $signerMetadata['certificate_info']['serialNumber']);
		$this->assertSame('required', $signerMetadata['deviceGeolocationRequirement']);
	}

	public function testEnrichValidatedFileSignersGeolocationMetadataStripsCertificateInfoForUnauthorizedViewer(): void {
		$signRequest = $this->createSigner(100, 1);
		$signRequest->setMetadata([
			'certificate_info' => ['serialNumber' => '666'],
		]);

		$this->signRequestMapper->method('getById')->with(100)->willReturn($signRequest);
		$this->user->method('getUID')->willReturn('other');

		$file = [
			'requested_by' => ['userId' => 'admin', 'displayName' => 'Admin'],
			'signers' => [[
				'signRequestId' => 100,
				'me' => false,
				'displayName' => 'Bob',
				'metadata' => ['certificate_info' => ['serialNumber' => '666']],
			]],
		];

		$service = $this->getService();
		$result = $service->enrichValidatedFileSignersGeolocationMetadata($file, $this->user);

		$this->assertArrayNotHasKey('metadata', $result['signers'][0]);
	}

	public function testEnrichValidatedFileSignersGeolocationMetadataKeepsCertificateInfoForSignerOnly(): void {
		$signRequest = $this->createSigner(100, 1);
		$signRequest->setMetadata([
			'certificate_info' => ['serialNumber' => '777'],
		]);

		$this->signRequestMapper->method('getById')->with(100)->willReturn($signRequest);
		$this->user->method('getUID')->willReturn('bob');

		$file = [
			'requested_by' => ['userId' => 'admin', 'displayName' => 'Admin'],
			'signers' => [[
				'signRequestId' => 100,
				'me' => true,
				'displayName' => 'Bob',
				'metadata' => ['certificate_info' => ['serialNumber' => '777']],
			]],
		];

		$service = $this->getService();
		$result = $service->enrichValidatedFileSignersGeolocationMetadata($file, $this->user);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayHasKey('certificate_info', $signerMetadata);
		$this->assertSame('777', $signerMetadata['certificate_info']['serialNumber']);
	}

	public function testEnrichValidatedFileSignersGeolocationMetadataKeepsCertificateInfoForRequesterOnly(): void {
		$signRequest = $this->createSigner(100, 1);
		$signRequest->setMetadata([
			'certificate_info' => ['serialNumber' => '888'],
		]);

		$this->signRequestMapper->method('getById')->with(100)->willReturn($signRequest);
		$this->user->method('getUID')->willReturn('admin');

		$file = [
			'requested_by' => ['userId' => 'admin', 'displayName' => 'Admin'],
			'signers' => [[
				'signRequestId' => 100,
				'me' => false,
				'displayName' => 'Bob',
				'metadata' => ['certificate_info' => ['serialNumber' => '888']],
			]],
		];

		$service = $this->getService();
		$result = $service->enrichValidatedFileSignersGeolocationMetadata($file, $this->user);

		$signerMetadata = $result['signers'][0]['metadata'] ?? [];
		$this->assertArrayHasKey('certificate_info', $signerMetadata);
		$this->assertSame('888', $signerMetadata['certificate_info']['serialNumber']);
	}

	private static function createFileEntity(
		int $id,
		string $nodeType,
		string $name,
		?array $metadata = null,
	): File {
		$file = new File();
		$file->setId($id);
		$file->setNodeId($id * 100);
		$file->setUuid('uuid-' . $id);
		$file->setName($name);
		$file->setStatus(1);
		$file->setMetadata($metadata ?? []);
		$file->setCreatedAt(new \DateTime('2025-01-01 12:00:00'));
		$file->setUserId('creator123');
		$file->setSignatureFlow(SignatureFlow::PARALLEL->toNumeric());
		$file->setNodeType($nodeType);
		return $file;
	}

	private function createSigner(int $id, int $fileId, ?int $signingOrder = null): SignRequest {
		$signer = new SignRequest();
		$signer->setId($id);
		$signer->setFileId($fileId);
		$signer->setUuid('uuid-' . $id);
		$signer->setDisplayName('Signer ' . $id);
		$signer->setCreatedAt(new \DateTime('2025-01-01'));
		$signer->setStatus(1);
		$signer->setSigningOrder($signingOrder ?? 1);
		return $signer;
	}

	private function createFileElement(int $signRequestId, int $page): \OCA\Libresign\Db\FileElement {
		$element = new \OCA\Libresign\Db\FileElement();
		$element->setSignRequestId($signRequestId);
		$element->setPage($page);
		$element->setUrx(200);
		$element->setUry(300);
		$element->setLlx(100);
		$element->setLly(200);
		$element->setMetadata([]);
		return $element;
	}

	public function testEnrichValidatedFileSignersGeolocationMetadataAddsFrozenRequirement(): void {
		$signRequest = $this->createSigner(100, 1);
		$signRequest->setMetadata(['deviceGeolocationRequirement' => 'required']);

		$this->signRequestMapper->method('getById')->with(100)->willReturn($signRequest);
		$this->user->method('getUID')->willReturn('admin');

		$file = [
			'requested_by' => ['userId' => 'admin', 'displayName' => 'Admin'],
			'signers' => [[
				'signRequestId' => 100,
				'me' => true,
				'displayName' => 'Admin',
			]],
		];

		$service = $this->getService();
		$result = $service->enrichValidatedFileSignersGeolocationMetadata($file, $this->user);

		$this->assertSame('required', $result['signers'][0]['metadata']['deviceGeolocationRequirement']);
	}

	private function createIdentifyMethod(string $key, string $value): \OCA\Libresign\Db\IdentifyMethod {
		$method = new \OCA\Libresign\Db\IdentifyMethod();
		$method->setIdentifierKey($key);
		$method->setIdentifierValue($value);
		$method->setMandatory(true);
		return $method;
	}

	private function mockSignatureMethodsResolution(): void {
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$mockIdentifyMethod = $this->createMock(\OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod::class);
		$mockIdentifyMethod->method('getSignatureMethods')->willReturn([]);
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($mockIdentifyMethod);
	}
}
