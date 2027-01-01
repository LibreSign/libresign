<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\CertificateEngine;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\CrlMapper;
use OCA\Libresign\Enum\CertificateType;
use OCA\Libresign\Exception\EmptyCertificateException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CfsslServerHandler;
use OCA\Libresign\Helper\ConfigureCheckHelper;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\CertificatePolicyService;
use OCA\Libresign\Service\Crl\CrlRevocationChecker;
use OCA\Libresign\Service\Install\InstallService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Process\ProcessManager;
use OCA\Libresign\Vendor\Symfony\Component\Process\Process;
use OCP\Files\AppData\IAppDataFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\ITempManager;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * @package OCA\Libresign\Handler
 *
 * @method CfsslHandler setClient(Client $client)
 */
class CfsslHandler extends AEngineHandler implements IEngineHandler {
	public const string CFSSL_URI = 'http://127.0.0.1:8888/api/v1/cfssl/';
	private const string PROCESS_SOURCE = 'cfssl';
	private const int STARTUP_POLL_INTERVAL_MICROSECONDS = 250000;
	private const int STARTUP_MAX_POLLS = 40;

	/** @var Client */
	protected $client;
	/** @var string|null */
	protected $cfsslUri;
	private string $binary = '';

	public function __construct(
		protected IConfig $config,
		protected IAppConfig $appConfig,
		protected IAppDataFactory $appDataFactory,
		protected IDateTimeFormatter $dateTimeFormatter,
		protected ITempManager $tempManager,
		protected CfsslServerHandler $cfsslServerHandler,
		protected CertificatePolicyService $certificatePolicyService,
		protected IURLGenerator $urlGenerator,
		protected CaIdentifierService $caIdentifierService,
		protected PolicyService $policyService,
		protected CrlMapper $crlMapper,
		protected LoggerInterface $logger,
		CrlRevocationChecker $crlRevocationChecker,
		private ProcessManager $processManager,
	) {
		parent::__construct(
			$config,
			$appConfig,
			$appDataFactory,
			$dateTimeFormatter,
			$tempManager,
			$certificatePolicyService,
			$urlGenerator,
			$caIdentifierService,
			$policyService,
			$logger,
			$crlRevocationChecker,
		);

		$this->cfsslServerHandler->configCallback(fn (): string => $this->getCurrentConfigPath());
	}

	#[\Override]
	public function generateRootCert(
		string $commonName,
		array $names = [],
	): void {
		if (empty($commonName)) {
			throw new EmptyCertificateException('Common Name (CN) cannot be empty for root certificate');
		}

		$this->cfsslServerHandler->createConfigServer(
			$commonName,
			$names,
			$this->getCaExpiryInDays(),
			$this->getCrlDistributionUrl(),
		);

		$this->gencert();

		$this->stopIfRunning();

		for ($i = 1; $i <= 4; $i++) {
			if ($this->isUp()) {
				break;
			}
			sleep(2);
		}
	}

	#[\Override]
	public function generateCertificate(): string {
		$this->validateRootCertificate();

		$certKeys = $this->newCert();
		$pkcs12 = parent::exportToPkcs12(
			$certKeys['certificate'],
			$certKeys['private_key'],
			[
				'friendly_name' => $this->getFriendlyName(),
				'extracerts' => [
					$certKeys['certificate'],
					$certKeys['certificate_request'],
				],
			],
		);

		$parsed = $this->readCertificate($pkcs12, $this->getPassword());
		$this->persistSerialNumberToCrl($parsed);

		return $pkcs12;
	}

	#[\Override]
	public function isSetupOk(): bool {
		$configPath = $this->getCurrentConfigPath();
		$certificate = file_exists($configPath . DIRECTORY_SEPARATOR . 'ca.pem');
		$privateKey = file_exists($configPath . DIRECTORY_SEPARATOR . 'ca-key.pem');
		$csrServer = file_exists($configPath . DIRECTORY_SEPARATOR . 'csr_server.json');
		$configServer = file_exists($configPath . DIRECTORY_SEPARATOR . 'config_server.json');
		if (!$certificate || !$privateKey || !$csrServer || !$configServer) {
			return false;
		}
		try {
			$this->getClient();
			return true;
		} catch (\Throwable) {
		}
		return false;
	}

