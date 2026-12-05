<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `file-save` documents only the JSON references. Its binary uploads are
 * documented by `file-upload`, because a generated client can use only one
 * request media type per operation.
 */
final class OpenApiMultipartUploadsTest extends TestCase {
	// TODO(#9087): Remove .patches/openapi-extractor-request-file.diff and the
	// RequestFile attribute when a nextcloud/openapi-extractor release contains
	// nextcloud/openapi-extractor#405 and OCP ships the attribute.
	private const BINARY = ['type' => 'string', 'format' => 'binary'];

	public static function uploadProvider(): array {
		$single = static fn (string $field): array => [
			'required' => [$field],
			'properties' => [$field => self::BINARY],
		];

		return [
			'account PFX' => ['account-upload-pfx', ['openapi.json', 'openapi-full.json'], $single('file')],
			'validate binary' => ['file-validate-binary', ['openapi.json', 'openapi-full.json'], $single('file')],
			'signature background' => ['admin-signature-background-save', ['openapi-administration.json', 'openapi-full.json'], $single('image')],
			'certificate policy' => ['admin-save-certificate-policy', ['openapi-administration.json', 'openapi-full.json'], $single('pdf')],
			'envelope files' => ['file-add-file-to-envelope', ['openapi.json', 'openapi-full.json'], [
				'required' => ['files[]'],
				'properties' => [
					'expectedFilesCount' => ['type' => 'string', 'nullable' => true, 'default' => null, 'description' => 'Number of files the client sent'],
					'files[]' => ['type' => 'array', 'items' => self::BINARY, 'minItems' => 1],
				],
			]],
		];
	}

	/**
	 * @param list<string> $files
	 * @param array{required: list<string>, properties: array<string, array<string, mixed>>} $expected
	 */
	#[DataProvider('uploadProvider')]
	public function testUploadIsRequiredMultipartBody(string $operationId, array $files, array $expected): void {
		foreach ($files as $file) {
			$operation = $this->findOperation($file, $operationId);
			$requestBody = $operation['requestBody'] ?? null;
			self::assertIsArray($requestBody, "$file $operationId");
			self::assertTrue($requestBody['required'], "$file $operationId");
			// A JSON body can not carry a file, so multipart is the only media type.
			self::assertSame(['multipart/form-data'], array_keys($requestBody['content']), "$file $operationId");
			$schema = $requestBody['content']['multipart/form-data']['schema'];
			self::assertSame('object', $schema['type'], "$file $operationId");
			self::assertSame($expected['required'], $schema['required'], "$file $operationId");
			self::assertSame($expected['properties'], $schema['properties'], "$file $operationId");
		}
	}

	/**
	 * @param string $file
	 */
	#[DataProvider('publicScopes')]
	public function testFileUploadIsMultipartAndFileSaveStaysJson(string $file): void {
		$upload = $this->findOperation($file, 'file-upload');
		self::assertSame(['multipart/form-data'], array_keys($upload['requestBody']['content']), $file);
		$schema = $upload['requestBody']['content']['multipart/form-data']['schema'];
		self::assertSame(self::BINARY, $schema['properties']['file'], $file);
		self::assertSame(['type' => 'array', 'items' => self::BINARY], $schema['properties']['files[]'], $file);
		self::assertSame(['name', 'settings', 'expectedFilesCount', 'file', 'files[]'], array_keys($schema['properties']), $file);
		self::assertSame(['documents'], $upload['tags'], $file);

		$save = $this->findOperation($file, 'file-save');
		self::assertSame(['application/json'], array_keys($save['requestBody']['content']), $file);
		self::assertSame(['file', 'name', 'settings', 'files'], array_keys($save['requestBody']['content']['application/json']['schema']['properties']), $file);
	}

	public static function publicScopes(): array {
		return [
			'public' => ['openapi.json'],
			'full' => ['openapi-full.json'],
		];
	}

	public function testUploadsAreNotDocumentedInTheScopeThatDoesNotExposeThem(): void {
		self::assertNull($this->findOperationOrNull('openapi.json', 'admin-signature-background-save'));
		self::assertNull($this->findOperationOrNull('openapi.json', 'admin-save-certificate-policy'));
		self::assertNull($this->findOperationOrNull('openapi-administration.json', 'account-upload-pfx'));
		self::assertNull($this->findOperationOrNull('openapi-administration.json', 'file-add-file-to-envelope'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function loadSpec(string $file): array {
		$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
		self::assertNotFalse($source);

		return json_decode($source, true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function findOperation(string $file, string $operationId): array {
		$operation = $this->findOperationOrNull($file, $operationId);
		self::assertNotNull($operation, "$file has no operation $operationId");

		return $operation;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findOperationOrNull(string $file, string $operationId): ?array {
		foreach ($this->loadSpec($file)['paths'] as $methods) {
			foreach ($methods as $operation) {
				if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
					return $operation;
				}
			}
		}

		return null;
	}
}
