<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\CertificateEngine;

use OCA\Libresign\Db\CrlMapper;
use OCA\Libresign\Enum\CertificateType;
use OCA\Libresign\Exception\EmptyCertificateException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\CertificatePolicyService;
use OCA\Libresign\Service\Crl\CrlRevocationChecker;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\SerialNumberService;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\ITempManager;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Class FileMapper
 *
 * @package OCA\Libresign\Handler
 */
class OpenSslHandler extends AEngineHandler implements IEngineHandler {
	/** @var list<string> */
	private array $lastOpenSslErrors = [];

	public function __construct(
		protected IConfig $config,
		protected IAppConfig $appConfig,
		protected IAppDataFactory $appDataFactory,
		protected IDateTimeFormatter $dateTimeFormatter,
		protected ITempManager $tempManager,
		protected CertificatePolicyService $certificatePolicyService,
		protected IURLGenerator $urlGenerator,
		protected SerialNumberService $serialNumberService,
		protected CaIdentifierService $caIdentifierService,
		protected PolicyService $policyService,
		protected LoggerInterface $logger,
		protected CrlMapper $crlMapper,
		protected SubjectAlternativeNameService $subjectAlternativeNameService,
		CrlRevocationChecker $crlRevocationChecker,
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
	}

	#[\Override]
	public function generateRootCert(
		string $commonName,
		array $names = [],
	): void {
		if (empty($commonName)) {
			throw new EmptyCertificateException('Common Name (CN) cannot be empty for root certificate');
		}

		$privateKey = $this->createPrivateKey([
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		]);
		if ($privateKey === false) {
			throw $this->buildOpenSslException('Failed to generate OpenSSL private key for root certificate');
		}

		$configFile = $this->generateCaConfig();
		$csr = $this->createCsr($this->getCsrNames(), $privateKey, $this->getRootCsrOptions($configFile));
		if ($csr === false) {
			throw $this->buildOpenSslException('Failed to generate OpenSSL CSR for root certificate');
		}
		$options = $this->getRootCertOptions($configFile);

		$caDays = $this->getCaExpiryInDays();

		$subject = parent::getNames();
		$subject['CN'] = $commonName;
		$issuer = $subject;

		$serialNumberString = $this->serialNumberService->generateUniqueSerial(
			$commonName,
			$this->caIdentifierService->getInstanceId(),
			$this->caIdentifierService->getCaIdParsed()['generation'],
			new \DateTime('+' . $caDays . ' days'),
			'openssl',
			$issuer,
			$subject,
			CertificateType::ROOT->value,
		);
		$serialNumber = (int)$serialNumberString;

		$x509 = $this->signCsr($csr, null, $privateKey, $caDays, $options, $serialNumber);
		if ($x509 === false) {
			throw $this->buildOpenSslException('Failed to sign OpenSSL root certificate');
		}

		if (!openssl_csr_export($csr, $csrout)) {
			throw $this->buildOpenSslException('Failed to export OpenSSL root CSR');
		}
		if (!openssl_x509_export($x509, $certout)) {
			throw $this->buildOpenSslException('Failed to export OpenSSL root certificate');
		}
		if (!openssl_pkey_export($privateKey, $pkeyout)) {
			throw $this->buildOpenSslException('Failed to export OpenSSL private key');
		}

		$configPath = $this->getCurrentConfigPath();
		CertificateHelper::saveFile($configPath . '/ca.csr', $csrout);
		CertificateHelper::saveFile($configPath . '/ca.pem', $certout);
		CertificateHelper::saveFile($configPath . '/ca-key.pem', $pkeyout);
	}

	/**
	 * @return array<string, string>
	 */
	private function getRootCsrOptions(string $configFile): array {
		return [
			'digest_alg' => 'sha256',
			'config' => $configFile,
			'config_section_name' => 'req',
		];
	}

	/**
	 * @return array<string, string>
	 */
	private function getRootCertOptions(string $configFile): array {

		return [
			'digest_alg' => 'sha256',
			'config' => $configFile,
			'x509_extensions' => 'v3_ca',
		];
	}

