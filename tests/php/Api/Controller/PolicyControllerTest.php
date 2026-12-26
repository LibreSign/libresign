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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class PolicyControllerTest extends ApiTestCase {
	public static function policyWrites(): array {
		return [
			'system' => ['POST', '/api/v1/policies/system/signature_flow', ['value' => 'parallel', 'allowChildOverride' => true]],
			'user preference' => ['PUT', '/api/v1/policies/user/signature_flow', ['value' => 'parallel']],
			'clear user preference' => ['DELETE', '/api/v1/policies/user/signature_flow', []],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('policyWrites')]
	public function testWriteReturnsTheResultingPolicy(string $method, string $path, array $body): void {
		$data = $this->requestAsAdmin($method, $path, $body);

		$this->assertSame('signature_flow', $data['policy']['policyKey']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testEffectiveReturnsTheRuleCounts(): void {
		$data = $this->requestAsAdmin('GET', '/api/v1/policies/effective');

		$this->assertArrayHasKey('groupCount', $data['policies']['signature_flow']);
	}

	private function requestAsAdmin(string $method, string $path, array $body = []): array {
		$this->createAccount('policyadmin', 'password', 'admin');
		$this->request
			->withMethod($method)
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('policyadmin:password'),
				'Content-Type' => 'application/json',
				'OCS-APIRequest' => 'true',
			])
			->withPath($path);
		if ($body !== []) {
			$this->request->withRequestBody($body);
		}

		$response = json_decode($this->assertRequest()->getBody()->getContents(), true);
		return $response['ocs']['data'];
	}
}