	#[\Override]
	protected function getConfigureCheckResourceName(): string {
		return 'cfssl-configure';
	}

	#[\Override]
	protected function getCertificateRegenerationTip(): string {
		return 'Consider regenerating the root certificate with: occ libresign:configure:cfssl --cn="Your CA Name"';
	}

	#[\Override]
	protected function getEngineSpecificChecks(): array {
		return $this->checkBinaries();
	}

	#[\Override]
	protected function getSetupSuccessMessage(): string {
		return 'Root certificate config files found.';
	}

	#[\Override]
	protected function getSetupErrorMessage(): string {
		return 'CFSSL (root certificate) not configured.';
	}

	#[\Override]
	protected function getSetupErrorTip(): string {
		return 'Run occ libresign:configure:cfssl --help';
	}

	#[\Override]
	public function toArray(): array {
		$return = parent::toArray();
		if (!empty($return['configPath'])) {
			$return['cfsslUri'] = $this->appConfig->getValueString(Application::APP_ID, 'cfssl_uri');
		}
		return $return;
	}

	public function getCommonName(): string {
		$uid = $this->getUID();
		if (!$uid) {
			return $this->commonName;
		}
		return $uid . ', ' . $this->commonName;
	}

	private function newCert(): array {
		$json = [
			'json' => [
				'profile' => 'client',
				'request' => [
					'hosts' => $this->getHosts(),
					'CN' => $this->getCommonName(),
					'key' => [
						'algo' => 'rsa',
						'size' => 2048,
					],
					'names' => [],
					'crl_url' => $this->getCrlDistributionUrl(),
				],
			],
		];

		$names = $this->getNames();
		foreach ($names as $key => $value) {
			if (!empty($value) && is_array($value)) {
				$names[$key] = implode(', ', $value);
			}
		}
		if ($names !== []) {
			$json['json']['request']['names'][] = $names;
		}

		try {
			$response = $this->getClient()
				->request('post',
					'newcert',
					$json
				)
			;
		} catch (RequestException|ConnectException $th) {
			if ($th->getHandlerContext() && $th->getHandlerContext()['error']) {
				throw new \Exception($th->getHandlerContext()['error'], 1, $th);
			}
			throw new LibresignException($th->getMessage(), 500, $th);
		}

		$responseDecoded = json_decode((string)$response->getBody(), true);
		if (!isset($responseDecoded['success']) || !$responseDecoded['success']) {
			throw new LibresignException('Error while generating certificate keys!', 500);
		}

		return $responseDecoded['result'];
	}

	private function gencert(): void {
		$binary = $this->getBinary();
		$configPath = $this->getCurrentConfigPath();
		$csrFile = $configPath . '/csr_server.json';

		$process = $this->createProcess([$binary, 'gencert', '-initca', $csrFile]);
		$process->run();
		$output = $process->getOutput();

		if (!$process->isSuccessful() || $output === '') {
			throw new \RuntimeException('cfssl without output.');
		}

		$json = json_decode($output, true);
		if (!$json || !isset($json['cert'], $json['key'], $json['csr'])) {
			throw new \RuntimeException('Error generating CA: invalid cfssl output.');
		}

		file_put_contents($configPath . '/ca.pem', $json['cert']);
		file_put_contents($configPath . '/ca-key.pem', $json['key']);
		file_put_contents($configPath . '/ca.csr', $json['csr']);

		$this->persistRootCertificateFromData($json['cert']);
	}

	private function getClient(): Client {
		if (!$this->client) {
			$this->setClient(new Client(['base_uri' => $this->getCfsslUri()]));
		}
		$this->wakeUp();
		return $this->client;
	}

