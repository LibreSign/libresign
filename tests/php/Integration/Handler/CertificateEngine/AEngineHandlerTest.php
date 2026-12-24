<?php

declare(strict_types=1);

namespace OCA\Libresign\Tests\Integration\Handler\CertificateEngine;

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\CrlValidationStatus;
use OCA\Libresign\Handler\CertificateEngine\OpenSslHandler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\CertificatePolicyService;
use OCA\Libresign\Service\Crl\CrlRevocationChecker;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\ITempManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * @group DB
 */
final class AEngineHandlerTest extends \OCA\Libresign\Tests\Integration\AppDataTestCase {
	private IConfig $config;
	private IAppConfig $appConfig;
	private IAppDataFactory $appDataFactory;
	private IDateTimeFormatter $dateTimeFormatter;
	private ITempManager $tempManager;
	private CertificatePolicyService $certificatePolicyService;
	private IURLGenerator $urlGenerator;
	private CaIdentifierService $caIdentifierService;
	private LoggerInterface $logger;
	private SubjectAlternativeNameService $subjectAlternativeNameService;
	private CrlRevocationChecker&MockObject $crlRevocationChecker;
	private PolicyService&MockObject $policyService;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->config = \OCP\Server::get(IConfig::class);
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->appDataFactory = \OCP\Server::get(IAppDataFactory::class);
		$this->dateTimeFormatter = \OCP\Server::get(IDateTimeFormatter::class);
		$this->tempManager = \OCP\Server::get(ITempManager::class);
		$mockCertificatePolicy = $this->createMock(CertificatePolicyService::class);
		$mockCertificatePolicy->method('getOid')->willReturn('');
		$mockCertificatePolicy->method('getCps')->willReturn('');
		$this->certificatePolicyService = $mockCertificatePolicy;
		$this->urlGenerator = \OCP\Server::get(IURLGenerator::class);
		$this->caIdentifierService = \OCP\Server::get(CaIdentifierService::class);
		$this->logger = \OCP\Server::get(LoggerInterface::class);
		$this->subjectAlternativeNameService = \OCP\Server::get(SubjectAlternativeNameService::class);
		$this->crlRevocationChecker = $this->createMock(CrlRevocationChecker::class);
		$this->crlRevocationChecker->method('validate')->willReturn(['status' => CrlValidationStatus::VALID]);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService->method('saveSystem')->willReturn(new ResolvedPolicy());
	}

	private function getInstance(): OpenSslHandler {
		return new OpenSslHandler(
			$this->config,
			$this->appConfig,
			$this->appDataFactory,
			$this->dateTimeFormatter,
			$this->tempManager,
			$this->certificatePolicyService,
			$this->urlGenerator,
			\OCP\Server::get(\OCA\Libresign\Service\SerialNumberService::class),
			$this->caIdentifierService,
			$this->policyService,
			$this->logger,
			\OCP\Server::get(\OCA\Libresign\Db\CrlMapper::class),
			$this->subjectAlternativeNameService,
			$this->crlRevocationChecker,
		);
	}

	private function requireLegacyProvider(): void {
		$provider = new \OCA\Libresign\Vendor\Symfony\Component\Process\Process(['openssl', 'list', '-providers', '-provider', 'legacy']);
		if ($provider->run() !== 0) {
			$this->markTestSkipped('The OpenSSL CLI legacy provider is required to generate this fixture.');
		}
	}

	/** @return array{rootCertificate: string, leafCertificate: string, leafPrivateKey: string, pfx: string, password: string} */
	private function legacyPkcs12Fixture(?string $password = null): array {
		$this->requireLegacyProvider();
		$password ??= ' synthetic-pfx $\'" password ';
		$fixture = (new \OCA\Libresign\Tests\Mock\CertificateChainFixture($this->tempManager))->create('Synthetic PKCS12 signer');
		$authorityFile = $this->tempManager->getTemporaryFile('.pem');
		$this->assertNotFalse($authorityFile);
		try {
			file_put_contents($authorityFile, $fixture['rootCertificate']);
			$export = new \OCA\Libresign\Vendor\Symfony\Component\Process\Process([
				'openssl', 'pkcs12', '-export', '-legacy', '-certpbe', 'PBE-SHA1-RC2-40',
				'-certfile', $authorityFile, '-passout', 'pass:' . $password,
			]);
			$export->setInput($fixture['leafPrivateKey'] . $fixture['leafCertificate']);
			$export->mustRun();
		} finally {
			unlink($authorityFile);
		}
		$legacyPfx = $export->getOutput();
		if (openssl_pkcs12_read($legacyPfx, $unused, $password)) {
			$this->markTestSkipped('The current PHP OpenSSL configuration already reads this legacy fixture.');
		}
		while (openssl_error_string() !== false) {
		}
		return $fixture + ['pfx' => $legacyPfx, 'password' => $password];
	}

	public function testReadsLegacyPkcs12WithStaleOpenSslErrors(): void {
		$fixture = $this->legacyPkcs12Fixture();
		$password = $fixture['password'];
		$legacyPfx = $fixture['pfx'];
		$this->assertTrue(openssl_pkcs12_export($fixture['leafCertificate'], $modernPfx, $fixture['leafPrivateKey'], $password));
		$this->assertFalse(openssl_pkcs12_read($modernPfx, $unused, 'incorrect'));

		$repacked = null;
		$metadata = $this->getInstance()->readCertificate($legacyPfx, $password, $repacked);
		$this->assertSame('Synthetic PKCS12 signer', $metadata['subject']['CN']);
		$this->assertIsString($repacked);
		$this->assertNotSame($legacyPfx, $repacked);
		$this->assertTrue(openssl_pkcs12_read($repacked, $contents, $password));
		$this->assertSame($fixture['leafCertificate'], $contents['cert']);
		$this->assertSame([$fixture['rootCertificate']], $contents['extracerts']);

	}

	#[DataProvider('provideCredentialOwners')]
	public function testCredentialOwnerRetainsUsableNormalizedContainer(string $class): void {
		$fixture = $this->legacyPkcs12Fixture();
		$factory = $this->createMock(\OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory::class);
		$factory->method('getEngine')->willReturn($this->getInstance());
		/** @var \OCA\Libresign\Handler\SignEngine\SignEngineHandler $owner */
		$owner = clone \OCP\Server::get($class);
		(new \ReflectionProperty($owner, 'certificateEngineFactory'))->setValue($owner, $factory);
		$owner->setCertificate($fixture['pfx'])->setPassword($fixture['password']);
		$metadata = $owner->readCertificate();
		$this->assertSame('Synthetic PKCS12 signer', $metadata['subject']['CN']);
		$this->assertNotSame($fixture['pfx'], $owner->getCertificate());
		$this->assertSame($fixture['password'], $owner->getPassword());
		$this->assertTrue(openssl_pkcs12_read($owner->getCertificate(), $contents, $fixture['password']));
		$this->assertSame($fixture['leafCertificate'], $contents['cert']);
		$this->assertSame([$fixture['rootCertificate']], $contents['extracerts']);
	}

	public static function provideCredentialOwners(): array {
		return [
			'wrapper' => [\OCA\Libresign\Handler\SignEngine\Pkcs12Handler::class],
			'native' => [\OCA\Libresign\Handler\SignEngine\PhpNativeHandler::class],
			'Java' => [\OCA\Libresign\Handler\SignEngine\JSignPdf\JSignPdfHandler::class],
		];
	}

	#[DataProvider('provideWrongPasswordContainers')]
	public function testWrongPasswordDoesNotReplaceCertificate(bool $legacy): void {
		$fixture = $this->legacyPkcs12Fixture();
		$certificate = $fixture['pfx'];
		if (!$legacy) {
			$this->assertTrue(openssl_pkcs12_export($fixture['leafCertificate'], $certificate, $fixture['leafPrivateKey'], $fixture['password']));
		}
		$original = $certificate;
		try {
			$this->getInstance()->opensslPkcs12Read($certificate, 'incorrect');
			$this->fail('An incorrect password must be rejected.');
		} catch (\OCA\Libresign\Exception\InvalidPasswordException) {
			$this->assertSame($original, $certificate);
		}
	}

	public static function provideWrongPasswordContainers(): array {
		return ['legacy' => [true], 'modern' => [false]];
	}

	public function testLegacyPasswordPreservesEmbeddedCarriageReturn(): void {
		$fixture = $this->legacyPkcs12Fixture("winter\rsun");
		$certificate = $fixture['pfx'];
		$result = $this->getInstance()->opensslPkcs12Read($certificate, $fixture['password']);
		$this->assertSame($fixture['leafCertificate'], $result['cert']);
		$this->assertTrue(openssl_pkcs12_read($certificate, $normalized, $fixture['password']));
	}

	public function testWrongPasswordForEncryptedContainerWithoutMac(): void {
		$fixture = (new \OCA\Libresign\Tests\Mock\CertificateChainFixture($this->tempManager))->create('Synthetic PKCS12 signer');
		$export = new \OCA\Libresign\Vendor\Symfony\Component\Process\Process([
			'openssl', 'pkcs12', '-export', '-nomac', '-passout', 'pass:',
		]);
		$export->setInput($fixture['leafPrivateKey'] . $fixture['leafCertificate']);
		$attempts = 0;
		do {
			$this->assertLessThan(10, $attempts++, 'Could not create a container that rejects the wrong password.');
			$export->mustRun();
			$certificate = $export->getOutput();
		} while ($this->wrongPasswordYieldsValidPadding($certificate, 'incorrect'));
		$this->assertTrue(openssl_pkcs12_read($certificate, $contents, ''));
		$this->expectException(\OCA\Libresign\Exception\InvalidPasswordException::class);
		$this->getInstance()->opensslPkcs12Read($certificate, 'incorrect');
	}

	/**
	 * Without a MAC, about 1 in 256 random salts makes the wrong password decrypt to
	 * valid padding. OpenSSL then reports a parsing error instead of a decryption
	 * error, which cannot be told apart from a malformed container.
	 */
	private function wrongPasswordYieldsValidPadding(string $certificate, string $password): bool {
		while (openssl_error_string() !== false) {
		}
		$this->assertFalse(openssl_pkcs12_read($certificate, $contents, $password));
		$yieldsValidPadding = false;
		while (($error = openssl_error_string()) !== false) {
			$yieldsValidPadding = $yieldsValidPadding || str_contains($error, 'asn1 encoding routines');
		}
		return $yieldsValidPadding;
	}

	public function testModernContainerRemainsByteIdentical(): void {
		$fixture = (new \OCA\Libresign\Tests\Mock\CertificateChainFixture($this->tempManager))->create('Synthetic PKCS12 signer');
		$password = " modern\npassword ";
		$this->assertTrue(openssl_pkcs12_export($fixture['leafCertificate'], $certificate, $fixture['leafPrivateKey'], $password, ['extracerts' => [$fixture['rootCertificate']]]));
		$normalized = null;
		$metadata = $this->getInstance()->readCertificate($certificate, $password, $normalized);
		$this->assertSame('Synthetic PKCS12 signer', $metadata['subject']['CN']);
		$this->assertSame($certificate, $normalized);
	}

	public function testMalformedContainerDoesNotReplaceCertificate(): void {
		$certificate = 'not a PKCS12 container';
		$normalized = 'unchanged';
		try {
			$this->getInstance()->readCertificate($certificate, 'known-password', $normalized);
			$this->fail('Malformed certificate data must be rejected.');
		} catch (\OCA\Libresign\Exception\LibresignException) {
			$this->assertSame('unchanged', $normalized);
		}
	}

	public function testLegacyConversionPreservesIntermediateAndRoot(): void {
		$this->requireLegacyProvider();
		$configFile = $this->tempManager->getTemporaryFile('.cnf');
		$this->assertNotFalse($configFile);
		file_put_contents($configFile, "[req]\ndistinguished_name=dn\n[dn]\n[v3_ca]\nbasicConstraints=critical,CA:true\nkeyUsage=keyCertSign,cRLSign\n[v3_leaf]\nbasicConstraints=CA:false\nkeyUsage=digitalSignature\n");
		$chain = [];
		$issuerCertificate = null;
		$issuerKey = null;
		foreach (['Synthetic root', 'Synthetic intermediate', 'Synthetic leaf'] as $index => $name) {
			$key = openssl_pkey_new(['private_key_bits' => 2048]);
			$this->assertNotFalse($key);
			$options = ['config' => $configFile, 'digest_alg' => 'sha256'];
			$request = openssl_csr_new(['commonName' => $name], $key, $options);
			$this->assertNotFalse($request);
			$certificate = openssl_csr_sign($request, $issuerCertificate, $issuerKey ?? $key, 1, $options + ['x509_extensions' => $index === 2 ? 'v3_leaf' : 'v3_ca']);
			$this->assertNotFalse($certificate);
			$this->assertTrue(openssl_x509_export($certificate, $pem));
			$chain[] = $pem;
			$issuerCertificate = $certificate;
			$issuerKey = $key;
		}
		$this->assertTrue(openssl_pkey_export($key, $privateKey));
		$chainFile = $this->tempManager->getTemporaryFile('.pem');
		$this->assertNotFalse($chainFile);
		try {
			file_put_contents($chainFile, $chain[1] . $chain[0]);
			$export = new \OCA\Libresign\Vendor\Symfony\Component\Process\Process([
				'openssl', 'pkcs12', '-export', '-legacy', '-certpbe', 'PBE-SHA1-RC2-40',
				'-certfile', $chainFile, '-passout', 'pass:synthetic-chain-password',
			]);
			$export->setInput($privateKey . $chain[2]);
			$export->mustRun();
		} finally {
			unlink($chainFile);
			unlink($configFile);
		}
		$normalized = null;
		$metadata = $this->getInstance()->readCertificate($export->getOutput(), 'synthetic-chain-password', $normalized);
		$this->assertIsString($normalized);
		$this->assertTrue(openssl_pkcs12_read($normalized, $contents, 'synthetic-chain-password'));
		$this->assertSame($chain[2], $contents['cert']);
		$this->assertTrue(openssl_pkcs12_export($chain[2], $modern, $key, 'synthetic-chain-password', ['extracerts' => [$chain[1], $chain[0]]]));
		$this->assertTrue(openssl_pkcs12_read($modern, $modernContents, 'synthetic-chain-password'));
		$this->assertSame($modernContents['extracerts'], $contents['extracerts']);
		$this->assertEqualsCanonicalizing([$chain[1], $chain[0]], $contents['extracerts']);
		$this->assertSame(['Synthetic intermediate', 'Synthetic root'], array_column(array_column($metadata['extracerts'], 'subject'), 'CN'));
	}

	public function testLegacyImportDoesNotUseTheOpenSslCli(): void {
		$fixture = $this->legacyPkcs12Fixture();
		$binDirectory = $this->tempManager->getTemporaryFolder();
		$this->assertNotFalse($binDirectory);
		$openssl = $binDirectory . '/openssl';
		file_put_contents($openssl, "#!/bin/sh\nexit 1\n");
		chmod($openssl, 0700);
		$originalTempManager = $this->tempManager;
		$originalPath = getenv('PATH');
		$originalEnv = $_ENV;
		$originalServer = $_SERVER;
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->expects($this->never())->method('getTemporaryFile');
		try {
			// A broken OpenSSL CLI on the PATH must not matter.
			putenv('PATH=' . $binDirectory);
			$_ENV['PATH'] = $binDirectory;
			$_SERVER['PATH'] = $binDirectory;
			$certificate = $fixture['pfx'];
			$result = $this->getInstance()->opensslPkcs12Read($certificate, $fixture['password']);
			$this->assertSame($fixture['leafCertificate'], $result['cert']);
			$this->assertNotSame($fixture['pfx'], $certificate);
			$this->assertTrue(openssl_pkcs12_read($certificate, $contents, $fixture['password']));
		} finally {
			putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
			$_ENV = $originalEnv;
			$_SERVER = $originalServer;
			$this->tempManager = $originalTempManager;
			unlink($openssl);
			rmdir($binDirectory);
		}
	}

	public function testUnsupportedLegacyPasswordAsksForReexport(): void {
		// The pure-PHP legacy reader supports ASCII passwords of up to 31 bytes.
		$fixture = $this->legacyPkcs12Fixture(str_repeat('a', 40));
		$certificate = $fixture['pfx'];
		try {
			$this->getInstance()->opensslPkcs12Read($certificate, $fixture['password']);
			$this->fail('An unsupported legacy archive must be rejected.');
		} catch (\OCA\Libresign\Exception\InvalidPasswordException) {
			$this->fail('A correct password must not be reported as wrong.');
		} catch (\OCA\Libresign\Exception\LibresignException $e) {
			$this->assertStringContainsString('modern encryption', $e->getMessage());
			$this->assertSame($fixture['pfx'], $certificate);
		}
	}

	public function testLegacyPasswordUpdateStillRequiresCurrentPassword(): void {
		$fixture = $this->legacyPkcs12Fixture();
		$updated = $this->getInstance()->updatePassword($fixture['pfx'], $fixture['password'], 'new-synthetic-password');
		$this->assertTrue(openssl_pkcs12_read($updated, $contents, 'new-synthetic-password'));
		$this->assertSame($fixture['leafCertificate'], $contents['cert']);
		$this->assertFalse(openssl_pkcs12_read($updated, $unused, $fixture['password']));
	}

	#[DataProvider('dataProviderEngines')]
	public function testSetEngineSavesCertificateEngineConfig(string $engine): void {
		$instance = $this->getInstance();

		$instance->setEngine($engine);

		$savedEngine = $this->appConfig->getValueString(Application::APP_ID, 'certificate_engine');
		$this->assertEquals($engine, $savedEngine);
	}

	#[DataProvider('dataProviderEngines')]
	public function testSetEngineUpdatesInternalProperty(string $engine): void {
		$instance = $this->getInstance();

		$instance->setEngine($engine);

		$this->assertEquals($engine, $instance->getEngine());
	}

	#[DataProvider('dataProviderIdentifyMethodsNoneEngine')]
	public function testSetEngineConfiguresIdentifyMethodsForNoneEngine(
		string $fromEngine,
		?array $initialIdentifyMethods,
		string $description,
	): void {
		$instance = $this->getInstance();

		if ($fromEngine !== '') {
			$this->appConfig->setValueString(Application::APP_ID, 'certificate_engine', $fromEngine);
		}
		if ($initialIdentifyMethods !== null) {
			$this->appConfig->setValueArray(Application::APP_ID, 'identify_methods', $initialIdentifyMethods);
		}

		$this->policyService->expects($this->once())
			->method('saveSystem')
			->with(IdentifyMethodsPolicy::KEY, [[
				'name' => 'account',
				'enabled' => true,
				'mandatory' => true,
			]])
			->willReturn(new ResolvedPolicy());

		$instance->setEngine('none');

		$this->assertSame('none', $instance->getEngine(), "none engine should be applied: $description");
	}

	#[DataProvider('dataProviderIdentifyMethodsOtherEngines')]
	public function testSetEnginePreservesIdentifyMethodsForOtherEngines(
		string $fromEngine,
		string $toEngine,
		?array $initialIdentifyMethods,
		string $description,
	): void {
		$instance = $this->getInstance();

		if ($fromEngine !== '') {
			$this->appConfig->setValueString(Application::APP_ID, 'certificate_engine', $fromEngine);
		}
		if ($initialIdentifyMethods !== null) {
			$this->appConfig->setValueArray(Application::APP_ID, 'identify_methods', $initialIdentifyMethods);
		} else {
			$this->appConfig->deleteKey(Application::APP_ID, 'identify_methods');
		}

		$this->policyService->expects($this->never())->method('saveSystem');

		$instance->setEngine($toEngine);

		$savedIdentifyMethods = $this->appConfig->getValueArray(Application::APP_ID, 'identify_methods');
		$this->assertEquals(
			$initialIdentifyMethods ?? [],
			$savedIdentifyMethods,
			"identify_methods should not be modified: $description"
		);
	}

	public static function dataProviderEngines(): array {
		return [
			'openssl engine' => ['openssl'],
			'cfssl engine' => ['cfssl'],
			'none engine' => ['none'],
		];
	}

	public static function dataProviderIdentifyMethodsNoneEngine(): array {
		$noneConfig = [[
			'name' => 'account',
			'enabled' => true,
			'mandatory' => true,
			'signatureMethods' => [
				'clickToSign' => ['enabled' => false, 'name' => 'clickToSign'],
				'emailToken' => ['enabled' => false, 'name' => 'emailToken'],
				'password' => ['enabled' => true, 'name' => 'password'],
			],
		]];

		$fullConfig = [
			[
				'name' => 'account',
				'enabled' => true,
				'mandatory' => false,
				'signatureMethods' => [
					'clickToSign' => ['enabled' => true, 'name' => 'clickToSign'],
					'emailToken' => ['enabled' => true, 'name' => 'emailToken'],
					'password' => ['enabled' => true, 'name' => 'password'],
				],
			],
			[
				'name' => 'email',
				'enabled' => true,
				'mandatory' => false,
				'signatureMethods' => [
					'clickToSign' => ['enabled' => true, 'name' => 'clickToSign'],
					'emailToken' => ['enabled' => true, 'name' => 'emailToken'],
					'password' => ['enabled' => true, 'name' => 'password'],
				],
			],
		];

		return [
			'First time setting to none' => ['', null, 'no previous config'],
			'From openssl to none' => ['openssl', $fullConfig, 'with full config'],
			'From cfssl to none' => ['cfssl', $fullConfig, 'with full config'],
			'Keeping none' => ['none', $noneConfig, 'already restricted'],
		];
	}

	public static function dataProviderIdentifyMethodsOtherEngines(): array {
		$noneConfig = [[
			'name' => 'account',
			'enabled' => true,
			'mandatory' => true,
			'signatureMethods' => [
				'clickToSign' => ['enabled' => false, 'name' => 'clickToSign'],
				'emailToken' => ['enabled' => false, 'name' => 'emailToken'],
				'password' => ['enabled' => true, 'name' => 'password'],
			],
		]];

		$fullConfig = [
			[
				'name' => 'account',
				'enabled' => true,
				'mandatory' => false,
				'signatureMethods' => [
					'clickToSign' => ['enabled' => true],
					'emailToken' => ['enabled' => true],
					'password' => ['enabled' => true],
				],
			],
			[
				'name' => 'email',
				'enabled' => true,
				'mandatory' => false,
				'signatureMethods' => [
					'clickToSign' => ['enabled' => true],
					'emailToken' => ['enabled' => true],
					'password' => ['enabled' => true],
				],
			],
		];

		return [
			'From none to openssl' => ['none', 'openssl', $noneConfig, 'should preserve restricted config'],
			'From none to cfssl' => ['none', 'cfssl', $noneConfig, 'should preserve restricted config'],
			'From openssl to cfssl' => ['openssl', 'cfssl', $fullConfig, 'should preserve full config'],
			'From cfssl to openssl' => ['cfssl', 'openssl', $fullConfig, 'should preserve full config'],
			'First time openssl' => ['', 'openssl', null, 'no previous config'],
			'First time cfssl' => ['', 'cfssl', null, 'no previous config'],
		];
	}

	#[DataProvider('dataProviderToArray')]
	public function testToArrayReturnsExpectedStructure(
		bool $isSetupOk,
		array $certificateData,
		array $expectedKeys,
		string $description,
	): void {
		$instance = $this->getInstance();

		foreach ($certificateData as $setter => $value) {
			$method = 'set' . ucfirst((string)$setter);
			if (method_exists($instance, $method)) {
				$instance->$method($value);
			}
		}

		if (!$isSetupOk) {
			$this->appConfig->deleteKey(Application::APP_ID, 'config_path');
		}

		$result = $instance->toArray();

		foreach ($expectedKeys as $key) {
			$this->assertArrayHasKey($key, $result, "toArray() should contain '$key': $description");
		}

		$this->assertIsBool($result['generated'], "generated should be boolean: $description");
	}

	#[DataProvider('dataProviderToArrayConfigPath')]
	public function testToArrayFiltersConfigPathWhenNotGenerated(
		bool $certificateGenerated,
		string $expectedConfigPath,
		string $description,
	): void {
		$instance = $this->getInstance();

		$tempPath = $this->tempManager->getTemporaryFolder('test-config');
		$instance->setConfigPath($tempPath);

		if ($certificateGenerated) {
			file_put_contents($tempPath . DIRECTORY_SEPARATOR . 'ca.pem', 'fake-cert');
			file_put_contents($tempPath . DIRECTORY_SEPARATOR . 'ca-key.pem', 'fake-key');
		}

		$result = $instance->toArray();

		if ($expectedConfigPath === '') {
			$this->assertEmpty($result['configPath'], "configPath should be empty: $description");
		} else {
			$this->assertNotEmpty($result['configPath'], "configPath should not be empty: $description");
		}

		$this->assertEquals($certificateGenerated, $result['generated'], "generated flag: $description");
	}

	#[DataProvider('dataProviderToArrayCaIdFiltering')]
	public function testToArrayFiltersCaIdFromOrganizationalUnitWhenNotGenerated(
		bool $certificateGenerated,
		array $organizationalUnits,
		?string $expectedOuValues,
		string $description,
	): void {
		$instance = $this->getInstance();

		$tempPath = $this->tempManager->getTemporaryFolder('test-config');
		$instance->setConfigPath($tempPath);
		$instance->setOrganizationalUnit($organizationalUnits);
		$instance->setCountry('BR');

		if ($certificateGenerated) {
			file_put_contents($tempPath . DIRECTORY_SEPARATOR . 'ca.pem', 'fake-cert');
			file_put_contents($tempPath . DIRECTORY_SEPARATOR . 'ca-key.pem', 'fake-key');
		}

		$result = $instance->toArray();

		$ouFound = null;
		$ouPresent = false;
		foreach ($result['rootCert']['names'] as $name) {
			if ($name['id'] === 'OU') {
				$ouPresent = true;
				$ouFound = $name['value'];
				break;
			}
		}

		if (!empty($expectedOuValues)) {
			$this->assertTrue($ouPresent, "OU should be present in names array: $description");
			$this->assertEquals(
				$expectedOuValues,
				$ouFound,
				"OrganizationalUnit filtering: $description"
			);
		} else {
			$this->assertFalse($ouPresent, "OU should not be present when filtered to empty: $description");
		}
	}

	public static function dataProviderToArray(): array {
		return [
			'Basic structure with minimal data' => [
				false,
				['commonName' => 'Test CA'],
				['configPath', 'generated', 'rootCert', 'policySection'],
				'minimal certificate data',
			],
			'Complete certificate data' => [
				false,
				[
					'commonName' => 'LibreSign CA',
					'country' => 'BR',
					'state' => 'Santa Catarina',
					'locality' => 'Florianópolis',
					'organization' => 'LibreCode',
					'organizationalUnit' => ['Engineering', 'Security'],
				],
				['configPath', 'generated', 'rootCert', 'policySection'],
				'full certificate data',
			],
		];
	}

	public static function dataProviderToArrayConfigPath(): array {
		return [
			'Certificate not generated' => [
				false,
				'',
				'configPath should be empty when certificate not generated',
			],
			'Certificate generated' => [
				true,
				'/path/to/config',
				'configPath should be set when certificate is generated',
			],
		];
	}

	public static function dataProviderToArrayCaIdFiltering(): array {
		return [
			'OU without CA ID - not generated' => [
				false,
				['Engineering', 'Security'],
				'Engineering, Security',
				'normal OU values should pass through when not generated',
			],
			'OU without CA ID - generated' => [
				true,
				['Engineering', 'Security'],
				'Engineering, Security',
				'normal OU values should pass through when generated',
			],
			'OU with CA ID - not generated (filtered)' => [
				false,
				['libresign-ca-id:abc123_g:1_e:openssl', 'Engineering', 'Security'],
				'Engineering, Security',
				'CA ID should be filtered when certificate not generated',
			],
			'OU with CA ID - generated (kept)' => [
				true,
				['libresign-ca-id:abc123_g:1_e:openssl', 'Engineering', 'Security'],
				'libresign-ca-id:abc123_g:1_e:openssl, Engineering, Security',
				'CA ID should be kept when certificate is generated',
			],
			'OU with only CA ID - not generated' => [
				false,
				['libresign-ca-id:abc123_g:1_e:openssl'],
				null,
				'OU should be empty when only CA ID and not generated',
			],
			'OU with only CA ID - generated' => [
				true,
				['libresign-ca-id:abc123_g:1_e:openssl'],
				'libresign-ca-id:abc123_g:1_e:openssl',
				'OU with only CA ID should be kept when generated',
			],
		];
	}
}