	/**
	 * @return array<string, string>
	 */
	private function getLeafCertOptions(string $configFile): array {
		return [
			'digest_alg' => 'sha256',
			'config' => $configFile,
			'x509_extensions' => 'v3_req',
		];
	}

	#[\Override]
	public function generateCertificate(): string {
		$this->validateRootCertificate();

		$configPath = $this->getCurrentConfigPath();
		$rootCertificate = file_get_contents($configPath . DIRECTORY_SEPARATOR . 'ca.pem');
		$rootPrivateKey = file_get_contents($configPath . DIRECTORY_SEPARATOR . 'ca-key.pem');
		if (empty($rootCertificate) || empty($rootPrivateKey)) {
			throw new LibresignException('Invalid root certificate');
		}

		$this->inheritRootSubjectFields($rootCertificate);

		$privateKey = $this->createPrivateKey([
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		]);
		if ($privateKey === false) {
			throw $this->buildOpenSslException('Failed to generate OpenSSL private key');
		}

		$configFile = $this->generateLeafConfig();
		$csr = $this->createCsr($this->getCsrNames(), $privateKey, [
			'digest_alg' => 'sha256',
			'config' => $configFile,
			'config_section_name' => 'req',
		]);
		if ($csr === false) {
			throw $this->buildOpenSslException('Failed to generate OpenSSL CSR');
		}

		$parsedRoot = openssl_x509_parse($rootCertificate);
		/** @var array<string, mixed> $issuer */
		$issuer = $parsedRoot['subject'] ?? [];

		$subject = parent::getNames();
		$subject['CN'] = $this->getCommonName();

		$serialNumberString = $this->serialNumberService->generateUniqueSerial(
			$this->getCommonName(),
			$this->caIdentifierService->getInstanceId(),
			$this->caIdentifierService->getCaIdParsed()['generation'],
			new \DateTime('+' . $this->getLeafExpiryInDays() . ' days'),
			'openssl',
			$issuer,
			$subject,
			CertificateType::LEAF->value,
		);
		$serialNumber = (int)$serialNumberString;
		$options = $this->getLeafCertOptions($configFile);

		$x509 = $this->signCsr($csr, $rootCertificate, $rootPrivateKey, $this->getLeafExpiryInDays(), $options, $serialNumber);
		if ($x509 === false) {
			throw $this->buildOpenSslException('Failed to sign OpenSSL certificate');
		}

		return parent::exportToPkcs12(
			$x509,
			$privateKey,
			[
				'friendly_name' => $this->getFriendlyName(),
				'extracerts' => [
					$x509,
					$rootCertificate,
				],
			],
		);
	}

	private function inheritRootSubjectFields(string $rootCertificate): void {
		$parsedRoot = openssl_x509_parse($rootCertificate);
		if ($parsedRoot && isset($parsedRoot['subject']) && is_array($parsedRoot['subject'])) {
			$map = [
				'C' => 'country',
				'ST' => 'state',
				'L' => 'locality',
				'O' => 'organization',
			];
			foreach ($parsedRoot['subject'] as $k => $v) {
				if ($k === 'OU') {
					if (!$this->getOrganizationalUnit()) {
						$this->setOrganizationalUnit(is_array($v) ? $v : [$v]);
					}
					continue;
				}
				if (!isset($map[$k]) || !is_string($v)) {
					continue;
				}

				$getter = 'get' . ucfirst($map[$k]);
				if ($this->{$getter}()) {
					continue;
				}

				$setter = 'set' . ucfirst($map[$k]);
				$this->{$setter}($v);
			}
		}
	}

	protected function createPrivateKey(array $options): mixed {
		return $this->runOpenSslOperation(static fn (): \OpenSSLAsymmetricKey|false => openssl_pkey_new($options));
	}

	protected function createCsr(array $distinguishedNames, mixed $privateKey, array $options): mixed {
		return $this->runOpenSslOperation(static fn (): \OpenSSLCertificateSigningRequest|bool => openssl_csr_new($distinguishedNames, $privateKey, $options));
	}