	private function isUp(): bool {
		try {
			$client = $this->getClient();
			if (!$this->portOpen()) {
				return false;
			}
			$response = $client
				->request('get',
					'health',
					[
						'base_uri' => $this->getCfsslUri()
					]
				)
			;
		} catch (ConnectException) {
			// Port not yet accepting connections — server still starting
			return false;
		} catch (RequestException $th) {
			switch ($th->getCode()) {
				case 404:
					throw new \Exception('Endpoint /health of CFSSL server not found. Maybe you are using incompatible version of CFSSL server. Use latests version.', 1, $th);
				default:
					if ($th->getHandlerContext() && $th->getHandlerContext()['error']) {
						if (str_contains((string)$th->getHandlerContext()['error'], 'connect')) {
							return false;
						}
						throw new \Exception($th->getHandlerContext()['error'], 1, $th);
					}
					return false;
			}
		}

		$responseDecoded = json_decode((string)$response->getBody(), true);
		if (empty($responseDecoded['result']['healthy'])) {
			return false;
		}

		return (bool)$responseDecoded['result']['healthy'];
	}

	private function wakeUp(): void {
		if ($this->portOpen()) {
			return;
		}

		$binary = $this->getBinary();
		$configPath = $this->getCurrentConfigPath();
		if (!$configPath) {
			throw new LibresignException('CFSSL not configured.');
		}
		$this->cfsslServerHandler->updateExpirity($this->getCaExpiryInDays());
		$process = $this->createProcess([
			$binary,
			'serve',
			'-address=127.0.0.1',
			'-ca-key', $configPath . DIRECTORY_SEPARATOR . 'ca-key.pem',
			'-ca', $configPath . DIRECTORY_SEPARATOR . 'ca.pem',
			'-config', $configPath . DIRECTORY_SEPARATOR . 'config_server.json',
		]);
		$process->setOptions(['create_new_console' => true]);
		$process->setTimeout(null);
		$process->disableOutput();
		$process->start();

		$pid = $process->getPid() ?? 0;
		if ($pid > 0) {
			$this->processManager->register(self::PROCESS_SOURCE, $pid, [
				'uri' => $this->getCfsslUri(),
			]);
		}

		$polls = 0;
		while (!$this->portOpen() && $polls < self::STARTUP_MAX_POLLS) {
			usleep(self::STARTUP_POLL_INTERVAL_MICROSECONDS);
			$polls++;
		}
	}

	private function portOpen(): bool {
		$host = parse_url($this->getCfsslUri(), PHP_URL_HOST);
		$port = parse_url($this->getCfsslUri(), PHP_URL_PORT);

		set_error_handler(fn (int $errno, string $errstr, string $errfile = '', int $errline = 0, array $errcontext = []): bool => true);
		$socket = fsockopen($host, $port, $errno, $errstr, 0.1);
		restore_error_handler();
		if (!$socket || $errno || $errstr) {
			return false;
		}
		fclose($socket);
		return true;
	}

	private function getServerPid(): int {
		$uri = $this->getCfsslUri();
		return $this->processManager->findRunningPid(
			self::PROCESS_SOURCE,
			fn (array $entry): bool => ($entry['context']['uri'] ?? '') === $uri,
		);
	}

	public function stopIfRunning(): void {
		$uri = $this->getCfsslUri();
		if (!in_array(parse_url($uri, PHP_URL_HOST), ['127.0.0.1', 'localhost', '[::1]'], true)) {
			// A remote server is not managed by LibreSign, and its port says nothing about local processes
			return;
		}
		$port = (int)(parse_url($uri, PHP_URL_PORT) ?? 0);
		$this->processManager->setSourceHint(self::PROCESS_SOURCE, [
			'uri' => $uri,
			'port' => $port,
		]);

		// Registers a server that is running but not in the registry yet
		$this->getServerPid();

		foreach ($this->processManager->listRunning(self::PROCESS_SOURCE) as $entry) {
			if (($entry['context']['uri'] ?? '') !== $uri) {
				continue;
			}

			$pid = (int)($entry['pid'] ?? 0);
			if ($pid <= 0) {
				continue;
			}
			$this->processManager->stopPid($pid, SIGKILL);
			$this->processManager->unregister(self::PROCESS_SOURCE, $pid);
		}
	}

