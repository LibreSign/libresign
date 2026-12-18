<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Libresign\Controller\FileController;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class FileControllerUploadSettingsTest extends TestCase {
	/** @var list<string> */
	private array $partPaths = [];

	protected function tearDown(): void {
		foreach ($this->partPaths as $path) {
			if (file_exists($path)) {
				unlink($path);
			}
		}
		$this->partPaths = [];
		parent::tearDown();
	}

	private function part(string $content): array {
		$path = (string)tempnam(sys_get_temp_dir(), 'libresign-settings-');
		$this->partPaths[] = $path;
		file_put_contents($path, $content);

		return [
			'name' => 'blob',
			'tmp_name' => $path,
			'type' => 'application/json',
			'size' => strlen($content),
			'error' => UPLOAD_ERR_OK,
		];
	}

	/**
	 * @param array<string, mixed> $collaborators
	 */
	private function controller(?array $settingsPart, array $collaborators = []): FileController {
		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->willReturnCallback(
			static fn (string $key): ?array => $key === 'settings' ? $settingsPart : null,
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $message): string => $message);

		$reflection = new ReflectionClass(FileController::class);
		/** @var FileController $controller */
		$controller = $reflection->newInstanceWithoutConstructor();
		$collaborators += [
			'request' => $request,
			'l10n' => $l10n,
			'fileService' => $this->createMock(FileService::class),
		];
		foreach ($collaborators as $property => $value) {
			$reflection->getProperty($property)->setValue($controller, $value);
		}

		return $controller;
	}

	private function userSession(?IUser $user = null): IUserSession {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user ?? $this->createMock(IUser::class));
		return $userSession;
	}

	private function resolve(FileController $controller, array|string $settings): array {
		return (new ReflectionMethod(FileController::class, 'resolveUploadSettings'))
			->invoke($controller, $settings);
	}

	public function testKeepsFormFieldsWhenThereIsNoSettingsPart(): void {
		self::assertSame(
			['folderName' => 'from-fields'],
			$this->resolve($this->controller(null), ['folderName' => 'from-fields']),
		);
	}

	public function testRejectsEmptySettingsWhenDocumentsFillTheUploadLimit(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 1) {
			self::markTestSkipped('max_file_uploads is unlimited');
		}
		$files = ['tmp_name' => array_fill(0, $limit, '/tmp/doc')];
		$controller = $this->controller(null, ['request' => $this->requestWithFiles($files)]);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('The upload reached the file limit of the server. Send "settings" as a form field.');
		$this->resolve($controller, []);
	}

	public function testKeepsSettingsSentAsFieldWhenDocumentsFillTheUploadLimit(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 1) {
			self::markTestSkipped('max_file_uploads is unlimited');
		}
		$files = ['tmp_name' => array_fill(0, $limit, '/tmp/doc')];
		$controller = $this->controller(null, ['request' => $this->requestWithFiles($files)]);

		self::assertSame([], $this->resolve($controller, '{}'));
	}

	public function testAcceptsEmptySettingsBelowTheUploadLimit(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 2) {
			self::markTestSkipped('max_file_uploads leaves no room for the check');
		}
		$files = ['tmp_name' => array_fill(0, $limit - 1, '/tmp/doc')];
		$controller = $this->controller(null, ['request' => $this->requestWithFiles($files)]);

		self::assertSame([], $this->resolve($controller, []));
	}

	public function testRejectsSettingsPartThatFillsTheLastUploadSlotWithoutDeclaredCount(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 2) {
			self::markTestSkipped('max_file_uploads leaves no room for the check');
		}
		$files = ['tmp_name' => array_fill(0, $limit - 1, '/tmp/doc')];
		$part = $this->part('{}');
		$controller = $this->controller($part, ['request' => $this->requestWithFiles($files, $part)]);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('The upload reached the file limit of the server. Send "expectedFilesCount" or send "settings" as a form field.');
		$this->resolve($controller, []);
	}

	public function testAcceptsSettingsPartThatFillsTheLastUploadSlotWithDeclaredCount(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 2) {
			self::markTestSkipped('max_file_uploads leaves no room for the check');
		}
		$files = ['tmp_name' => array_fill(0, $limit - 1, '/tmp/doc')];
		$part = $this->part('{"folderName":"contracts"}');
		$controller = $this->controller($part, ['request' => $this->requestWithFiles($files, $part, (string)($limit - 1))]);

		self::assertSame(['folderName' => 'contracts'], $this->resolve($controller, []));
	}

	public function testAcceptsSettingsPartBelowTheLastUploadSlot(): void {
		$limit = (int)ini_get('max_file_uploads');
		if ($limit < 3) {
			self::markTestSkipped('max_file_uploads leaves no room for the check');
		}
		$files = ['tmp_name' => array_fill(0, $limit - 2, '/tmp/doc')];
		$part = $this->part('{}');
		$controller = $this->controller($part, ['request' => $this->requestWithFiles($files, $part)]);

		self::assertSame([], $this->resolve($controller, []));
	}

	public function testUploadWithDocumentThatFailedToUploadReturns422(): void {
		$user = $this->createMock(IUser::class);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$fileService = $this->createMock(FileService::class);
		$fileService->method('validateUploadedFile')
			->willThrowException(new InvalidArgumentException('The uploaded file is invalid'));
		$request = $this->requestWithFiles([
			'tmp_name' => '/tmp/doc',
			'name' => 'doc.pdf',
			'type' => 'application/pdf',
			'size' => 1,
			'error' => UPLOAD_ERR_PARTIAL,
		], null, null, 'file');
		$requestSignatureService = $this->createMock(RequestSignatureService::class);
		$requestSignatureService->expects($this->never())->method('saveFiles');

		$response = $this->controller(null, [
			'request' => $request,
			'userSession' => $userSession,
			'signingRequestValidator' => $this->createMock(SigningRequestValidator::class),
			'fileService' => $fileService,
			'requestSignatureService' => $requestSignatureService,
		])->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('The uploaded file is invalid', $response->getData()['message']);
	}

	public function testAddFileToEnvelopeWithDocumentThatFailedToUploadReturns422(): void {
		$envelope = new File();
		$envelope->setId(1);
		$envelope->setNodeType('envelope');
		$envelope->setStatus(FileStatus::DRAFT->value);
		$fileMapper = $this->createMock(FileMapper::class);
		$fileMapper->method('getByUuid')->willReturn($envelope);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$fileService = $this->createMock(FileService::class);
		$fileService->method('validateUploadedFile')
			->willThrowException(new InvalidArgumentException('The uploaded file is invalid'));
		$request = $this->requestWithFiles([
			'tmp_name' => ['/tmp/doc'],
			'name' => ['doc.pdf'],
			'type' => ['application/pdf'],
			'size' => [1],
			'error' => [UPLOAD_ERR_PARTIAL],
		]);

		$response = $this->controller(null, [
			'request' => $request,
			'userSession' => $userSession,
			'signingRequestValidator' => $this->createMock(SigningRequestValidator::class),
			'fileMapper' => $fileMapper,
			'fileService' => $fileService,
		])->addFileToEnvelope('uuid');

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('The uploaded file is invalid', $response->getData()['message']);
	}

	private function requestWithFiles(array $files, ?array $settingsPart = null, ?string $expectedFilesCount = null, string $key = 'files'): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->willReturnCallback(
			static fn (string $name): ?array => match ($name) {
				$key => $files,
				'settings' => $settingsPart,
				default => null,
			},
		);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name): ?string => $name === 'expectedFilesCount' ? $expectedFilesCount : null,
		);
		return $request;
	}

	public static function validParts(): array {
		return [
			'folder name' => ['{"folderName":"contracts"}', ['folderName' => 'contracts']],
			'nested list' => ['{"folderPatterns":[{"name":"name"}]}', ['folderPatterns' => [['name' => 'name']]]],
			'empty object' => ['{}', []],
			'number that overflows' => ['{"envelopeFolderId":1e309}', ['envelopeFolderId' => INF]],
		];
	}

	#[DataProvider('validParts')]
	public function testReadsSettingsSentAsJsonPart(string $content, array $expected): void {
		self::assertSame($expected, $this->resolve($this->controller($this->part($content)), []));
	}

	public static function invalidParts(): array {
		return [
			'not JSON' => ['folderName=contracts'],
			'empty' => [''],
			'string' => ['"contracts"'],
			'list' => ['["contracts"]'],
			'null' => ['null'],
		];
	}

	#[DataProvider('invalidParts')]
	public function testRejectsPartThatIsNotAJsonObject(string $content): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid settings');
		$this->resolve($this->controller($this->part($content)), []);
	}

	#[DataProvider('validParts')]
	public function testReadsSettingsSentAsJsonPartWithoutFilename(string $content, array $expected): void {
		self::assertSame($expected, $this->resolve($this->controller(null), $content));
	}

	#[DataProvider('invalidParts')]
	public function testRejectsStringThatIsNotAJsonObject(string $content): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid settings');
		$this->resolve($this->controller(null), $content);
	}

	public function testRejectsRepeatedSettingsParts(): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid settings');
		$this->resolve($this->controller(['tmp_name' => ['/tmp/a', '/tmp/b']]), []);
	}

	public function testRejectsPartThatFailsUploadValidation(): void {
		$fileService = $this->createMock(FileService::class);
		$fileService->expects($this->once())
			->method('validateUploadedFile')
			->willThrowException(new InvalidArgumentException('The uploaded file is invalid'));

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Invalid settings');
		$this->resolve($this->controller($this->part('{}'), ['fileService' => $fileService]), []);
	}

	public function testUploadWithInvalidSettingsReturns422WithoutSaving(): void {
		$requestSignatureService = $this->createMock(RequestSignatureService::class);
		$requestSignatureService->expects($this->never())->method('saveFiles');

		$response = $this->controller($this->part('nope'), [
			'userSession' => $this->userSession(),
			'signingRequestValidator' => $this->createMock(SigningRequestValidator::class),
			'requestSignatureService' => $requestSignatureService,
		])->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('Invalid settings', $response->getData()['message']);
	}

	public function testUploadChecksPermissionBeforeReadingSettings(): void {
		$signingValidator = $this->createMock(SigningRequestValidator::class);
		$signingValidator->method('canRequestSign')
			->willThrowException(new LibresignException('You are not allowed to create signature requests'));
		$fileService = $this->createMock(FileService::class);
		$fileService->expects($this->never())->method('validateUploadedFile');

		$response = $this->controller($this->part('nope'), [
			'userSession' => $this->userSession(),
			'signingRequestValidator' => $signingValidator,
			'fileService' => $fileService,
		])->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('You are not allowed to create signature requests', $response->getData()['message']);
	}

	public function testUploadWithoutFileReturns422WithoutSaving(): void {
		$user = $this->createMock(IUser::class);
		$signingValidator = $this->createMock(SigningRequestValidator::class);
		$signingValidator->expects($this->once())->method('canRequestSign')->with($user);
		$requestSignatureService = $this->createMock(RequestSignatureService::class);
		$requestSignatureService->expects($this->never())->method('saveFiles');

		$response = $this->controller(null, [
			'userSession' => $this->userSession($user),
			'signingRequestValidator' => $signingValidator,
			'requestSignatureService' => $requestSignatureService,
		])->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('File or files parameter is required', $response->getData()['message']);
	}
}
