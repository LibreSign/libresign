<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class SignatureElementsControllerTest extends ApiTestCase {
	public function setUp(): void {
		parent::setUp();
		\OCP\Server::get(\OC\SystemConfig::class)->setValue('ratelimit.protection.enabled', false);
	}

	public static function invalidUuidProvider(): array {
		return [
			'malformed' => ['invalid'],
			'unknown' => ['11111111-1111-4111-8111-111111111111'],
		];
	}

	#[RunInSeparateProcess]
	#[DataProvider('invalidUuidProvider')]
	public function testUseSavedSignatureElementsRejectInvalidUuid(string $uuid): void {
		$data = $this->requestSavedElementsError($uuid, 404);

		$this->assertSame('Invalid UUID', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testUseSavedSignatureElementsAskToRenewExpiredLink(): void {
		$signRequest = $this->createEmailSignRequest();
		$this->ageSignRequest($signRequest);
		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'renewal_interval', 60);

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_RENEW_EMAIL, $data['action']);
		$this->assertSame($signRequest->getUuid(), $data['uuid']);
	}

	#[RunInSeparateProcess]
	public function testUseSavedSignatureElementsAskToCreateAccount(): void {
		$this->allowAccountCreation();
		$signRequest = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_CREATE_ACCOUNT, $data['action']);
	}

	#[RunInSeparateProcess]
	public function testUseSavedSignatureElementsAskToLogIn(): void {
		$this->allowAccountCreation();
		$this->createAccount('signer', 'password')->setEMailAddress('signer@test.coop');
		$signRequest = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame(JSActions::ACTION_REDIRECT, $data['action']);
		$this->assertStringContainsString('login', $data['redirect']);
	}

	#[RunInSeparateProcess]
	public function testUseSavedSignatureElementsRejectSignedRequest(): void {
		$signRequest = $this->createEmailSignRequest();
		$signRequest->setStatusEnum(SignRequestStatus::SIGNED);
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422);

		$this->assertSame('Document already signed', $data['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testUseSavedSignatureElementsRejectAnotherLoggedInAccount(): void {
		$signRequest = $this->createEmailSignRequest();

		$data = $this->requestSavedElementsError($signRequest->getUuid(), 422, ['Authorization' => 'Basic ' . base64_encode('requester:password')]);

		$this->assertSame('authentication_required', $data['page_state']);
	}

	private function requestSavedElementsError(string $uuid, int $status, array $headers = []): array {
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'OCS-APIRequest' => 'true',
				'Content-Type' => 'application/json',
				'libresign-sign-request-uuid' => $uuid,
				...$headers,
			])
			->withRequestBody(['token' => ''])
			->withPath('/api/v1/signature/elements/saved')
			->expectStatus($status);

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);
		return $body['ocs']['data'];
	}

	private function createEmailSignRequest(): SignRequest {
		$user = $this->createAccount('requester', 'password', 'testGroup');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [['identifyMethods' => [['method' => 'email', 'mandatory' => 0, 'value' => 'signer@test.coop']]]],
			'userManager' => $user,
		]);
		return $this->getSignersFromFileId($file->getId())[0];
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