	protected function signCsr(
		mixed $csr,
		mixed $caCertificate,
		mixed $privateKey,
		int $days,
		array $options,
		int $serialNumber,
	): mixed {
		return $this->runOpenSslOperation(static fn (): \OpenSSLCertificate|false => openssl_csr_sign($csr, $caCertificate, $privateKey, $days, $options, $serialNumber));
	}

	private function runOpenSslOperation(callable $operation): mixed {
		$this->lastOpenSslErrors = [];

		set_error_handler(function (int $severity, string $message): bool {
			$this->lastOpenSslErrors[] = $message;
			return true;
		});

		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}

	private function buildOpenSslException(string $message): LibresignException {
		$errors = $this->lastOpenSslErrors;
		while (($error = openssl_error_string()) !== false) {
			$errors[] = $error;
		}
		$this->lastOpenSslErrors = [];

		if ($errors === []) {
			return new LibresignException($message . ': unknown OpenSSL error');
		}

		return new LibresignException($message . ': ' . implode(' | ', $errors));
	}

	private function generateCaConfig(): string {
		$config = $this->buildCaCertificateConfig();
		$this->cleanupCaConfig($config);

		return $this->saveCaConfigFile($config);
	}

	private function generateLeafConfig(): string {
		$config = $this->buildLeafCertificateConfig();
		$this->cleanupLeafConfig($config);

		return $this->saveLeafConfigFile($config);
	}

	/**
	 * More information about x509v3: https://www.openssl.org/docs/manmaster/man5/x509v3_config.html
	 */
	private function buildCaCertificateConfig(): array {
		$config = [
			'req' => [
				'distinguished_name' => 'req_distinguished_name',
				'x509_extensions' => 'v3_ca',
				'prompt' => 'no',
			],
			'req_distinguished_name' => [],
			'ca' => [
				'default_ca' => 'CA_default'
			],
			'CA_default' => [
				'default_crl_days' => 7,
				'default_md' => 'sha256',
				'preserve' => 'no',
				'policy' => 'policy_anything'
			],
			'policy_anything' => [
				'countryName' => 'optional',
				'stateOrProvinceName' => 'optional',
				'organizationName' => 'optional',
				'organizationalUnitName' => 'optional',
				'commonName' => 'supplied',
				'emailAddress' => 'optional'
			],
			'v3_ca' => [
				'basicConstraints' => 'critical, CA:TRUE, pathlen:1',
				'keyUsage' => 'critical, digitalSignature, keyCertSign, cRLSign',
				'subjectAltName' => $this->getSubjectAltNames(),
				'authorityKeyIdentifier' => 'keyid',
				'subjectKeyIdentifier' => 'hash',
				'crlDistributionPoints' => 'URI:' . $this->getCrlDistributionUrl(),
			],
			'crl_ext' => [
				'issuerAltName' => 'issuer:copy',
				'authorityKeyIdentifier' => 'keyid:always',
				'subjectKeyIdentifier' => 'hash'
			]
		];

		$this->addCaPolicies($config);

		return $config;
	}

	private function buildLeafCertificateConfig(): array {
		$config = [
			'req' => [
				'distinguished_name' => 'req_distinguished_name',
				'prompt' => 'no',
			],
			'req_distinguished_name' => [],
			'v3_req' => [
				'basicConstraints' => 'CA:FALSE',
				'keyUsage' => 'digitalSignature, keyEncipherment, nonRepudiation',
				'extendedKeyUsage' => 'clientAuth, emailProtection',
				'subjectAltName' => $this->getSubjectAltNames(),
				'authorityKeyIdentifier' => 'keyid:always,issuer:always',
				'subjectKeyIdentifier' => 'hash',
				'crlDistributionPoints' => 'URI:' . $this->getCrlDistributionUrl(),
			],
		];

		$this->addLeafPolicies($config);

		return $config;
	}