	private function getBinary(): string {
		if ($this->binary) {
			return $this->binary;
		}

		if (PHP_OS_FAMILY === 'Windows') {
			throw new LibresignException('Incompatible with Windows');
		}

		if ($this->appConfig->hasKey(Application::APP_ID, 'cfssl_bin')) {
			$binary = $this->appConfig->getValueString(Application::APP_ID, 'cfssl_bin');
			if (!file_exists($binary)) {
				$this->appConfig->deleteKey(Application::APP_ID, 'cfssl_bin');
			}
			return $binary;
		}
		throw new LibresignException('Binary of CFSSL not found. Install binaries.');
	}

	private function getCfsslUri(): string {
		if ($this->cfsslUri) {
			return $this->cfsslUri;
		}

		if ($uri = $this->appConfig->getValueString(Application::APP_ID, 'cfssl_uri')) {
			return $uri;
		}
		$this->appConfig->deleteKey(Application::APP_ID, 'cfssl_uri');

		$this->cfsslUri = self::CFSSL_URI;
		return $this->cfsslUri;
	}

	/**
	 * @param string|null $uri
	 */
	public function setCfsslUri($uri): void {
		if ($uri) {
			$this->appConfig->setValueString(Application::APP_ID, 'cfssl_uri', $uri);
		} else {
			$this->appConfig->deleteKey(Application::APP_ID, 'cfssl_uri');
		}
		$this->cfsslUri = $uri;
	}

