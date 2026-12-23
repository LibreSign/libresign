<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenApiResponseShapeTest extends TestCase {
	private static function spec(): array {
		$source = file_get_contents(dirname(__DIR__, 4) . '/openapi-full.json');
		self::assertNotFalse($source);
		return json_decode($source, true, 512, JSON_THROW_ON_ERROR);
	}

	private static function operation(array $spec, string $operationId): array {
		foreach ($spec['paths'] as $methods) {
			foreach ($methods as $operation) {
				if (($operation['operationId'] ?? null) === $operationId) {
					return $operation;
				}
			}
		}
		self::fail('Operation not found: ' . $operationId);
	}

	public static function emptyObjectOperations(): array {
		return [
			'account-signature-generate' => ['account-signature-generate'],
			'notify-notification-dismiss' => ['notify-notification-dismiss'],
		];
	}

	#[DataProvider('emptyObjectOperations')]
	public function testEmptyObjectResponsesDeclareAnObjectData(string $operationId): void {
		$data = self::operation(self::spec(), $operationId)['responses']['200']['content']['application/json']['schema']['properties']['ocs']['properties']['data'];

		self::assertSame('object', $data['type']);
		self::assertArrayNotHasKey('items', $data);
	}

	public function testSignerSubjectIsADistinguishedNameMap(): void {
		$schemas = self::spec()['components']['schemas'];

		self::assertSame(['$ref' => '#/components/schemas/CertificateSubject'], $schemas['SignerDetail']['allOf'][1]['properties']['subject']);
		self::assertNotContains('subject', $schemas['SignerDetail']['allOf'][1]['required']);
		self::assertSame('object', $schemas['CertificateSubject']['type']);
		self::assertSame(
			['string', 'array'],
			array_column($schemas['CertificateSubject']['additionalProperties']['oneOf'], 'type'),
		);
	}

	public function testFooterTemplateVariableExampleAcceptsStringAndInteger(): void {
		$example = self::spec()['components']['schemas']['FooterTemplateResponse']['properties']['template_variables']['additionalProperties']['properties']['example'];

		self::assertSame(['string', 'integer'], array_column($example['oneOf'], 'type'));
	}
}
