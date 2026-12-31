<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureExtractor;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\LoggerInterface;

#[Group('DB')]
final class AccountControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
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
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertEquals('Invalid UUID', $body['ocs']['data']['message']);
	}

	private function createSignRequestToEmail(string $email, ?string $code = null, bool $canCreateAccount = true): SignRequest {
		$this->markUserExists($email);
		$this->mockConfig(['libresign' => ['identify_methods' => [
			'can_create_account' => $canCreateAccount,
			'factors' => [[
				'name' => 'email',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => ['emailToken' => ['enabled' => true]],
			]],
		]]]);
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

	#[RunInSeparateProcess]
	#[DataProvider('attemptsToCreateAccountWithoutProvingTheEmail')]
	public function testAccountIsNotCreatedWithoutTheCodeSentToTheEmail(?string $codeSent, array $body): void {
		$signRequest = $this->createSignRequestToEmail('signer@test.coop', $codeSent);

		$this->request
			->withMethod('POST')
			->withRequestHeader(['Content-Type' => 'application/json'])
			->withRequestBody(['email' => 'signer@test.coop', 'password' => 'secret'] + $body)
			->withPath('/api/v1/account/create/' . $signRequest->getUuid())
			->expectStatus(422);
		$this->assertRequest();

		$this->assertFalse(Server::get(IUserManager::class)->userExists('signer@test.coop'));
		$this->assertSame('email', $this->getIdentifyMethod($signRequest)->getIdentifierKey());
	}

	#[RunInSeparateProcess]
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

	#[RunInSeparateProcess]
	#[DataProvider('requestsOfCodeToCreateAccount')]
	public function testCodeToCreateAccountIsOnlySentWhenAccountsCanBeCreated(bool $canCreateAccount, int $status): void {
		$signRequest = $this->createSignRequestToEmail('signer@test.coop', canCreateAccount: $canCreateAccount);

		$this->request
			->withMethod('POST')
			->withPath('/api/v1/account/create/' . $signRequest->getUuid() . '/code')
			->expectStatus($status);
		$this->assertRequest();

		$this->assertSame($canCreateAccount, !empty($this->getIdentifyMethod($signRequest)->getCode()));
	}

	#[RunInSeparateProcess]
	public function testMeWithoutAuthenticatedUser():void {
		$this->request
			->withPath('/api/v1/account/me')
			->expectStatus(404);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testMeWithAuthenticatedUser():void {
		$this->createAccount('username', 'password');
		$this->request
			->withPath('/api/v1/account/me')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			]);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testSignatureGenerateRecreatesMissingUserFilesDirectory(): void {
		$user = $this->createAccount('folderserviceapiuser', 'password');
		$userFilesDirectory = $user->getHome() . '/files';
		$this->removeDirectory($userFilesDirectory);
		$this->overwriteService(Pkcs12Handler::class, $this->getPkcs12HandlerWithStubbedGeneration());

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('folderserviceapiuser:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'signPassword' => 'secretToSign',
			])
			->withPath('/api/v1/account/signature')
			->expectStatus(200);

		$body = json_decode($this->assertRequest()->getBody()->getContents());
		self::assertEquals(new \stdClass(), $body->ocs->data);
		self::assertFileExists($userFilesDirectory . '/LibreSign/signature.pfx');
	}

	private function getPkcs12HandlerWithStubbedGeneration(): Pkcs12Handler {
		$handler = $this->getMockBuilder(Pkcs12Handler::class)
			->setConstructorArgs([
				\OCP\Server::get(FolderService::class),
				\OCP\Server::get(IAppConfig::class),
				\OCP\Server::get(CertificateEngineFactory::class),
				\OCP\Server::get(IL10NFactory::class)->get('libresign'),
				\OCP\Server::get(LoggerInterface::class),
				\OCP\Server::get(CaIdentifierService::class),
				\OCP\Server::get(DocMdpHandler::class),
				\OCP\Server::get(CrlService::class),
				\OCP\Server::get(PdfSignatureValidationService::class),
				\OCP\Server::get(PdfSignatureExtractor::class),
			])
			->onlyMethods(['generateCertificate'])
			->getMock();

		$handler->method('generateCertificate')->willReturn('test pfx content');
		return $handler;
	}

	private function removeDirectory(string $path): void {
		if (!is_dir($path)) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
				continue;
			}

			@unlink($item->getPathname());
		}

		@rmdir($path);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testReadPfxDataReturnsTheCertificate(): void {
		$data = $this->readPfxData($this->createPfx(['CN' => 'Signer', 'O' => 'LibreCode']));

		$this->assertSame('Signer', $data->subject->CN);
		$this->assertSame('LibreCode', $data->issuer->O);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testReadPfxDataSendsEmptyNamesAndExtensionsAsObjects(): void {
		$data = $this->readPfxData($this->createPfx([]));

		foreach ([$data, $data->extracerts[0]] as $certificate) {
			$this->assertEquals(new \stdClass(), $certificate->subject);
			$this->assertEquals(new \stdClass(), $certificate->issuer);
			$this->assertEquals(new \stdClass(), $certificate->extensions);
		}
	}

	private function readPfxData(string $pfx): \stdClass {
		$this->createAccount('pfxowner', 'password');
		\OCP\Server::get(Pkcs12Handler::class)->savePfx('pfxowner', $pfx);
		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('pfxowner:password'),
				'Content-Type' => 'application/json',
			])
			->withPath('/api/v1/account/pfx/read')
			->withRequestBody(['password' => 'pfx-password'])
			->expectStatus(202);

		return json_decode($this->assertRequest()->getBody()->getContents())->ocs->data;
	}

	/**
	 * The OpenSSL configuration has no defaults, so the certificate only has the given subject.
	 *
	 * @param array<string, string> $subject
	 */
	private function createPfx(array $subject): string {
		$config = tempnam(sys_get_temp_dir(), 'openssl');
		file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[no_extensions]\n");
		$options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'no_extensions'];
		$privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
		$csr = openssl_csr_new($subject, $privateKey, $options);
		$certificate = openssl_csr_sign($csr, null, $privateKey, 1, $options);
		unlink($config);
		openssl_pkcs12_export($certificate, $pfx, $privateKey, 'pfx-password', ['extracerts' => [$certificate]]);
		return $pfx;
	}
}
