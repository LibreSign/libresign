<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Crl;

use OCA\Libresign\Enum\CrlValidationStatus;
use OCA\Libresign\Exception\CrlGenerationInProgressException;
use OCA\Libresign\Service\Crl\Ldap\LdapCrlDownloader;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CrlValidation\CrlValidationPolicy;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Verifies whether a certificate has been revoked by checking its embedded
 * CRL Distribution Point URLs. Supports HTTP/HTTPS, LDAP (RFC 4516), and
 * local LibreSign-managed CRL endpoints.
 */
class CrlRevocationChecker {
	/** Cached result of {@see getLocalCrlPattern()} — built once per request. */
	private ?string $localCrlPattern = null;

	/** @var array<string, string|null> */
	private array $localCrlRequestCache = [];

	/** @var array<string, string|null> */
	private array $parsedCrlTextRequestCache = [];

	/** @var array<string, array{status: CrlValidationStatus, revoked_at?: string}> */
	private array $validationResultRequestCache = [];

	/** Distributed cache for externally downloaded CRL content (TTL: 24 h). */
	private ICache $cache;

	private const string BINARY_CACHE_PREFIX = 'base64:';
	private const string PARSED_TEXT_CACHE_PREFIX = 'parsed_text:';
	private const int PARSED_TEXT_CACHE_TTL = 86400;
	private const int DOWNLOAD_TIMEOUT_IN_SECONDS = 10;

	public function __construct(
		private IConfig $config,
		private PolicyService $policyService,
		private IURLGenerator $urlGenerator,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
		ICacheFactory $cacheFactory,
		private LdapCrlDownloader $ldapDownloader,
		private IClientService $clientService,
	) {
		$this->cache = $cacheFactory->createDistributed('libresign_crl');
	}

	/**
	 * Validate a certificate against the CRL Distribution Points found in its
	 * data. Returns an array with a 'status' key (always {@see CrlValidationStatus})
	 * and optionally 'revoked_at' (ISO 8601) when the certificate is revoked.
	 *
	 * @param string|null $policyUserId Resolve the CRL policy in the context of this user when provided.
	 * @return array{status: CrlValidationStatus, revoked_at?: string}
	 */
	public function validate(array $crlUrls, string $certPem, ?string $policyUserId = null): array {
		return $this->validateFromUrlsWithDetails($crlUrls, $certPem, $policyUserId);
	}

	/**
	 * Internal validation worker that iterates through CRL distribution points
	 * and returns the validation status from the first accessible/conclusive point.
	 *
	 * @return array{status: CrlValidationStatus, revoked_at?: string}
	 */
	private function validateFromUrlsWithDetails(array $crlUrls, string $certPem, ?string $policyUserId = null): array {
		$normalizedPolicyUserId = is_string($policyUserId) ? trim($policyUserId) : '';
		$externalValidationEnabled = $normalizedPolicyUserId !== ''
			? $this->policyService->resolveForUserId(CrlValidationPolicy::KEY, $normalizedPolicyUserId)->getEffectiveValueAsBool(true)
			: $this->policyService->resolve(CrlValidationPolicy::KEY)->getEffectiveValueAsBool(true);

		if ($crlUrls === []) {
			// When external validation is disabled, treat an empty distribution-point
			// list the same as if all points were intentionally skipped.
			if (!$externalValidationEnabled) {
				return ['status' => CrlValidationStatus::DISABLED];
			}
			return ['status' => CrlValidationStatus::NO_URLS];
		}

		$accessibleUrls = 0;
		$disabledUrls = 0;
		$legacyDistributionPoints = 0;
		foreach ($crlUrls as $crlUrl) {
			try {
				$isLocal = $this->isLocalCrlUrl($crlUrl);
				if ($isLocal && $this->isLegacyLocalCrlUrl($crlUrl)) {
					$legacyDistributionPoints++;
					continue;
				}
				// Skip external CRL validation when disabled by admin, but always
				// validate local LibreSign-managed CRLs.
				if (!$externalValidationEnabled && !$isLocal) {
					$disabledUrls++;
					continue;
				}
				$validationResult = $this->downloadAndValidateWithDetails($crlUrl, $certPem, $isLocal);
				if ($validationResult['status'] === CrlValidationStatus::VALID) {
					return $validationResult;
				}
				if ($validationResult['status'] === CrlValidationStatus::REVOKED) {
					return $validationResult;
				}
				// Only count as accessible if we actually reached the server and parsed
				// a CRL response – validation_error means the download itself failed.
				if ($validationResult['status'] !== CrlValidationStatus::VALIDATION_ERROR) {
					$accessibleUrls++;
				}
			} catch (\Exception) {
				continue;
			}
		}

		if ($legacyDistributionPoints > 0 && $accessibleUrls === 0) {
			return ['status' => CrlValidationStatus::LEGACY_DISTRIBUTION_POINT];
		}

		// All distribution points were intentionally skipped because the admin
		// disabled external CRL validation.
		if ($disabledUrls > 0 && $accessibleUrls === 0) {
			return ['status' => CrlValidationStatus::DISABLED];
		}

		if ($accessibleUrls === 0) {
			return ['status' => CrlValidationStatus::URLS_INACCESSIBLE];
		}

		return ['status' => CrlValidationStatus::VALIDATION_FAILED];
	}

