<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use ByJG\ApiTools\Base\Schema;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * @internal
 * @group DB
 */
final class FileControllerTest extends ApiTestCase {

	/**
	 * @runInSeparateProcess
	 */
	public function testValidateUsignUuidWithInvalidData():void {
		$this->getMockAppConfig();
		$this->request
			->withPath('/api/v1/file/validate/uuid/invalid')
			->assertResponseCode(404);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('Invalid data to validate file', $body['ocs']['data']['errors'][0]['message']);
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testValidateUsignFileIdWithInvalidDataWithoutAuthentication():void {
		$this->request
			->withPath('/api/v1/file/validate/file_id/171')
			->assertResponseCode(403);

		$this->assertRequest();
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testValidateUsignFileIdWithInvalidDataAsAuthenticatedUser():void {
		$this->createAccount('username', 'password');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/validate/file_id/171')
			->assertResponseCode(404);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame(JSActions::ACTION_DO_NOTHING, $body['ocs']['data']['action']);
		$this->assertSame([], $body['ocs']['data']['errors']);
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testValidateWithSuccessUsingUnloggedUser():void {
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

		$this->request
			->withPath('/api/v1/file/validate/uuid/' . $file->getUuid());

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertFalse($body['ocs']['data']['signers'][0]['me'], "It's me");
		// When there's no user and signer is not identified, settings is returned with default values
		$this->assertFalse($body['ocs']['data']['settings']['canRequestSign'], 'Can permission to request sign');
		$this->assertFalse($body['ocs']['data']['settings']['canSign'], 'Can permission to sign');
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testValidateWithSuccessUsingSigner():void {
		$user = $this->createAccount('username', 'password');
		$user->setEMailAddress('person@test.coop');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueArray(Application::APP_ID, 'identify_methods', [
			[
				'name' => 'email',
				'enabled' => 1,
			],
		]);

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

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/validate/uuid/' . $file->getUuid());

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertTrue($body['ocs']['data']['signers'][0]['me'], "It's me");
		$this->assertFalse($body['ocs']['data']['settings']['canRequestSign'], 'Can permission to request sign');
		$this->assertTrue($body['ocs']['data']['settings']['canSign'], 'Can permission to sign');
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testControllerListWithEmptyData():void {
		$this->createAccount('username', 'password');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/list');

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(0, $body['ocs']['data']['data']);
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testSendNewFile():void {
		$this->createAccount('allowrequestsign', 'password');
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'groups_request_sign', ['admin','testGroup']);
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withPath('/api/v1/file')
			->withMethod('POST')
			->withRequestBody([
				'name' => 'test',
				'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			]);

		$this->assertRequest();
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testAddFileToEnvelopeRejectsDifferentOwnerAndMatchesOpenApiContract(): void {
		$owner = $this->createAccount('envelope-owner', 'password');
		$this->createAccount('other-requester', 'password');
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'groups_request_sign', ['admin', 'testGroup']);

		/** @var EnvelopeService $envelopeService */
		$envelopeService = \OCP\Server::get(EnvelopeService::class);
		$envelope = $envelopeService->createEnvelope('Owner Envelope', $owner->getUID(), 2);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('other-requester:password'),
			])
			->withPath('/api/v1/file/' . $envelope->getUuid() . '/add-file')
			->withMethod('POST')
			->assertResponseCode(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('You do not have permission for this action.', $body['ocs']['data']['message']);
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testGetThumbnailByNonSigner(): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$this->createAccount('nonsigner', 'password');
		$this->getMockAppConfig();

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test.pdf',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('nonsigner:password'),
			])
			->withPath('/api/v1/file/thumbnail/file_id/' . $file->getId())
			->assertResponseCode(403);

		$this->assertRequest();
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testGetThumbnailByNodeIdForNonSigner(): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$this->createAccount('nonsigner', 'password');
		$this->getMockAppConfig();

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test.pdf',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('nonsigner:password'),
			])
			->withPath('/api/v1/file/thumbnail/' . $file->getNodeId())
			->assertResponseCode(403);

		$this->assertRequest();
	}

	#[DataProvider('requestersWithoutAccessToTheFile')]
	#[RunInSeparateProcess]
	public function testValidateByUuidIgnoresAnIdentifierSentInTheQuery(string $uuid, array $headers): void {
		$owner = $this->createAccount('username', 'password');
		$this->createAccount('stranger', 'password');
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
			'userManager' => $owner,
		]);

		// The contract does not have this parameter, and the client of the tests refuses to send it.
		$data = $this->removeBasePath(json_decode(file_get_contents('openapi-full.json'), true));
		$data['servers'][] = ['url' => '/ocs/v2.php/ocsapp/apps/libresign'];
		$data['paths']['/api/{apiVersion}/file/validate/uuid/{uuid}']['get']['parameters'][] = [
			'name' => 'fileId',
			'in' => 'query',
			'schema' => ['type' => 'integer'],
		];
		$this->setSchema(Schema::getInstance($data));

		$this->request
			->withRequestHeader($headers)
			->withPath('/api/v1/file/validate/uuid/' . $uuid)
			->withQuery(['fileId' => $file->getId()])
			->assertResponseCode(404);

		$this->assertRequest();
	}

	public static function requestersWithoutAccessToTheFile(): array {
		$stranger = ['Authorization' => 'Basic ' . base64_encode('stranger:password')];
		return [
			'anonymous, value that PHP takes as empty' => ['0', []],
			'anonymous, unknown value' => ['invalid', []],
			'user without access, value that PHP takes as empty' => ['0', $stranger],
			'user without access, unknown value' => ['invalid', $stranger],
		];
	}
}
