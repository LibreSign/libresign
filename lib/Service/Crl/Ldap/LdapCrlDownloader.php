<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Crl\Ldap;

use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Security\IRemoteHostValidator;
use Psr\Log\LoggerInterface;

/**
 * Downloads CRL content from LDAP-based CRL Distribution Points.
 *
 * Handles LDAP URLs as defined in RFC 2255 / RFC 4516, e.g.:
 * ldap://host/dn?attributes?scope?filter
 *
 * This enables validation of government-issued certificates that publish
 * their CRL via LDAP instead of HTTP. Results are cached for 24 h to avoid
 * repeated LDAP round-trips during the same day.
 *
 * The actual LDAP I/O is delegated to an {@see ILdapConnection} so that
 * tests can inject a mock without requiring a live LDAP server or the PHP
 * ldap extension.
 */
class LdapCrlDownloader {
	private const BINARY_CACHE_PREFIX = 'base64:';

	private ICache $cache;

	public function __construct(
		private LoggerInterface $logger,
		ICacheFactory $cacheFactory,
		private IRemoteHostValidator $remoteHostValidator,
		private ILdapConnection $ldap = new PhpLdapConnection(),
	) {
		$this->cache = $cacheFactory->createDistributed('libresign_crl_ldap');
	}

	public function isLdapUrl(string $url): bool {
		$scheme = parse_url($url, PHP_URL_SCHEME);
		if (!is_string($scheme)) {
			return preg_match('/^ldaps?:\/\//i', trim($url)) === 1;
		}

		$scheme = strtolower($scheme);
		return in_array($scheme, ['ldap', 'ldaps'], true);
	}

	public function download(string $url): ?string {
		$cacheKey = sha1($url);
		$cached = $this->cache->get($cacheKey);
		if ($cached !== null) {
			return is_string($cached) ? $this->decodeCachedBinaryContent($cached) : null;
		}

		$content = $this->fetchFromLdap($url);
		if ($content !== null) {
			$this->cache->set($cacheKey, $this->encodeCacheableBinaryContent($content), 86400);
		}
		return $content;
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

	private function fetchFromLdap(string $url): ?string {
		$parsed = parse_url($url);
		if (!$parsed) {
			return null;
		}

		$host = $parsed['host'] ?? null;
		$scheme = strtolower($parsed['scheme'] ?? 'ldap');
		$port = $parsed['port'] ?? ($scheme === 'ldaps' ? 636 : 389);
		$dn = isset($parsed['path']) ? urldecode(ltrim($parsed['path'], '/')) : '';

		if (!$host || !$dn) {
			$this->logger->warning('Invalid LDAP URL for CRL retrieval: missing host or DN', ['url' => $url]);
			return null;
		}

		$address = $this->getAllowedAddress($host);
		if ($address === null) {
			$this->logger->warning('LDAP server for CRL retrieval is unknown or violates local access rules', ['url' => $url]);
			return null;
		}
		// Connecting to the verified address prevents the name from resolving to
		// another one now. LDAPS needs the name to verify the server certificate.
		$target = $scheme === 'ldaps' ? $host : $address;

		// LDAP URL query components: attributes?scope?filter (RFC 4516)
		$queryParts = isset($parsed['query']) ? explode('?', $parsed['query']) : [];
		$attributeStr = $queryParts[0] ?? '';
		$scope = strtolower($queryParts[1] ?? 'base');
		$filter = $queryParts[2] ?? '(objectClass=*)';

		$attributeNames = array_filter(
			array_map(fn (string $attr) => explode(';', trim($attr))[0], explode(',', $attributeStr))
		);
		if (empty($attributeNames)) {
			$attributeNames = ['certificateRevocationList'];
		}

		$attributeNames = array_values(array_unique($attributeNames));

		// RFC 4523 servers (e.g. OpenLDAP) only return CRL values when asked with
		// ;binary, while servers that do not recognize the option ignore the name.
		// RFC 4522 section 5 forbids both forms in one request, so the bare name is
		// only requested when the entry comes back without the value.
		$requests = [
			array_map(fn (string $name) => $name . ';binary', $attributeNames),
			$attributeNames,
		];

		// Ensure filter is wrapped in parentheses as required by LDAP
		if (empty($filter) || $filter === '*') {
			$filter = '(objectClass=*)';
		} elseif (!str_starts_with($filter, '(')) {
			$filter = '(' . $filter . ')';
		}

		$ldapConn = null;
		try {
			$ldapConn = $this->ldap->connect(sprintf('%s://%s:%d', $scheme, $target, $port));

			$this->ldap->configure($ldapConn);

			// Anonymous bind (CRL endpoints are publicly readable)
			$this->ldap->bind($ldapConn);

			foreach ($requests as $attributes) {
				$result = match ($scope) {
					'one', 'onelevel' => $this->ldap->listEntries($ldapConn, $dn, $filter, $attributes),
					'sub', 'subtree' => $this->ldap->search($ldapConn, $dn, $filter, $attributes),
					default => $this->ldap->read($ldapConn, $dn, $filter, $attributes),
				};

				if (!$result) {
					$this->logger->warning('LDAP search returned no result for CRL retrieval', [
						'dn' => $dn,
						'filter' => $filter,
						'scope' => $scope,
					]);
					return null;
				}

				$entries = $this->ldap->getEntries($ldapConn, $result);

				if (empty($entries) || ($entries['count'] ?? 0) === 0) {
					return null;
				}

				foreach ($attributeNames as $name) {
					// Some servers echo the option in the entry key, others return the bare name.
					foreach ([strtolower($name) . ';binary', strtolower($name)] as $key) {
						/** @psalm-suppress InvalidArrayOffset */
						if (!empty($entries[0][$key][0])) {
							return $entries[0][$key][0];
						}
					}
				}
			}

			return null;
		} catch (\RuntimeException $e) {
			$this->logger->warning('Failed to connect to LDAP server for CRL retrieval: ' . $e->getMessage(), [
				'url' => $url,
			]);
			return null;
		} catch (\Exception $e) {
			$this->logger->warning('Failed to retrieve CRL via LDAP: ' . $e->getMessage(), ['url' => $url]);
			return null;
		} finally {
			if ($ldapConn !== null) {
				$this->ldap->unbind($ldapConn);
			}
		}
	}

	/**
	 * The URL comes from a certificate that anyone may have issued, so the same
	 * local access rules of the HTTP client of Nextcloud apply to the host and
	 * to every address it resolves to.
	 *
	 * @psalm-taint-escape ssrf
	 */
	private function getAllowedAddress(string $host): ?string {
		if (!$this->remoteHostValidator->isValid($host)) {
			return null;
		}
		$addresses = $this->ldap->resolveHost($host);
		foreach ($addresses as $address) {
			if (!$this->remoteHostValidator->isValid($address)) {
				return null;
			}
		}
		$address = $addresses[0] ?? null;
		return $address !== null && str_contains($address, ':') ? '[' . $address . ']' : $address;
	}
}
