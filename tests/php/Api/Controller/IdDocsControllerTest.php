<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicyValue;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class IdDocsControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testPostIdDocsWithInvalidData():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'files' => [
					[
						'type' => 'INVALID',
						'file' => [
							'base64' => 'invalid'
						]
					]
				]
			])
			->withPath('/api/v1/id-docs')
			->expectStatus(401);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertArrayHasKey('meta', $body['ocs']);
		$this->assertSame([
			'file' => 0,
			'type' => 'danger',
			'message' => 'Invalid file type.',
		], $body['ocs']['data']);
	}

	#[RunInSeparateProcess]
	public function testPostIdDocsWithSuccess():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'files' => [
					[
						'type' => 'IDENTIFICATION',
						'file' => [
							'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))
						]
					]
				]
			])
			->withPath('/api/v1/id-docs');

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testApprovalListWithSuccess():void {
		$this->createAccount('allowapprove', 'password', 'testGroup');

		\OCP\Server::get(PolicyService::class)->saveSystem(
			ApprovalGroupsPolicy::KEY,
			ApprovalGroupsPolicyValue::encode(['testGroup']),
			false,
		);

		$this->request
			->withPath('/api/v1/id-docs/approval/list')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowapprove:password')
			]);

		$this->assertRequest();
	}
}
