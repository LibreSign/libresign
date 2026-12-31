<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenApiExternalSigningWorkflowTest extends TestCase {
	private static function loadSpec(string $name): array {
		$content = file_get_contents(dirname(__DIR__, 4) . '/' . $name);
		self::assertNotFalse($content);
		return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return array{string, array} */
	private static function operation(array $spec, string $operationId): array {
		foreach ($spec['paths'] as $path => $operations) {
			foreach ($operations as $operation) {
				if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
					return [$path, $operation];
				}
			}
		}
		self::fail('Missing operation: ' . $operationId);
	}

	/** @return array<string, array{string, string}> */
	public static function operations(): array {
		return [
			'availability' => ['external_signing_workflow-availability', '/availability'],
			'start' => ['external_signing_workflow-start', '/sessions'],
			'continue' => ['external_signing_workflow-continue', '/continue'],
			'status' => ['external_signing_workflow-status', '/status'],
		];
	}

	#[DataProvider('operations')]
	public function testTheSignerOperationIsPublicSigningApiWithTheTokenOnlyInTheBody(string $operationId, string $suffix): void {
		[$path, $operation] = self::operation(self::loadSpec('openapi.json'), $operationId);

		self::assertStringEndsWith('/api/{apiVersion}/signing/external/{uuid}' . $suffix, $path);
		self::assertSame(['signing'], $operation['tags']);
		self::assertNotContains('token', array_column($operation['parameters'] ?? [], 'name'));
		self::assertArrayHasKey('token', $operation['requestBody']['content']['application/json']['schema']['properties']);
	}

	#[DataProvider('operations')]
	public function testTheSignerOperationIsNotAnAdministrationOperation(string $operationId): void {
		$spec = self::loadSpec('openapi-administration.json');
		foreach ($spec['paths'] as $operations) {
			self::assertNotContains($operationId, array_column(array_filter($operations, is_array(...)), 'operationId'));
		}
	}

	public function testContinuingAnswersAcceptedWhileTheOutcomeIsPendingOrUncertain(): void {
		[, $operation] = self::operation(self::loadSpec('openapi.json'), 'external_signing_workflow-continue');

		self::assertArrayHasKey('202', $operation['responses']);
	}

	public function testContinuingDocumentsThatTheProviderMayBeUnavailable(): void {
		[, $operation] = self::operation(self::loadSpec('openapi.json'), 'external_signing_workflow-continue');

		self::assertArrayHasKey('503', $operation['responses']);
	}

	public function testThePreparationRequestDoesNotTakeASignatureProfile(): void {
		[, $operation] = self::operation(self::loadSpec('openapi.json'), 'external_signing_workflow-start');

		self::assertArrayNotHasKey('profile', $operation['requestBody']['content']['application/json']['schema']['properties']);
	}

	public function testTheSessionSchemaExposesNoSignerOrDocumentData(): void {
		$session = self::loadSpec('openapi.json')['components']['schemas']['ExternalSigningSession'];

		self::assertSame(['id', 'status', 'revision', 'integrationId', 'credentialId', 'certificateSha256', 'expiresAt'], array_keys($session['properties']));
	}
}
