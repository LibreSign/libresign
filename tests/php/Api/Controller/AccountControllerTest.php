<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\IHasher;
use OCP\Server;

/**
 * @group DB
 */
final class AccountControllerTest extends ApiTestCase {
	/**
	 * @runInSeparateProcess
	 */
	public function testAccountCreateWithInvalidUuid():void {
		$this->createAccount('username', 'password');

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'email' => 'testuser01@test.coop',
				'password' => 'secret',
				'signPassword' => 'secretToSign'
			])
			->withPath('/api/v1/account/create/1234564789')
			->assertResponseCode(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertEquals('Invalid UUID', $body['ocs']['data']['message']);
	}

	private function createSignRequestToEmail(string $email, ?string $code = null, bool $canCreateAccount = true): SignRequest {
		$this->markUserExists($email);
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'identify_methods', [[
			'name' => 'email',
			'enabled' => true,
			'can_create_account' => $canCreateAccount,
			'mandatory' => true,
			'signatureMethods' => ['emailToken' => ['enabled' => true]],
		]]);
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode((string)file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'document',
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'signers' => [['identifyMethods' => [['method' => 'email', 'value' => $email, 'mandatory' => 1]]]],
			'userManager' => $this->createAccount('requester', 'password'),
		]);
		$signRequest = Server::get(SignRequestMapper::class)->getByFileId($file->getId())[0];
		if ($code !== null) {
			$identifyMethod = $this->getIdentifyMethod($signRequest);
			$identifyMethod->setCode(Server::get(IHasher::class)->hash($code));
			Server::get(IdentifyMethodMapper::class)->update($identifyMethod);
		}
		return $signRequest;
	}

	private function getIdentifyMethod(SignRequest $signRequest): IdentifyMethod {
		return (new IdentifyMethodMapper(Server::get(IDBConnection::class)))
			->getIdentifyMethodsFromSignRequestId($signRequest->getId())[0];
	}

	public static function attemptsToCreateAccountWithoutProvingTheEmail(): array {
		return [
			'no code requested, none sent' => [null, []],
			'no code requested, one guessed' => [null, ['code' => '123456']],
			'code requested, none sent' => ['123456', []],
			'code requested, empty sent' => ['123456', ['code' => '']],
			'code requested, wrong sent' => ['123456', ['code' => '000000']],
		];
	}

	/**
	 * @runInSeparateProcess
	 * @dataProvider attemptsToCreateAccountWithoutProvingTheEmail
	 */
	public function testAccountIsNotCreatedWithoutTheCodeSentToTheEmail(?string $codeSent, array $body): void {
		$signRequest = $this->createSignRequestToEmail('signer@test.coop', $codeSent);

		$this->request
			->withMethod('POST')
			->withRequestHeader(['Content-Type' => 'application/json'])
			->withRequestBody(['email' => 'signer@test.coop', 'password' => 'secret'] + $body)
			->withPath('/api/v1/account/create/' . $signRequest->getUuid())
			->assertResponseCode(422);
		$this->assertRequest();

		$this->assertFalse(Server::get(IUserManager::class)->userExists('signer@test.coop'));
		$this->assertSame('email', $this->getIdentifyMethod($signRequest)->getIdentifierKey());
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testAccountIsCreatedWithTheCodeSentToTheEmail(): void {
		$signRequest = $this->createSignRequestToEmail('signer@test.coop', '123456');

		$this->request
			->withMethod('POST')
			->withRequestHeader(['Content-Type' => 'application/json'])
			->withRequestBody(['email' => 'signer@test.coop', 'password' => 'secret', 'code' => '123456'])
			->withPath('/api/v1/account/create/' . $signRequest->getUuid());
		$this->assertRequest();

		$this->assertTrue(Server::get(IUserManager::class)->userExists('signer@test.coop'));
		$identifyMethod = $this->getIdentifyMethod($signRequest);
		$this->assertSame('account', $identifyMethod->getIdentifierKey());
		$this->assertSame('signer@test.coop', $identifyMethod->getIdentifierValue());
		$this->assertEmpty($identifyMethod->getCode(), 'The same code must not be accepted again');
	}

	public static function requestsOfCodeToCreateAccount(): array {
		return [
			'creation of accounts allowed' => [true, 200],
			'creation of accounts not allowed' => [false, 422],
		];
	}

	/**
	 * @runInSeparateProcess
	 * @dataProvider requestsOfCodeToCreateAccount
	 */
	public function testCodeToCreateAccountIsOnlySentWhenAccountsCanBeCreated(bool $canCreateAccount, int $status): void {
		$signRequest = $this->createSignRequestToEmail('signer@test.coop', canCreateAccount: $canCreateAccount);

		$this->request
			->withMethod('POST')
			->withPath('/api/v1/account/create/' . $signRequest->getUuid() . '/code')
			->assertResponseCode($status);
		$this->assertRequest();

		$this->assertSame($canCreateAccount, !empty($this->getIdentifyMethod($signRequest)->getCode()));
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testMeWithoutAuthenticatedUser():void {
		$this->request
			->withPath('/api/v1/account/me')
			->assertResponseCode(404);

		$this->assertRequest();
	}

	/**
	 * @runInSeparateProcess
	 */
	public function testMeWithAuthenticatedUser():void {
		$this->createAccount('username', 'password');
		$this->request
			->withPath('/api/v1/account/me')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			]);

		$this->assertRequest();
	}
}
