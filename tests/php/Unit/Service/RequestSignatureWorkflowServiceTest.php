<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\RequestSignatureWorkflowService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCP\Files\IMimeTypeDetector;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RequestSignatureWorkflowServiceTest extends TestCase {
	private RequestSignatureService&MockObject $requestSignatureService;
	private SigningRequestValidator&MockObject $signingRequestValidator;
	private SignerValidator&MockObject $signerValidator;
	private VisibleElementValidator&MockObject $visibleElementValidator;
	private FileMapper&MockObject $fileMapper;
	private RequestSignatureWorkflowService $service;
	private IUser&MockObject $user;

	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$this->requestSignatureService = $this->createMock(RequestSignatureService::class);
		$this->signingRequestValidator = $this->createMock(SigningRequestValidator::class);
		$this->signerValidator = $this->createMock(SignerValidator::class);
		$this->visibleElementValidator = $this->createMock(VisibleElementValidator::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->user = $this->createMock(IUser::class);
		$l10n->method('t')->willReturnCallback(static fn (string $message): string => $message);

		$this->service = new RequestSignatureWorkflowService(
			$l10n,
			$this->requestSignatureService,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->visibleElementValidator,
			$this->fileMapper,
			new FileInputValidator(
				$l10n,
				$this->createStub(SignRequestMapper::class),
				$this->fileMapper,
				$this->createStub(IMimeTypeDetector::class),
				$this->createStub(FolderService::class),
			),
		);
	}

	public function testPreviewCsvValidatesDraftRowsWithoutSaving(): void {
		$csv = "email,name,role\nnew@example.test,New Person,signer\n";
		$file = new FileEntity();
		$file->setId(71);
		$file->setStatus(0);
		$this->fileMapper->method('getByUuid')->with('draft-uuid')->willReturn($file);
		$this->signingRequestValidator->expects($this->once())->method('canRequestSign')->with($this->user);
		$this->signingRequestValidator->expects($this->once())->method('validateExistingFile')->with(['uuid' => 'draft-uuid', 'userManager' => $this->user]);
		$this->signerValidator->expects($this->once())->method('validateIdentifySigners')->willReturnCallback(function (array $data): void {
			$this->assertSame('draft-uuid', $data['uuid']);
			$this->assertSame(0, $data['status']);
			$this->assertSame([['method' => 'email', 'value' => 'new@example.test']], $data['signers'][0]['identifyMethods']);
		});
		$this->requestSignatureService->expects($this->never())->method('save');
		$this->assertIsCallable($this->service->previewCsvParticipants(...), 'CSV draft preview is not implemented');
		$result = $this->service->previewCsvParticipants($this->user, 'draft-uuid', $csv);
		$this->assertSame([], $result['rows'][0]['errors']);
		$this->assertSame('New Person', $result['rows'][0]['signer']['displayName']);
		$this->assertSame(1, $result['rows'][0]['record']);
	}

	public function testImportCsvReparsesSelectionAndUsesDraftAppendBoundary(): void {
		$csv = "email,name\na@example.test,First\nb@example.test,Second\n";
		$file = new FileEntity();
		$this->assertIsCallable($this->service->importCsvParticipants(...), 'CSV explicit import is not implemented');
		$this->requestSignatureService->expects($this->once())->method('appendDraftParticipants')
			->with($this->user, 'draft-uuid', [['identifyMethods' => [['method' => 'email', 'value' => 'b@example.test']], 'displayName' => 'Second', 'participantRole' => 'signer']])
			->willReturn($file);
		$this->assertSame($file, $this->service->importCsvParticipants($this->user, 'draft-uuid', $csv, [2]));
	}

	public function testImportRejectsASelectedDuplicateEvenWhenOtherCopyNotSelected(): void {
		$this->requestSignatureService->expects($this->never())->method('appendDraftParticipants');
		$this->expectException(LibresignException::class);
		$this->service->importCsvParticipants($this->user, 'draft-uuid', "email\na@example.test\na@example.test\n", [1]);
	}

	#[DataProvider('invalidCsvSelections')]
	public function testImportRejectsTamperedRecordSelections(array $records): void {
		$this->requestSignatureService->expects($this->never())->method('appendDraftParticipants');
		$this->expectException(LibresignException::class);
		$this->service->importCsvParticipants($this->user, 'draft-uuid', "email\na@example.test\n", $records);
	}

	public static function invalidCsvSelections(): array {
		return [[[]], [[0]], [[2]], [['1']], [[1, 1]], [[-1]]];
	}

	public function testPreviewRejectsStateChangedToReadyBeforeValidation(): void {
		$file = new FileEntity();
		$file->setStatus(1);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$this->signerValidator->expects($this->never())->method('validateIdentifySigners');
		$this->requestSignatureService->expects($this->never())->method('save');
		$this->expectException(LibresignException::class);
		$this->service->previewCsvParticipants($this->user, 'draft-uuid', "email\na@example.test\n");
	}

	#[DataProvider('policyPayloadScenarios')]
	public function testResolvePolicyPayloadNormalizesOverridesAndActiveContext(?array $policy, array $expectedOverrides, ?array $expectedActiveContext): void {
		$result = $this->service->resolvePolicyPayload($policy);

		$this->assertSame($expectedOverrides, $result['policyOverrides']);
		$this->assertSame($expectedActiveContext, $result['policyActiveContext']);
	}

	public function testCreateRequestThrowsWhenFileAndFilesAreMissing(): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('File or files parameter is required');

		$this->service->createRequest(
			$this->user,
			[],
			[],
			'contract.pdf',
			[],
			[],
			1,
		);
	}

	public function testCreateRequestMapsPolicyAndFallsBackToFileSettings(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(9);
		$fileEntity->setParentFileId(99);

		$this->requestSignatureService->expects($this->once())
			->method('validateNewRequestToFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertSame(['path' => '/contracts'], $payload['settings']);
				self::assertSame('parallel', ($payload['policyOverrides']['signature_flow'] ?? null));
				self::assertSame(['type' => 'group', 'id' => 'board'], ($payload['policyActiveContext'] ?? null));
			});

		$this->requestSignatureService->expects($this->once())
			->method('save')
			->willReturn($fileEntity);

		$result = $this->service->createRequest(
			$this->user,
			['nodeId' => 11, 'settings' => ['path' => '/contracts']],
			[],
			'contract.pdf',
			[],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			1,
			[
				'overrides' => ['signature_flow' => 'parallel'],
				'activeContext' => ['type' => 'group', 'id' => 'board'],
			],
		);

		$this->assertSame($fileEntity, $result['file']);
		$this->assertSame([], $result['children']);
	}

	public function testCreateRequestUsesEnvelopeSaveFilesAndReturnsProvidedChildren(): void {
		$envelope = new FileEntity();
		$envelope->setId(30);
		$envelope->setNodeType('envelope');

		$child = new FileEntity();
		$child->setId(31);

		$this->requestSignatureService->expects($this->once())
			->method('validateNewRequestToFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertArrayHasKey('files', $payload);
				self::assertNotNull($payload['files']);
				self::assertArrayHasKey('visibleElements', $payload);
				self::assertNotNull($payload['visibleElements']);
				self::assertSame(['path' => '/bundle'], $payload['settings']);
				self::assertSame([['fileId' => 31]], $payload['visibleElements']);
			});

		$this->requestSignatureService->expects($this->once())
			->method('saveFiles')
			->willReturn([
				'file' => $envelope,
				'children' => [$child],
			]);

		$result = $this->service->createRequest(
			$this->user,
			[],
			[['nodeId' => 11, 'name' => 'part-a.pdf']],
			'Envelope',
			['path' => '/bundle'],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			0,
			null,
			[['fileId' => 31]],
		);

		$this->assertSame($envelope, $result['file']);
		$this->assertSame([$child], $result['children']);
	}

	/**
	 * Regression #8363: the Files sidebar sends the node id as a string. The
	 * workflow is the boundary between the HTTP payload and the services, so
	 * everything after it must already see an int.
	 */
	public function testCreateRequestNormalizesTheStringNodeIdOnceAtTheBoundary(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(9);

		$this->requestSignatureService->expects($this->once())
			->method('validateNewRequestToFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertSame(9007199254740993, $payload['file']['nodeId']);
			});
		$this->requestSignatureService->expects($this->once())
			->method('save')
			->willReturnCallback(static function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				self::assertSame(9007199254740993, $payload['file']['nodeId']);
				return $fileEntity;
			});

		$result = $this->service->createRequest(
			$this->user,
			['nodeId' => '9007199254740993'],
			[],
			'copy of contract.pdf',
			[],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			1,
		);

		$this->assertSame($fileEntity, $result['file']);
	}

	public function testCreateRequestKeepsAnIntegerNodeIdAsItIs(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(9);

		$this->requestSignatureService->expects($this->once())
			->method('validateNewRequestToFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertSame(11, $payload['file']['nodeId']);
			});
		$this->requestSignatureService->expects($this->once())
			->method('save')
			->willReturnCallback(static function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				self::assertSame(11, $payload['file']['nodeId']);
				return $fileEntity;
			});

		$this->service->createRequest(
			$this->user,
			['nodeId' => 11],
			[],
			'contract.pdf',
			[],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			1,
		);
	}

	public function testCreateRequestNormalizesTheNodeIdOfEachEnvelopeFile(): void {
		$envelope = new FileEntity();
		$envelope->setId(30);
		$envelope->setNodeType('envelope');

		$this->requestSignatureService->expects($this->once())
			->method('validateNewRequestToFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertSame(9007199254740993, $payload['files'][0]['nodeId']);
				self::assertSame(22, $payload['files'][1]['nodeId']);
				self::assertSame(['base64' => 'abc', 'name' => 'part-c.pdf'], $payload['files'][2]);
			});
		$this->requestSignatureService->expects($this->once())
			->method('saveFiles')
			->willReturnCallback(static function (array $payload) use ($envelope): array {
				self::assertSame(9007199254740993, $payload['files'][0]['nodeId']);
				self::assertSame(22, $payload['files'][1]['nodeId']);
				return ['file' => $envelope, 'children' => []];
			});

		$this->service->createRequest(
			$this->user,
			[],
			[
				['nodeId' => '9007199254740993', 'name' => 'part-a.pdf'],
				['nodeId' => 22, 'name' => 'part-b.pdf'],
				['base64' => 'abc', 'name' => 'part-c.pdf'],
			],
			'Envelope',
			[],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			0,
		);
	}

	public function testCreateRequestRejectsAnInvalidNodeIdBeforeAnyService(): void {
		$this->requestSignatureService->expects($this->never())->method('validateNewRequestToFile');
		$this->requestSignatureService->expects($this->never())->method('save');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid fileID');

		$this->service->createRequest(
			$this->user,
			['nodeId' => 'temp-node'],
			[],
			'contract.pdf',
			[],
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			1,
		);
	}

	public function testUpdateExistingRequestNormalizesTheStringNodeId(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(21);
		$fileEntity->setParentFileId(20);

		$this->signingRequestValidator->expects($this->once())
			->method('validateExistingFile')
			->willReturnCallback(static function (array $payload): void {
				self::assertSame(9007199254740993, $payload['file']['nodeId']);
			});
		$this->requestSignatureService->expects($this->once())
			->method('save')
			->willReturnCallback(static function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				self::assertSame(9007199254740993, $payload['file']['nodeId']);
				return $fileEntity;
			});

		$result = $this->service->updateExistingRequest(
			$this->user,
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			'uuid-21',
			null,
			['nodeId' => '9007199254740993'],
			null,
		);

		$this->assertSame($fileEntity, $result['file']);
	}

	public function testUpdateExistingRequestValidatesAndLoadsEnvelopeChildren(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(21);
		$fileEntity->setNodeType('envelope');

		$child = new FileEntity();
		$child->setId(22);

		$this->signingRequestValidator->expects($this->once())->method('validateExistingFile');
		$this->signingRequestValidator->expects($this->once())->method('validateWorkflowIsNotClosedByUuid')->with('uuid-1');
		$this->signingRequestValidator->expects($this->once())->method('validateFileStatus');
		$this->signerValidator->expects($this->once())->method('validateIdentifySigners');
		$this->visibleElementValidator->expects($this->once())
			->method('validateVisibleElements')
			->with([['fileId' => 22]], FileInputValidator::TYPE_VISIBLE_ELEMENT_PDF);

		$this->requestSignatureService->expects($this->once())
			->method('save')
			->willReturnCallback(static function (array $payload) use ($fileEntity): \OCA\Libresign\Db\File {
				self::assertSame('uuid-1', $payload['uuid']);
				self::assertSame(2, $payload['status']);
				self::assertSame(2, ($payload['policyOverrides']['docmdp'] ?? null));
				return $fileEntity;
			});

		$this->fileMapper->expects($this->once())
			->method('getChildrenFiles')
			->with(21)
			->willReturn([$child]);

		$result = $this->service->updateExistingRequest(
			$this->user,
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			'uuid-1',
			[['fileId' => 22]],
			['nodeId' => 11],
			2,
			['overrides' => ['docmdp' => 2]],
			'Contract',
			['path' => '/contracts'],
		);

		$this->assertSame($fileEntity, $result['file']);
		$this->assertSame([$child], $result['children']);
	}

	public function testUpdateExistingRequestSkipsVisibleElementValidationWhenElementsAreEmpty(): void {
		$fileEntity = new FileEntity();
		$fileEntity->setId(40);
		$fileEntity->setParentFileId(99);

		$this->signingRequestValidator->expects($this->once())->method('validateExistingFile');
		$this->signingRequestValidator->expects($this->once())->method('validateWorkflowIsNotClosedByUuid')->with('uuid-2');
		$this->signingRequestValidator->expects($this->once())->method('validateFileStatus');
		$this->signerValidator->expects($this->once())->method('validateIdentifySigners');
		$this->visibleElementValidator->expects($this->never())->method('validateVisibleElements');

		$this->requestSignatureService->expects($this->once())
			->method('save')
			->with($this->callback(static fn (array $payload): bool => $payload['uuid'] === 'uuid-2' && !array_key_exists('status', $payload)))
			->willReturn($fileEntity);

		$this->fileMapper->expects($this->never())->method('getChildrenFiles');

		$result = $this->service->updateExistingRequest(
			$this->user,
			[['identifyMethods' => [['method' => 'email', 'value' => 'user@example.test']]]],
			'uuid-2',
			[],
			['nodeId' => 11],
			null,
			null,
			'Contract',
			['path' => '/contracts'],
		);

		$this->assertSame($fileEntity, $result['file']);
		$this->assertSame([], $result['children']);
	}

	public static function policyPayloadScenarios(): array {
		return [
			'null payload' => [
				'policy' => null,
				'expectedOverrides' => [],
				'expectedActiveContext' => null,
			],
			'invalid nested values' => [
				'policy' => [
					'overrides' => 'parallel',
					'activeContext' => 'group-a',
				],
				'expectedOverrides' => [],
				'expectedActiveContext' => null,
			],
			'valid payload' => [
				'policy' => [
					'overrides' => ['signature_flow' => 'parallel'],
					'activeContext' => ['type' => 'group', 'id' => 'board'],
				],
				'expectedOverrides' => ['signature_flow' => 'parallel'],
				'expectedActiveContext' => ['type' => 'group', 'id' => 'board'],
			],
		];
	}
}