	/**
	 * Download and validate CRL content from a single source URL.
	 *
	 * @return array{status: CrlValidationStatus, revoked_at?: string}
	 */
	private function downloadAndValidateWithDetails(string $crlUrl, string $certPem, bool $isLocal): array {
		try {
			if ($isLocal) {
				$crlContent = $this->generateLocalCrl($crlUrl);
			} elseif ($this->ldapDownloader->isLdapUrl($crlUrl)) {
				$crlContent = $this->ldapDownloader->download($crlUrl);
			} else {
				$crlContent = $this->downloadCrlContent($crlUrl);
			}

			if (!$crlContent) {
				throw new \Exception('Failed to get CRL content');
			}

			return $this->checkCertificateInCrlWithDetails($certPem, $crlContent);
		} catch (\Exception) {
			return ['status' => CrlValidationStatus::VALIDATION_ERROR];
		}
	}

	private function isLegacyLocalCrlUrl(string $url): bool {
		$path = parse_url($url, PHP_URL_PATH);
		if (!is_string($path)) {
			return false;
		}

		$templateUrl = $this->urlGenerator->linkToRouteAbsolute('libresign.crl.getRevocationList', [
			'instanceId' => 'INSTANCEID',
			'generation' => 999999,
			'engineType' => 'ENGINETYPE',
		]);
		$templatePath = parse_url($templateUrl, PHP_URL_PATH);
		if (!is_string($templatePath)) {
			return false;
		}

		$routePosition = strrpos($templatePath, '/apps/libresign/crl/');
		if ($routePosition === false) {
			return false;
		}

		$webroot = substr($templatePath, 0, $routePosition);
		if (str_ends_with($webroot, '/index.php')) {
			$webroot = substr($webroot, 0, -strlen('/index.php'));
		}

		$pattern = '#^' . preg_quote($webroot, '#') . '/(?:index\\.php/)?apps/libresign/crl/?$#';
		return preg_match($pattern, $path) === 1;
	}

	private function isLocalCrlUrl(string $url): bool {
		$host = parse_url($url, PHP_URL_HOST);
		if (!$host) {
			return false;
		}

		$trustedDomains = $this->config->getSystemValue('trusted_domains', []);

		return in_array($host, $trustedDomains, true);
	}

