<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenApiSessionElementSchemaTest extends TestCase {
	public static function specificationProvider(): array {
		return [
			'default scope' => ['openapi.json'],
			'full scope' => ['openapi-full.json'],
		];
	}

	#[DataProvider('specificationProvider')]
	public function testSessionAndAccountElementsHaveDistinctContracts(string $file): void {
		$source = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
		self::assertNotFalse($source);
		$schemas = json_decode($source, true, 512, JSON_THROW_ON_ERROR)['components']['schemas'];

		self::assertSame(['type', 'file', 'starred', 'createdAt'], $schemas['SessionElement']['required']);
		self::assertArrayNotHasKey('id', $schemas['SessionElement']['properties']);
		self::assertArrayNotHasKey('userId', $schemas['SessionElement']['properties']);
		self::assertContains('id', $schemas['UserElement']['required']);
		self::assertContains('userId', $schemas['UserElement']['required']);
		self::assertSame(
			'#/components/schemas/SessionElement',
			$schemas['SessionElementsResponse']['properties']['elements']['items']['$ref'],
		);
		foreach (['UserElementsResponse', 'UserElementsMessageResponse'] as $response) {
			self::assertEqualsCanonicalizing(
				['#/components/schemas/UserElement', '#/components/schemas/SessionElement'],
				array_column($schemas[$response]['properties']['elements']['items']['anyOf'], '$ref'),
			);
		}
	}
}