	private function addCaPolicies(array &$config): void {
		$oid = $this->certificatePolicyService->getOid();
		$cps = $this->certificatePolicyService->getCps();

		if (!$oid || !$cps) {
			return;
		}

		$config['v3_ca']['certificatePolicies'] = '@policy_section';
		$config['policy_section'] = [
			'policyIdentifier' => $oid,
			'CPS.1' => $cps,
		];
	}

	private function addLeafPolicies(array &$config): void {
		$oid = $this->certificatePolicyService->getOid();
		$cps = $this->certificatePolicyService->getCps();

		if (!$oid || !$cps) {
			return;
		}

		$config['v3_req']['certificatePolicies'] = '@policy_section';
		$config['policy_section'] = [
			'policyIdentifier' => $oid,
			'CPS.1' => $cps,
		];
	}

	private function cleanupCaConfig(array &$config): void {
		if (empty($config['v3_ca']['subjectAltName'])) {
			unset($config['v3_ca']['subjectAltName']);
		}
	}

	private function cleanupLeafConfig(array &$config): void {
		if (empty($config['v3_req']['subjectAltName'])) {
			unset($config['v3_req']['subjectAltName']);
		}
	}

	private function saveCaConfigFile(array $config): string {
		$iniContent = CertificateHelper::arrayToIni($config);
		$configFile = $this->getCurrentConfigPath() . '/openssl.cnf';
		CertificateHelper::saveFile($configFile, $iniContent);
		return $configFile;
	}

	private function saveLeafConfigFile(array $config): string {
		$iniContent = CertificateHelper::arrayToIni($config);
		$temporaryFile = $this->tempManager->getTemporaryFile('.cfg');
		if (!$temporaryFile) {
			throw new LibresignException('Failure to create temporary file to OpenSSL .cfg file');
		}
		file_put_contents($temporaryFile, $iniContent);
		return $temporaryFile;
	}

	private function getSubjectAltNames(): string {
		$hosts = $this->getHosts();
		return $this->subjectAlternativeNameService->buildForHosts($hosts);
	}

	/**
	 * Convert to names as necessary to OpenSSL
	 *
	 * Read more here: https://www.php.net/manual/en/function.openssl-csr-new.php
	 */
	private function getCsrNames(): array {
		$distinguishedNames = [];
		$names = parent::getNames();
		foreach ($names as $name => $value) {
			if ($name === 'ST') {
				$distinguishedNames['stateOrProvinceName'] = $value;
				continue;
			}
			if ($name === 'UID') {
				$distinguishedNames['UID'] = $value;
				continue;
			}

			$longName = $this->translateToLong($name);
			$longName = lcfirst($longName) . 'Name';

			if (is_array($value)) {
				if ($value !== []) {
					$distinguishedNames[$longName] = implode(', ', $value);
				}
			} else {
				$distinguishedNames[$longName] = $value;
			}
		}
		if ($this->getCommonName()) {
			$distinguishedNames['commonName'] = $this->getCommonName();
		}
		return $distinguishedNames;
	}

	#[\Override]
	public function isSetupOk(): bool {
		$configPath = $this->getCurrentConfigPath();
		if (empty($configPath)) {
			return false;
		}
		$certificate = file_exists($configPath . DIRECTORY_SEPARATOR . 'ca.pem');
		$privateKey = file_exists($configPath . DIRECTORY_SEPARATOR . 'ca-key.pem');
		return $certificate && $privateKey;
	}

	#[\Override]
	protected function getConfigureCheckResourceName(): string {
		return 'openssl-configure';
	}

	#[\Override]
	protected function getCertificateRegenerationTip(): string {
		return 'Consider regenerating the root certificate with: occ libresign:configure:openssl --cn="Your CA Name"';
	}

	#[\Override]
	protected function getEngineSpecificChecks(): array {
		return [];
	}

	#[\Override]
	protected function getSetupSuccessMessage(): string {
		return 'Root certificate setup is working fine.';
	}

	#[\Override]
	protected function getSetupErrorMessage(): string {
		return 'OpenSSL (root certificate) not configured.';
	}

	#[\Override]
	protected function getSetupErrorTip(): string {
		return 'Run occ libresign:configure:openssl --help';
	}
}
