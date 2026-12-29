<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use DateTime;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class SignFileControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testSignUsingFileIdWithInvalidFileToSign():void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');

		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/file_id/171')
			->withRequestBody([
				'identifyValue' => 'secretPassword',
				'method' => 'password',
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('File not found', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignUsingFileIdWithInvalidUuidToSign():void {
		$this->createAccount('username', 'password');
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/uuid/invalid')
			->withRequestBody([
				'identifyValue' => 'secretPassword',
				'method' => 'password',
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('Invalid UUID', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignUsingFileIdWithAlreadySignedFile():void {
		$user = $this->createAccount('username', 'password');

		$user->setEMailAddress('person@test.coop');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'account',
						'mandatory' => 0,
						'value' => 'username',
					]],
				],
			],
			'userManager' => $user,
		]);
		$signers = $this->getSignersFromFileId($file->getId());
		$signers[0]->setSigned(new DateTime());
		$signRequest = \OCP\Server::get(\OCA\Libresign\Db\SignRequestMapper::class);
		$signRequest->update($signers[0]);

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/uuid/' . $signers[0]->getUuid())
			->withRequestBody([
				'identifyValue' => 'secretPassword',
				'method' => 'password',
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('File already signed.', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignUsingFileIdWithNotFoundFile():void {
		$user = $this->createAccount('username', 'password');

		$user->setEMailAddress('person@test.coop');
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
		$folderService = \OCP\Server::get(\OCA\Libresign\Service\FolderService::class);
		$libresignFolder = $folderService->getFolder();
		$libresignFolder->delete();

		$signers = $this->getSignersFromFileId($file->getId());
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/uuid/' . $signers[0]->getUuid())
			->withRequestBody([
				'identifyValue' => 'secretPassword',
				'method' => 'password',
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('File not found', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignUsingUuidWithEmptyToken():void {
		$user = $this->createAccount('username', 'password');

		$user->setEMailAddress('person@test.coop');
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

		$signers = $this->getSignersFromFileId($file->getId());
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/uuid/' . $signers[0]->getUuid())
			->withRequestBody([
				'method' => 'password',
				'token' => '',
			])
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testSignWithCertificateButEmptyPassword():void {
		$user = $this->createAccount('username', 'password');

		$user->setEMailAddress('person@test.coop');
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

		$signers = $this->getSignersFromFileId($file->getId());
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withPath('/api/v1/sign/uuid/' . $signers[0]->getUuid())
			->withRequestBody([
				'method' => 'password',
				'token' => '',
			])
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testAccountSignatureEndpointWithFailure():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'signPassword' => ''
			])
			->withPath('/api/v1/account/signature')
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testDeleteSignFileIdSignRequestIdWithSuccess():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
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

		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');

		$signers = $this->getSignersFromFileId($file->getId());
		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password')
			])
			->withPath('/api/v1/sign/file_id/' . $file->getId() . '/' . $signers[0]->getId());

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testDeleteSignFileIdSignRequestIdWithError():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/sign/file_id/171/171')
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testDeleteUsingSignFileIdWithSuccess():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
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

		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');

		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password')
			])
			->withPath('/api/v1/sign/file_id/' . $file->getId());

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testDeleteUsingSignFileIdWithInvalidSignRequestGroup():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/sign/file_id/171')
			->expectStatus(422);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testDeleteUsingSignFileIdWithInvalidFile():void {
		$this->createAccount('username', 'password');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');

		$this->request
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/sign/file_id/171')
			->expectStatus(422);

		$this->assertRequest();
	}

	public static function invalidUuidProvider(): array {
		return [
			'malformed' => ['invalid'],
			'unknown' => ['11111111-1111-4111-8111-111111111111'],
		];
	}

	#[DataProvider('invalidUuidProvider')]
	#[RunInSeparateProcess]
	public function testSignRenewRejectsInvalidUuid(string $uuid): void {
		$data = $this->requestRenew($uuid, 'email', 404);

		$this->assertSame('Invalid UUID', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignRenewRejectsUnknownMethod(): void {
		$signRequest = $this->createEmailSignRequest();

		$data = $this->requestRenew($signRequest->getUuid(), 'invalid', 422);

		$this->assertSame('Invalid identification method', $data['message']);
	}

	#[RunInSeparateProcess]
	public function testSignRenewRejectsExpiredRequest(): void {
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'maximum_validity', 60);
		$signRequest = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'maximum_validity', 0);

		$data = $this->requestRenew($signRequest->getUuid(), 'email', 422);

		$this->assertStringContainsString('expired', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSignRenewKeepsUnlimitedValidityWhenALimitIsAddedLater(): void {
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'maximum_validity', 0);
		$signRequest = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'maximum_validity', 60);

		$data = $this->requestRenew($signRequest->getUuid(), 'email', 200);

		$this->assertSame('Renewed with success. Access the link again.', $data['message']);
	}

	#[RunInSeparateProcess]
	public function testSignRenewRejectsSignedRequest(): void {
		$signRequest = $this->createEmailSignRequest();
		$signRequest->setSigned(new DateTime('now', new \DateTimeZone('UTC')));
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$data = $this->requestRenew($signRequest->getUuid(), 'email', 422);

		$this->assertSame(JSActions::ACTION_REDIRECT, $data['action']);
		$this->assertStringContainsString($signRequest->getUuid(), $data['redirect']);
	}

	private function requestRenew(string $uuid, string $method, int $status): array {
		$this->request
			->withMethod('POST')
			->withPath("/api/v1/sign/uuid/$uuid/renew/$method")
			->expectStatus($status);

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);
		return $body['ocs']['data'];
	}

	private function createEmailSignRequest(): SignRequest {
		return $this->createSignRequest('email', 'signer@test.coop');
	}

	private function createSignRequest(string $method, string $value): SignRequest {
		$user = $this->createAccount('requester', 'password', 'testGroup');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [['identifyMethods' => [['method' => $method, 'mandatory' => 0, 'value' => $value]]]],
			'userManager' => $user,
		]);
		return $this->getSignersFromFileId($file->getId())[0];
	}

	private function ageSignRequest(SignRequest $signRequest): void {
		$signRequest->setCreatedAt(new DateTime('-1 day', new \DateTimeZone('UTC')));
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);
	}

	public static function signerOperations(): array {
		return [
			'reject' => ['reject', ['comment' => 'Not agreed']],
			'request code' => ['code', ['identifyMethod' => 'email', 'signMethod' => 'emailToken']],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('signerOperations')]
	public function testSignerOperationRejectsUnknownUuid(string $operation, array $body): void {
		$data = $this->requestSignerError('/api/v1/sign/uuid/11111111-1111-4111-8111-111111111111/' . $operation, $body);

		$this->assertSame(JSActions::ACTION_DO_NOTHING, $data['action']);
		$this->assertNotEmpty($data['errors']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('signerOperations')]
	public function testSignerOperationSendsAnonymousAccountSignerToLogin(string $operation, array $body): void {
		$this->createAccount('signer', 'password');
		$uuid = $this->createSignRequest('account', 'signer')->getUuid();

		$data = $this->requestSignerError("/api/v1/sign/uuid/$uuid/$operation", $body);

		$this->assertSame(JSActions::ACTION_REDIRECT, $data['action']);
		$this->assertStringContainsString($uuid, $data['redirect']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('signerOperations')]
	public function testSignerOperationOffersToRenewAnExpiredLink(string $operation, array $body): void {
		$signRequest = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'renewal_interval', 60);

		$data = $this->requestSignerError('/api/v1/sign/uuid/' . $signRequest->getUuid() . '/' . $operation, $body);

		$this->assertSame(JSActions::ACTION_RENEW_EMAIL, $data['action']);
		$this->assertSame($signRequest->getUuid(), $data['uuid']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('signerOperations')]
	public function testSignerOperationRejectsTheSessionOfAnotherAccount(string $operation, array $body): void {
		$this->createAccount('another', 'password');
		$uuid = $this->createEmailSignRequest()->getUuid();

		$data = $this->requestSignerError("/api/v1/sign/uuid/$uuid/$operation", $body, 'another:password');

		$this->assertSame('authentication_required', $data['page_state']);
	}

	private function requestSignerError(string $path, array $body, ?string $credentials = null): array {
		$headers = ['Content-Type' => 'application/json'];
		if ($credentials !== null) {
			$headers['Authorization'] = 'Basic ' . base64_encode($credentials);
		}
		$this->request
			->withMethod('POST')
			->withRequestHeader($headers)
			->withPath($path)
			->withRequestBody($body)
			->expectStatus(422);

		$response = json_decode($this->assertRequest()->getBody()->getContents(), true);
		return $response['ocs']['data'];
	}
}
