<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use OCA\Libresign\Service\File\CertificateSignersMergeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/lib/Service/File/CertificateSignersMergeService.php';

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

	public function testSignerCertificateValidityIsDeclaredWithTheTypeSentByTheRuntime(): void {
		$fileData = new \stdClass();
		(new CertificateSignersMergeService())->merge(
			$fileData,
			[['chain' => [['validFrom_time_t' => 1769644731, 'validTo_time_t' => 1769731131]]]],
			'localhost',
			'Signed',
			static fn (array $certificate, string $host): ?string => null,
			static fn (string $method, string $value): string => $method . ':' . $value,
			static fn (string $accountId): ?string => null,
		);
		$signer = $fileData->signers[0];
		$signerProperties = self::spec()['components']['schemas']['SignerDetail']['allOf'][1]['properties'];

		self::assertSame('2026-01-28T23:58:51+00:00', $signer->valid_from);
		self::assertSame('2026-01-29T23:58:51+00:00', $signer->valid_to);
		self::assertSame(['type' => get_debug_type($signer->valid_from)], $signerProperties['valid_from']);
		self::assertSame(['type' => get_debug_type($signer->valid_to)], $signerProperties['valid_to']);
	}

	public function testFooterTemplateVariableExampleAcceptsStringAndInteger(): void {
		$example = self::spec()['components']['schemas']['FooterTemplateResponse']['properties']['template_variables']['additionalProperties']['properties']['example'];

		self::assertSame(['string', 'integer'], array_column($example['oneOf'], 'type'));
	}
}
