<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class NotifyControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testDismissNotificationReturnsAnEmptyObject(): void {
		$this->createAccount('username', 'password');
		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'OCS-APIRequest' => 'true',
			])
			->withQuery([
				'objectType' => 'signRequest',
				'objectId' => 1,
				'subject' => 'new_sign_request',
				'timestamp' => 1700000000,
			])
			->withPath('/api/v1/notify/notification');

		$body = json_decode($this->assertRequest()->getBody()->getContents());

		$this->assertEquals(new \stdClass(), $body->ocs->data);
	}

	#[RunInSeparateProcess]
	public function testNotifySignersWithError():void {
		$this->createAccount('username', 'password');
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'fileId' => 171,
				'signers' => [
					[
						'email' => 'invalid@test.coop'
					]
				]
			])
			->withPath('/api/v1/notify/signers')
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testNotifySignersWithSuccess():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', true);
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'mandatory' => 0,
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $user,
		]);
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'fileId' => $file->getId(),
				'signers' => [
					[
						'email' => 'person@test.coop'
					]
				]
			])
			->withPath('/api/v1/notify/signers');

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testStatusRejectsUserWithoutPermission(): void {
		$this->createAccount('username', 'password');

		$data = $this->requestStatusError('username', 1);

		$this->assertSame('You are not allowed to create signature requests', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testStatusRejectsInvalidFile(): void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');

		$data = $this->requestStatusError('allowrequestsign', 999999);

		$this->assertSame('Invalid fileID', $data['message']);
	}

	private function requestStatusError(string $user, int $fileId): array {
		$this->request
			->withMethod('GET')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode($user . ':password'),
				'OCS-APIRequest' => 'true',
			])
			->withQuery(['fileId' => $fileId, 'signRequestId' => 1, 'requestId' => str_repeat('a', 32)])
			->withPath('/api/v1/notify/status')
			->expectStatus(422);

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);
		return $body['ocs']['data'];
	}
}
