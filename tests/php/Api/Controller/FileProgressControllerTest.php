<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class FileProgressControllerTest extends ApiTestCase {
	public static function invalidUuidProvider(): array {
		return [
			'malformed' => ['invalid'],
			'unknown' => ['11111111-1111-4111-8111-111111111111'],
		];
	}

	#[RunInSeparateProcess]
	#[DataProvider('invalidUuidProvider')]
	public function testCheckProgressByUuidRejectsInvalidUuid(string $uuid): void {
		$this->request
			->withMethod('GET')
			->withPath('/api/v1/file/progress/' . $uuid)
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('Invalid UUID', $body['ocs']['data']['errors'][0]['message']);
	}
}