	protected function generateLocalCrl(string $crlUrl): ?string {
		if (array_key_exists($crlUrl, $this->localCrlRequestCache)) {
			return $this->localCrlRequestCache[$crlUrl];
		}

		try {
			$pattern = $this->getLocalCrlPattern();
			if (preg_match($pattern, $crlUrl, $matches)) {
				$instanceId = $matches[1];
				$generation = (int)$matches[2];
				$engineType = $matches[3];

				return $this->localCrlRequestCache[$crlUrl] = $this->getCrlService()->generateCrlDer($instanceId, $generation, $engineType);
			}

			$this->logger->debug('CRL URL does not match expected pattern', ['url' => $crlUrl, 'pattern' => $pattern]);
			return $this->localCrlRequestCache[$crlUrl] = null;
		} catch (\Exception $e) {
			if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'Config path does not exist for instanceId:')) {
				$this->logger->debug('Skipping local CRL generation because source PKI config path is missing', [
					'reason' => $e->getMessage(),
				]);
			} elseif ($e instanceof CrlGenerationInProgressException) {
				$this->logger->debug('Local CRL generation is already in progress', [
					'reason' => $e->getMessage(),
				]);
			} else {
				$this->logger->warning('Failed to generate local CRL: ' . $e->getMessage());
			}
			return $this->localCrlRequestCache[$crlUrl] = null;
		}
	}

	/**
	 * Lazy-loaded to avoid a circular dependency:
	 * CrlService → CertificateEngineFactory → OpenSslHandler → CrlRevocationChecker → CrlService
	 */
	protected function getCrlService(): CrlService {
		/** @var CrlService */
		return \OCP\Server::get(CrlService::class);
	}

	/**
	 * Builds and memoises the regex pattern used to recognise local LibreSign
	 * CRL URLs. The pattern is constructed once per request from the configured
	 * URL generator and then cached in a property to avoid redundant work on
	 * installations that validate many certificates in a single request.
	 */
	protected function getLocalCrlPattern(): string {
		if ($this->localCrlPattern !== null) {
			return $this->localCrlPattern;
		}

		$templateUrl = $this->urlGenerator->linkToRouteAbsolute('libresign.crl.getRevocationList', [
			'instanceId' => 'INSTANCEID',
			'generation' => 999999,
			'engineType' => 'ENGINETYPE',
		]);

		// Match the path only and accept any scheme/host: the CRL DP host is fixed
		// at certificate issuance and may differ from the request host (already
		// vetted as trusted by isLocalCrlUrl()).
		$templatePath = parse_url($templateUrl, PHP_URL_PATH) ?: $templateUrl;

		$patternPath = str_replace('INSTANCEID', '([^/_]+)', $templatePath);
		$patternPath = str_replace('999999', '(\d+)', $patternPath);
		$patternPath = str_replace('ENGINETYPE', '([^/_]+)', $patternPath);

		$escapedPattern = str_replace([':', '/', '.'], ['\:', '\/', '\.'], $patternPath);
		$escapedPattern = str_replace('\/apps\/', '(?:\/index\.php)?\/apps\/', $escapedPattern);

		$this->localCrlPattern = '/^https?\:\/\/[^\/]+' . $escapedPattern . '$/';
		return $this->localCrlPattern;
	}

	protected function downloadCrlContent(string $url): ?string {
		if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
			return null;
		}

		$cacheKey = sha1($url);
		$cached = $this->cache->get($cacheKey);
		if ($cached !== null) {
			return is_string($cached) ? $this->decodeCachedBinaryContent($cached) : null;
		}

		$content = $this->fetchRemoteCrlContent($url);
		if ($content === false) {
			return null;
		}

		$this->cache->set($cacheKey, $this->encodeCacheableBinaryContent($content), 86400);
		return $content;
	}

	/**
	 * The URL comes from a certificate that anyone may have issued, so it is
	 * requested with the HTTP client of Nextcloud: it refuses local addresses,
	 * also after a redirect, unless allow_local_remote_servers is enabled.
	 */
	protected function fetchRemoteCrlContent(string $url): string|false {
		try {
			$body = $this->clientService->newClient()->get($url, [
				'timeout' => self::DOWNLOAD_TIMEOUT_IN_SECONDS,
				'headers' => ['User-Agent' => 'LibreSign/1.0 CRL Validator'],
			])->getBody();
		} catch (\Exception $e) {
			// IClient::get() declares only \Exception: refused address, network failure or error status.
			$this->logger->info('Unable to download the CRL of a certificate', ['url' => $url, 'exception' => $e]);
			return false;
		}
		return is_resource($body) ? stream_get_contents($body) : (string)$body;
	}

	private function encodeCacheableBinaryContent(string $content): string {
		return self::BINARY_CACHE_PREFIX . base64_encode($content);
	}

	private function decodeCachedBinaryContent(string $cachedContent): string {
		if (!str_starts_with($cachedContent, self::BINARY_CACHE_PREFIX)) {
			return $cachedContent;
		}

		$decoded = base64_decode(substr($cachedContent, strlen(self::BINARY_CACHE_PREFIX)), true);
		return $decoded === false ? $cachedContent : $decoded;
	}

	protected function isSerialNumberInCrl(string $crlText, string $serialNumber): bool {
		$normalizedSerial = strtoupper($serialNumber);
		$normalizedSerial = ltrim($normalizedSerial, '0') ?: '0';

		return preg_match('/Serial Number: 0*' . preg_quote($normalizedSerial, '/') . '/', $crlText) === 1;
	}

	/**
	 * Check if certificate serial is revoked in the provided CRL content.
	 *
	 * @return array{status: CrlValidationStatus, revoked_at?: string}
	 */
	private function checkCertificateInCrlWithDetails(string $certPem, string $crlContent): array {
		try {
			$certResource = openssl_x509_read($certPem);
			if (!$certResource) {
				return ['status' => CrlValidationStatus::VALIDATION_ERROR];
			}

			$certData = openssl_x509_parse($certResource);
			if (!isset($certData['serialNumber'])) {
				return ['status' => CrlValidationStatus::VALIDATION_ERROR];
			}

			$serialCandidates = [$certData['serialNumber']];
			if (!empty($certData['serialNumberHex'])) {
				$serialCandidates[] = $certData['serialNumberHex'];
			}

			$validationCacheKey = $this->buildValidationCacheKey($serialCandidates, $crlContent);
			if (array_key_exists($validationCacheKey, $this->validationResultRequestCache)) {
				return $this->validationResultRequestCache[$validationCacheKey];
			}

			$crlText = $this->getParsedCrlText($crlContent);
			if ($crlText === null) {
				return $this->validationResultRequestCache[$validationCacheKey] = ['status' => CrlValidationStatus::VALIDATION_ERROR];
			}

			foreach ($serialCandidates as $serial) {
				if ($this->isSerialNumberInCrl($crlText, $serial)) {
					$revokedAt = $this->extractRevocationDateFromCrlText($crlText, $serialCandidates);
					return $this->validationResultRequestCache[$validationCacheKey] = array_filter([
						'status' => CrlValidationStatus::REVOKED,
						'revoked_at' => $revokedAt,
					]);
				}
			}

			return $this->validationResultRequestCache[$validationCacheKey] = ['status' => CrlValidationStatus::VALID];
		} catch (\Exception) {
			return ['status' => CrlValidationStatus::VALIDATION_ERROR];
		}
	}

	protected function getParsedCrlText(string $crlContent): ?string {
		$contentHash = sha1($crlContent);

		if (array_key_exists($contentHash, $this->parsedCrlTextRequestCache)) {
			return $this->parsedCrlTextRequestCache[$contentHash];
		}

		$cacheKey = self::PARSED_TEXT_CACHE_PREFIX . $contentHash;
		$cached = $this->cache->get($cacheKey);
		if ($cached !== null) {
			return $this->parsedCrlTextRequestCache[$contentHash] = is_string($cached) ? $cached : null;
		}

		$tempFile = $this->tempManager->getTemporaryFile('.der');
		if (!file_put_contents($tempFile, $crlContent)) {
			return $this->parsedCrlTextRequestCache[$contentHash] = null;
		}

		[$output, $exitCode] = $this->execOpenSslCrl($tempFile);

		if ($exitCode !== 0 || empty($output)) {
			return $this->parsedCrlTextRequestCache[$contentHash] = null;
		}

		$crlText = implode("\n", $output);
		$this->cache->set($cacheKey, $crlText, self::PARSED_TEXT_CACHE_TTL);
		return $this->parsedCrlTextRequestCache[$contentHash] = $crlText;
	}

	protected function buildValidationCacheKey(array $serialCandidates, string $crlContent): string {
		return sha1(implode(',', $serialCandidates) . ':' . sha1($crlContent));
	}

	/**
	 * Runs `openssl crl -text -noout` on the given DER file and returns
	 * [output_lines[], exit_code]. Extracted to allow test subclasses to
	 * override it without executing a real process.
	 */
	protected function execOpenSslCrl(string $tempCrlFile): array {
		$cmd = sprintf(
			'openssl crl -in %s -inform DER -text -noout',
			escapeshellarg($tempCrlFile)
		);
		exec($cmd, $output, $exitCode);
		return [$output, $exitCode];
	}

	protected function extractRevocationDateFromCrlText(string $crlText, array $serialNumbers): ?string {
		foreach ($serialNumbers as $serial) {
			$normalizedSerial = strtoupper(ltrim((string)$serial, '0')) ?: '0';
			$pattern = '/Serial Number:\s*0*' . preg_quote($normalizedSerial, '/') . '\s*\R\s*Revocation Date:\s*([^\r\n]+)/i';
			if (preg_match($pattern, $crlText, $matches) !== 1) {
				continue;
			}
			$dateText = trim($matches[1]);
			try {
				$date = new \DateTimeImmutable($dateText, new \DateTimeZone('UTC'));
				return $date->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
			} catch (\Exception) {
				continue;
			}
		}
		return null;
	}
}
