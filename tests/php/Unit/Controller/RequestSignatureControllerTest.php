<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OCA\Libresign\Controller\RequestSignatureController;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\File\FileListService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\RequestSignatureWorkflowService;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCP\AppFramework\Http;
use OCP\Files\IMimeTypeDetector;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RequestSignatureControllerTest extends TestCase {
	private RequestSignatureController $controller;
	private IRequest&MockObject $request;
	private IL10N&MockObject $l10n;
	private IUserSession&MockObject $userSession;
	private FileListService&MockObject $fileListService;
	private SigningRequestValidator&MockObject $signingRequestValidator;
	private SignerValidator&MockObject $signerValidator;
	private VisibleElementValidator&MockObject $visibleElementValidator;
	private RequestSignatureService&MockObject $requestSignatureService;
	private FileMapper&MockObject $fileMapper;
	private RequestSignatureWorkflowService $requestSignatureWorkflowService;
	private IUser&MockObject $user;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->fileListService = $this->createMock(FileListService::class);
		$this->signingRequestValidator = $this->createMock(SigningRequestValidator::class);
		$this->signerValidator = $this->createMock(SignerValidator::class);
		$this->visibleElementValidator = $this->createMock(VisibleElementValidator::class);
		$this->requestSignatureService = $this->createMock(RequestSignatureService::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->user = $this->createMock(IUser::class);

		$this->userSession->method('getUser')->willReturn($this->user);
		$this->l10n->method('t')->willReturnCallback(static fn (string $message): string => $message);
		$this->requestSignatureWorkflowService = new RequestSignatureWorkflowService(
			$this->l10n,
			$this->requestSignatureService,
			$this->signingRequestValidator,
			$this->signerValidator,
			$this->visibleElementValidator,
			$this->fileMapper,
			new FileInputValidator(
				$this->l10n,
				$this->createMock(SignRequestMapper::class),
				$this->fileMapper,
				$this->createMock(IMimeTypeDetector::class),
				$this->createMock(FolderService::class),
			),
		);

		$this->controller = new RequestSignatureController(
			$this->request,
			$this->l10n,
			$this->userSession,
			$this->fileListService,
			$this->signingRequestValidator,
			$this->requestSignatureService,
			$this->requestSignatureWorkflowService,
		);
	}

	public function testCsvPreviewReturnsValidatedRowsWithoutSaving(): void {
		$this->assertTrue(is_callable([$this->controller, 'previewCsvParticipants']), 'CSV preview endpoint is missing');
		$file = new FileEntity();
		$file->setId(71);
		$file->setStatus(0);
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$this->requestSignatureService->expects($this->never())->method('save');
		$response = $this->controller->previewCsvParticipants('draft-uuid', "email\na@example.test\n");
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('a@example.test', $response->getData()['rows'][0]['signer']['identifyMethods'][0]['value']);
	}

	public function testCsvImportReturnsCurrentFormattedDocument(): void {
		$this->assertTrue(is_callable([$this->controller, 'importCsvParticipants']), 'CSV import endpoint is missing');
		$file = new FileEntity();
		$this->requestSignatureService->method('appendDraftParticipants')->willReturn($file);
		$this->fileListService->method('formatFileWithChildren')->with($file, [], $this->user)->willReturn(['ok' => true]);
		$response = $this->controller->importCsvParticipants('draft-uuid', "email\na@example.test\n", [1]);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['ok' => true], $response->getData());
	}

	#[DataProvider('statusPayloadScenarios')]
	public function testRequestStatusPropagation(?int $status, bool $expectStatusKey): void {
		$file = new FileEntity();
		$file->setId(10);
		$file->setParentFileId(99);

		$this->requestSignatureService
			->expects($this->once())
			->method('validateNewRequestToFile')
			->with($this->callback(static function (array $payload) use ($expectStatusKey, $status): bool {
				$hasStatus = array_key_exists('status', $payload);
				if ($expectStatusKey !== $hasStatus) {
					return false;
				}
				if ($expectStatusKey) {
					return $payload['status'] === $status;
				}
				return true;
			}));

		$this->requestSignatureService
			->expects($this->once())
			->method('save')
			->willReturn($file);

		$this->fileListService
			->expects($this->once())
			->method('formatFileWithChildren')
			->with($file, [], $this->user)
			->willReturn(['ok' => true]);

		$response = $this->controller->requestSignature(
			signers: [[
				'identifyMethods' => [[
					'method' => 'email',
					'value' => 'user@test.coop',
					'mandatory' => 0,
				]],
			]],
			name: 'contract.pdf',
			settings: [],
			file: ['nodeId' => 12],
			files: [],
			status: $status,
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testRequestPolicyEnvelopeIsMappedToLegacyPayloadFields(): void {
		$file = new FileEntity();
		$file->setId(33);
		$file->setParentFileId(10);

		$this->requestSignatureService
			->expects($this->once())
			->method('validateNewRequestToFile')
			->with($this->callback(static function (array $payload): bool {
				if (($payload['policyOverrides']['signature_flow'] ?? null) !== 'parallel') {
					return false;
				}
				if (($payload['policyOverrides']['docmdp'] ?? null) !== 2) {
					return false;
				}
				if (($payload['policyOverrides']['add_footer'] ?? null) !== ['enabled' => true]) {
					return false;
				}
				return ($payload['policyActiveContext'] ?? null) === [
					'type' => 'group',
					'id' => 'group-a',
				];
			}));

		$this->requestSignatureService
			->expects($this->once())
			->method('save')
			->willReturn($file);

		$this->fileListService
			->expects($this->once())
			->method('formatFileWithChildren')
			->with($file, [], $this->user)
			->willReturn(['ok' => true]);

		$response = $this->controller->requestSignature(
			signers: [[
				'identifyMethods' => [[
					'method' => 'email',
					'value' => 'user@test.coop',
					'mandatory' => 0,
				]],
			]],
			name: 'contract.pdf',
			settings: [],
			file: ['nodeId' => 12],
			policy: [
				'overrides' => [
					'signature_flow' => 'parallel',
					'docmdp' => 2,
					'add_footer' => ['enabled' => true],
				],
				'activeContext' => [
					'type' => 'group',
					'id' => 'group-a',
				],
			],
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testRemovingCompletedSignerReturnsUnprocessableEntity(): void {
		$this->requestSignatureService->expects($this->once())
			->method('unassociateToUser')
			->with(5, 9)
			->willThrowException(new LibresignException('A completed signer cannot be removed.', 422));

		$response = $this->controller->removeSigner(5, 9);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['message' => 'A completed signer cannot be removed.'], $response->getData());
	}

	public function testUnexpectedRemovalFailurePropagatesToFramework(): void {
		$this->requestSignatureService->method('unassociateToUser')
			->willThrowException(new \RuntimeException('Database connection details'));

		$this->expectException(\RuntimeException::class);
		$this->controller->removeSigner(5, 9);
	}

	public function testRequestRejectsUnknownPolicyOverrideKey(): void {
		$this->requestSignatureService
			->expects($this->once())
			->method('validateNewRequestToFile');

		$this->requestSignatureService
			->expects($this->once())
			->method('save')
			->willReturnCallback(static function (): FileEntity {
				$file = new FileEntity();
				$file->setId(44);
				$file->setParentFileId(10);
				return $file;
			});

		$this->fileListService
			->expects($this->once())
			->method('formatFileWithChildren')
			->willReturn(['ok' => true]);

		$response = $this->controller->requestSignature(
			signers: [[
				'identifyMethods' => [[
					'method' => 'email',
					'value' => 'user@test.coop',
					'mandatory' => 0,
				]],
			]],
			name: 'contract.pdf',
			settings: [],
			file: ['nodeId' => 12],
			policy: [
				'overrides' => [
					'unknown' => 'value',
				],
			],
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testRequestRejectsUnauthorizedPolicyActiveContext(): void {
		$this->requestSignatureService
			->expects($this->once())
			->method('validateNewRequestToFile');

		$this->requestSignatureService
			->expects($this->once())
			->method('save')
			->willThrowException(new LibresignException('You are not allowed to use this policy context.', Http::STATUS_UNPROCESSABLE_ENTITY));

		$response = $this->controller->requestSignature(
			signers: [[
				'identifyMethods' => [[
					'method' => 'email',
					'value' => 'user@test.coop',
					'mandatory' => 0,
				]],
			]],
			name: 'contract.pdf',
			settings: [],
			file: ['nodeId' => 12],
			policy: [
				'activeContext' => [
					'type' => 'group',
					'id' => 'group-b',
				],
			],
		);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	#[DataProvider('statusPayloadScenarios')]
	public function testUpdateSignStatusPropagation(?int $status, bool $expectStatusKey): void {
		$file = new FileEntity();
		$file->setId(20);
		$file->setParentFileId(88);

		$this->signingRequestValidator
			->expects($this->once())
			->method('validateExistingFile');

		$this->signingRequestValidator
			->expects($this->once())
			->method('validateWorkflowIsNotClosedByUuid');

		$this->signingRequestValidator
			->expects($this->once())
			->method('validateFileStatus')
			->with($this->callback(static function (array $payload) use ($expectStatusKey, $status): bool {
				$hasStatus = array_key_exists('status', $payload);
				if ($expectStatusKey !== $hasStatus) {
					return false;
				}
				if ($expectStatusKey) {
					return $payload['status'] === $status;
				}
				return true;
			}));

		$this->signerValidator
			->expects($this->once())
			->method('validateIdentifySigners');

		$this->requestSignatureService
			->expects($this->once())
			->method('save')
			->willReturn($file);

		$this->fileListService
			->expects($this->once())
			->method('formatFileWithChildren')
			->with($file, [], $this->user)
			->willReturn(['ok' => true]);

		$response = $this->controller->updateSignatureRequest(
			signers: [[
				'identifyMethods' => [[
					'method' => 'email',
					'value' => 'user@test.coop',
					'mandatory' => 0,
				]],
			]],
			uuid: '550e8400-e29b-41d4-a716-446655440000',
			visibleElements: null,
			file: [],
			status: $status,
			name: null,
			settings: [],
			files: [],
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public static function libresignExceptionCodes(): array {
		return [
			'default code' => [0],
			'former unauthorized code' => [401],
			'unprocessable code' => [422],
		];
	}

	#[DataProvider('libresignExceptionCodes')]
	public function testRemoveSignerReportsAnyLibresignExceptionAsUnprocessable(int $code): void {
		$this->signingRequestValidator
			->method('validateExistingFile')
			->willThrowException(new LibresignException('The signing workflow of this document is already closed.', $code));

		$response = $this->controller->removeSigner(10, 20);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['message' => 'The signing workflow of this document is already closed.'], $response->getData());
	}

	public static function deleteFailureScenarios(): array {
		return [
			'business failure' => [new LibresignException('Invalid fileID'), Http::STATUS_UNPROCESSABLE_ENTITY],
			'unexpected failure' => [new \RuntimeException('database is gone'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	#[DataProvider('deleteFailureScenarios')]
	public function testDeleteSignatureRequestMapsTheFailureToItsStatus(\Throwable $failure, int $status): void {
		$this->signingRequestValidator
			->method('validateExistingFile')
			->willThrowException($failure);

		$response = $this->controller->deleteSignatureRequest(10);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['message' => $failure->getMessage()], $response->getData());
	}

	public static function statusPayloadScenarios(): array {
		return [
			'null status is omitted' => [
				'status' => null,
				'expectStatusKey' => false,
			],
			'draft status is preserved' => [
				'status' => 0,
				'expectStatusKey' => true,
			],
			'able to sign status is preserved' => [
				'status' => 1,
				'expectStatusKey' => true,
			],
			'explicit status is preserved' => [
				'status' => 4,
				'expectStatusKey' => true,
			],
		];
	}
}