	private function checkBinaries(): array {
		if (PHP_OS_FAMILY === 'Windows') {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage('CFSSL is incompatible with Windows')
					->setResource('cfssl'),
			];
		}
		$binary = $this->appConfig->getValueString(Application::APP_ID, 'cfssl_bin');
		if (!$binary) {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage('CFSSL not installed.')
					->setResource('cfssl')
					->setTip('Run occ libresign:install --cfssl'),
			];
		}

		if (!file_exists($binary)) {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage('CFSSL not found.')
					->setResource('cfssl')
					->setTip('Run occ libresign:install --cfssl'),
			];
		}
		$process = $this->createProcess([$binary, 'version']);
		$process->run();
		$version = $process->getOutput();
		if (!$process->isSuccessful() || empty($version)) {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage(sprintf(
						'Failed to run the command "%s" with user %s',
						"$binary version",
						get_current_user()
					))
					->setResource('cfssl')
					->setTip('Run occ libresign:install --cfssl')
			];
		}
		preg_match_all('/: (?<version>.*)/', $version, $matches);
		if (!$matches || !isset($matches['version']) || count($matches['version']) !== 2) {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage(sprintf(
						'Failed to identify cfssl version with command %s',
						"$binary version"
					))
					->setResource('cfssl')
					->setTip('Run occ libresign:install --cfssl')
			];
		}
		if (!str_contains($matches['version'][0], InstallService::CFSSL_VERSION)) {
			return [
				(new ConfigureCheckHelper())
					->setErrorMessage(sprintf(
						'Invalid version. Expected: %s, actual: %s',
						InstallService::CFSSL_VERSION,
						$matches['version'][0]
					))
					->setResource('cfssl')
					->setTip('Run occ libresign:install --cfssl')
			];
		}
		$return = [];
		$return[] = (new ConfigureCheckHelper())
			->setSuccessMessage('CFSSL binary path: ' . $binary)
			->setResource('cfssl');
		$return[] = (new ConfigureCheckHelper())
			->setSuccessMessage('CFSSL version: ' . $matches['version'][0])
			->setResource('cfssl');
		$return[] = (new ConfigureCheckHelper())
			->setSuccessMessage('Runtime: ' . $matches['version'][1])
			->setResource('cfssl');
		return $return;
	}

	/**
	 * @param string[] $command
	 */
	protected function createProcess(array $command): Process {
		return new Process($command);
	}

	/**
	 * Get Authority Key Identifier from certificate (needed for CFSSL revocation)
	 *
	 * @param string $certificatePem PEM encoded certificate
	 * @return string Authority Key Identifier in lowercase without colons
	 */
	public function getAuthorityKeyId(string $certificatePem): string {
		$cert = openssl_x509_read($certificatePem);
		if (!$cert) {
			throw new \RuntimeException('Invalid certificate format');
		}

		$parsed = openssl_x509_parse($cert);
		if (!$parsed || !isset($parsed['extensions']['authorityKeyIdentifier'])) {
			throw new \RuntimeException('Certificate does not contain Authority Key Identifier');
		}

		$authKeyId = $parsed['extensions']['authorityKeyIdentifier'];

		if (preg_match('/keyid:([A-Fa-f0-9:]+)/', $authKeyId, $matches)) {
			return strtolower(str_replace(':', '', $matches[1]));
		}

		throw new \RuntimeException('Could not parse Authority Key Identifier');
	}

	/**
	 * Revoke a certificate using CFSSL API
	 *
	 * @param string $serialNumber Certificate serial number in decimal format
	 * @param string $authorityKeyId Authority key identifier (lowercase, no colons)
	 * @param string $reason CRLReason description string (e.g., 'superseded', 'keyCompromise')
	 */
	public function revokeCertificate(string $serialNumber, string $authorityKeyId, string $reason): bool {
		try {
			$json = [
				'json' => [
					'serial' => $serialNumber,
					'authority_key_id' => $authorityKeyId,
					'reason' => $reason,
				],
			];

			$response = $this->getClient()->request('POST', 'revoke', $json);

			$responseData = json_decode((string)$response->getBody(), true);

			if (!isset($responseData['success'])) {
				$errorMessage = isset($responseData['errors'])
					? implode(', ', array_column($responseData['errors'], 'message'))
					: 'Unknown CFSSL error';
				throw new \RuntimeException('CFSSL revocation failed: ' . $errorMessage);
			}

			return $responseData['success'];
		} catch (RequestException|ConnectException $e) {
			throw new \RuntimeException('Failed to communicate with CFSSL server: ' . $e->getMessage(), previous: $e);
		} catch (\Throwable $e) {
			throw new \RuntimeException('CFSSL certificate revocation error: ' . $e->getMessage(), previous: $e);
		}
	}

	private function persistSerialNumberToCrl(array $parsed): void {
		if (!isset($parsed['serialNumberHex']) || !isset($parsed['valid_to'])) {
			return;
		}

		$serialNumber = $parsed['serialNumberHex'];

		$owner = $this->getCommonName();

		$expiresAt = null;
		if (isset($parsed['validTo_time_t'])) {
			$expiresAt = new \DateTime('@' . $parsed['validTo_time_t']);
		}

		$issuer = $parsed['issuer'] ?? [];
		$subject = $parsed['subject'] ?? [];

		$this->crlMapper->createCertificate(
			$serialNumber,
			$owner,
			'cfssl',
			$this->caIdentifierService->getInstanceId(),
			$this->caIdentifierService->getCaIdParsed()['generation'],
			new \DateTime(),
			$expiresAt,
			$issuer,
			$subject,
			CertificateType::LEAF->value,
		);
	}

	private function persistRootCertificateFromData(string $certPem): void {
		$x509Resource = openssl_x509_read($certPem);
		if (!$x509Resource) {
			throw new \RuntimeException('Failed to parse root certificate');
		}

		$parsed = openssl_x509_parse($x509Resource);
		if (!$parsed) {
			throw new \RuntimeException('Failed to extract root certificate information');
		}

		$serialNumber = $parsed['serialNumberHex'] ?? '';
		if (empty($serialNumber)) {
			throw new \RuntimeException('Root certificate has no serial number');
		}

		$owner = $this->getCommonName();

		$expiresAt = null;
		if (isset($parsed['validTo_time_t'])) {
			$expiresAt = new \DateTime('@' . $parsed['validTo_time_t']);
		}

		/** @var array<string, mixed> $issuer */
		$issuer = $parsed['issuer'] ?? [];
		/** @var array<string, mixed> $subject */
		$subject = $parsed['subject'] ?? [];

		$this->crlMapper->createCertificate(
			$serialNumber,
			$owner,
			'cfssl',
			$this->caIdentifierService->getInstanceId(),
			$this->caIdentifierService->getCaIdParsed()['generation'],
			new \DateTime(),
			$expiresAt,
			$issuer,
			$subject,
			CertificateType::ROOT->value,
		);
	}
}
