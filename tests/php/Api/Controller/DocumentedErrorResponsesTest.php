<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * assertRequest() compares the status and the body of each real response with
 * openapi-full.json, so an undocumented status or body fails the test.
 */
#[Group('DB')]
final class DocumentedErrorResponsesTest extends ApiTestCase {
	private const UNKNOWN_UUID = '11111111-1111-4111-8111-111111111111';

	public function setUp(): void {
		parent::setUp();
		\OCP\Server::get(\OC\SystemConfig::class)->setValue('ratelimit.protection.enabled', false);
	}

	public static function invalidUuidProvider(): array {
		return [
			'malformed' => ['invalid'],
			'unknown' => [self::UNKNOWN_UUID],
		];
	}

	#[RunInSeparateProcess]
	#[DataProvider('invalidUuidProvider')]
	public function testProgressRejectsInvalidUuid(string $uuid): void {
		$data = $this->requestError('GET', '/api/v1/file/progress/' . $uuid, 422);

		$this->assertSame('Invalid UUID', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	#[DataProvider('invalidUuidProvider')]
	public function testRenewRejectsInvalidUuid(string $uuid): void {
		$data = $this->requestError('POST', "/api/v1/sign/uuid/$uuid/renew/email", 404);

		$this->assertSame('Invalid UUID', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testRenewRejectsUnknownMethod(): void {
		[, $signRequest] = $this->createEmailSignRequest();

		$data = $this->requestError('POST', "/api/v1/sign/uuid/{$signRequest->getUuid()}/renew/invalid", 422);

		$this->assertSame('Invalid identification method', $data['message']);
	}

	#[RunInSeparateProcess]
	public function testRenewRejectsExpiredRequest(): void {
		[, $signRequest] = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'maximum_validity', 60);

		$data = $this->requestError('POST', "/api/v1/sign/uuid/{$signRequest->getUuid()}/renew/email", 422);

		$this->assertStringContainsString('expired', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testRenewRejectsSignedRequest(): void {
		[, $signRequest] = $this->createEmailSignRequest();
		$signRequest->setSigned(new \DateTime('now', new \DateTimeZone('UTC')));
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$data = $this->requestError('POST', "/api/v1/sign/uuid/{$signRequest->getUuid()}/renew/email", 422);

		$this->assertSame(JSActions::ACTION_REDIRECT, $data['action']);
		$this->assertStringContainsString($signRequest->getUuid(), $data['redirect']);
	}

	#[RunInSeparateProcess]
	public function testNotifyStatusRejectsUserWithoutPermission(): void {
		$this->createAccount('username', 'password');

		$data = $this->requestError('GET', '/api/v1/notify/status', 422, ['Authorization' => 'Basic ' . base64_encode('username:password')], [
			'fileId' => 1, 'signRequestId' => 1, 'requestId' => str_repeat('a', 32),
		]);

		$this->assertSame('You are not allowed to create signature requests', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testNotifyStatusRejectsInvalidFile(): void {
		$this->createRequester();
		$data = $this->requestError('GET', '/api/v1/notify/status', 422, ['Authorization' => 'Basic ' . base64_encode('requester:password')], [
			'fileId' => 999999, 'signRequestId' => 1, 'requestId' => str_repeat('a', 32),
		]);

		$this->assertSame('Invalid fileID', $data['message']);
	}

	#[RunInSeparateProcess]
	#[DataProvider('invalidUuidProvider')]
	public function testSavedElementsRejectInvalidUuid(string $uuid): void {
		$data = $this->requestSavedElementsError($uuid, 404);

		$this->assertSame('Invalid UUID', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSavedElementsAskToRenewExpiredLink(): void {
		[, $signRequest] = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'renewal_interval', 60);

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_RENEW_EMAIL, $data['action']);
		$this->assertSame($signRequest->getUuid(), $data['uuid']);
	}

	#[RunInSeparateProcess]
	public function testSavedElementsAskToCreateAccount(): void {
		$this->allowAccountCreation();
		[, $signRequest] = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_CREATE_ACCOUNT, $data['action']);
	}

	#[RunInSeparateProcess]
	public function testSavedElementsAskToLogIn(): void {
		$this->allowAccountCreation();
		$this->createAccount('signer', 'password')->setEMailAddress('signer@test.coop');
		[, $signRequest] = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_REDIRECT, $data['action']);
		$this->assertStringContainsString('login', $data['redirect']);
	}

	#[RunInSeparateProcess]
	public function testSavedElementsRejectSignedRequest(): void {
		[, $signRequest] = $this->createEmailSignRequest();
		$signRequest->setStatusEnum(SignRequestStatus::SIGNED);
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame('Document already signed', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testSavedElementsRejectAnotherLoggedInAccount(): void {
		[, $signRequest] = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422, ['Authorization' => 'Basic ' . base64_encode('requester:password')]);

		$this->assertSame('authentication_required', $data['page_state']);
	}

	private function requestSavedElementsError(string $uuid, int $status, array $headers = []): array {
		$this->request->withRequestBody(['token' => '']);
		return $this->requestError('POST', '/api/v1/signature/elements/saved', $status, ['libresign-sign-request-uuid' => $uuid, ...$headers]);
	}

	private function requestError(string $method, string $path, int $status, array $headers = [], array $query = []): array {
		\OCP\Server::get(\OCP\IUserSession::class)->setUser(null);
		$this->request
			->withMethod($method)
			->withRequestHeader(['OCS-APIRequest' => 'true', ...$headers])
			->withPath($path)
			->expectStatus($status);
		if ($query) {
			$this->request->withQuery($query);
		}

		$body = json_decode((string)$this->assertRequest()->getBody(), true, flags: JSON_THROW_ON_ERROR);
		return $body['ocs']['data'];
	}

	private function createRequester(): \OCP\IUser {
		$user = $this->createAccount('requester', 'password', 'testGroup');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		return $user;
	}

	/** @return array{File, SignRequest} */
	private function createEmailSignRequest(): array {
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [['identifyMethods' => [['method' => 'email', 'mandatory' => 0, 'value' => 'signer@test.coop']]]],
			'userManager' => $this->createRequester(),
		]);
		return [$file, $this->getSignersFromFileId($file->getId())[0]];
	}

	private function ageSignRequest(SignRequest $signRequest): void {
		$signRequest->setCreatedAt(new \DateTime('-1 day', new \DateTimeZone('UTC')));
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);
	}

	private function allowAccountCreation(): void {
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'identify_methods', [
			'can_create_account' => true,
			'factors' => [['name' => 'email', 'enabled' => true, 'signatureMethods' => ['clickToSign' => ['enabled' => true]]]],
		]);
	}
}
