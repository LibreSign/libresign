<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Crl;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\CertificateEngineType;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

class GeneratedCrlStorageService {
	private const string STORAGE_ROOT = 'generated_crl';
	private const string GENERATED_CRL_FILE = 'crl.der';
	private const string METADATA_FILE = 'meta.json';

	public function __construct(
		private IAppDataFactory $appDataFactory,
	) {
	}

	public function getScopeKey(string $instanceId, int $generation, string $engineType): string {
		$normalizedEngineType = $this->normalizeEngineType($engineType)->value;

		return implode('/', [
			$instanceId,
			(string)$generation,
			$normalizedEngineType,
		]);
	}

	public function read(string $instanceId, int $generation, string $engineType): ?string {
		try {
			$scopeFolder = $this->getScopeFolder($this->getScopeRelativePath($instanceId, $generation, $engineType));
		} catch (NotFoundException) {
			return null;
		}

		if (!$scopeFolder instanceof ISimpleFolder) {
			return null;
		}

		if (!$scopeFolder->fileExists(self::GENERATED_CRL_FILE)) {
			return null;
		}

		return $scopeFolder->getFile(self::GENERATED_CRL_FILE)->getContent();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function readMetadata(string $instanceId, int $generation, string $engineType): ?array {
		try {
			$scopeFolder = $this->getScopeFolder($this->getScopeRelativePath($instanceId, $generation, $engineType));
		} catch (NotFoundException) {
			return null;
		}

		if (!$scopeFolder instanceof ISimpleFolder) {
			return null;
		}

		if (!$scopeFolder->fileExists(self::METADATA_FILE)) {
			return null;
		}

		$rawMetadata = $scopeFolder->getFile(self::METADATA_FILE)->getContent();
		$decoded = json_decode($rawMetadata, true);
		if (!is_array($decoded)) {
			return null;
		}

		return $decoded;
	}

	public function getMTime(string $instanceId, int $generation, string $engineType): ?int {
		try {
			$scopeFolder = $this->getScopeFolder($this->getScopeRelativePath($instanceId, $generation, $engineType));
		} catch (NotFoundException) {
			return null;
		}

		if (!$scopeFolder instanceof ISimpleFolder) {
			return null;
		}

		if (!$scopeFolder->fileExists(self::GENERATED_CRL_FILE)) {
			return null;
		}

		return $scopeFolder->getFile(self::GENERATED_CRL_FILE)->getMTime();
	}

	/**
	 * @param array<string, mixed> $metadata
	 */
	public function write(string $instanceId, int $generation, string $engineType, string $crlDer, array $metadata = []): void {
		$relativePath = $this->getScopeRelativePath($instanceId, $generation, $engineType);
		$scopeFolder = $this->ensureFolderExists($relativePath);
		if (!$scopeFolder instanceof ISimpleFolder) {
			return;
		}

		// Use the SimpleFS API directly: it is the correct abstraction for AppData
		// writes and avoids low-level Nextcloud VFS cache inconsistencies that can
		// occur with wrapped storages (e.g. Files_Trashbin) on atomic rename paths.
		$this->writeFileWithSimpleFolder($scopeFolder, self::GENERATED_CRL_FILE, $crlDer);

		if ($metadata !== []) {
			$this->writeFileWithSimpleFolder(
				$scopeFolder,
				self::METADATA_FILE,
				json_encode($metadata, JSON_THROW_ON_ERROR),
			);
		}
	}

	public function delete(string $instanceId, int $generation, string $engineType): void {
		try {
			$scopeFolder = $this->getScopeFolder($this->getScopeRelativePath($instanceId, $generation, $engineType));
		} catch (NotFoundException) {
			// Nothing persisted for this scope yet.
			return;
		}

		if (!$scopeFolder instanceof ISimpleFolder) {
			return;
		}

		$scopeFolder->delete();
	}

	/**
	 * Mark the persisted CRL as stale without deleting the DER content.
	 *
	 * Sets refreshDate to a past value so `isPersistedGeneratedCrlFresh()` returns
	 * false, triggering a background regeneration on the next request that needs the
	 * CRL. Concurrent requests can still read the existing (slightly outdated) DER
	 * via the `isReusable` path, preventing cold-start delays after each revocation.
	 */
	public function markStale(string $instanceId, int $generation, string $engineType): void {
		try {
			$scopeFolder = $this->getScopeFolder($this->getScopeRelativePath($instanceId, $generation, $engineType));
		} catch (NotFoundException) {
			return;
		}

		if (!$scopeFolder instanceof ISimpleFolder) {
			return;
		}

		$meta = $this->readMetadata($instanceId, $generation, $engineType) ?? [];
		$meta['refreshDate'] = '1970-01-01';
		try {
			$this->writeFileWithSimpleFolder($scopeFolder, self::METADATA_FILE, json_encode($meta, JSON_THROW_ON_ERROR));
		} catch (\Exception) {
			// Write failure is non-critical: the CRL DER is still available for
			// concurrent requests and will be fully refreshed on the next request
			// that sees isFresh=false (by mtime fallback) or on the next daily cron.
		}
	}

	private function getScopeRelativePath(string $instanceId, int $generation, string $engineType): string {
		return self::STORAGE_ROOT . '/' . $this->getScopeKey($instanceId, $generation, $engineType);
	}

	private function ensureFolderExists(string $relativePath): ?ISimpleFolder {
		$folder = $this->getAppDataRootFolder();
		if (!$folder instanceof ISimpleFolder) {
			return null;
		}

		foreach (explode('/', trim($relativePath, '/')) as $segment) {
			if ($segment === '') {
				continue;
			}

			try {
				$folder = $folder->getFolder($segment);
			} catch (NotFoundException) {
				$folder = $folder->newFolder($segment);
			}
		}

		return $folder;
	}

	private function getScopeFolder(string $relativePath): ?ISimpleFolder {
		$folder = $this->getAppDataRootFolder();
		if (!$folder instanceof ISimpleFolder) {
			return null;
		}

		foreach (explode('/', trim($relativePath, '/')) as $segment) {
			if ($segment === '') {
				continue;
			}

			$folder = $folder->getFolder($segment);
		}

		return $folder;
	}

	private function getAppDataRootFolder(): ?ISimpleFolder {
		try {
			return $this->appDataFactory->get(Application::APP_ID)->getFolder('/');
		} catch (\TypeError $exception) {
			if (!$this->isKnownAppDataBootstrapFailure($exception)) {
				throw $exception;
			}

			return null;
		}
	}

	private function writeFileWithSimpleFolder(ISimpleFolder $folder, string $fileName, string $content): void {
		if ($folder->fileExists($fileName)) {
			$folder->getFile($fileName)->putContent($content);
			return;
		}

		$folder->newFile($fileName, $content);
	}

	private function isKnownAppDataBootstrapFailure(\TypeError $exception): bool {
		return str_contains($exception->getMessage(), 'OC\\Files\\Cache\\Scanner::$connection');
	}

	private function normalizeEngineType(string $engineType): CertificateEngineType {
		$normalizedEngineType = CertificateEngineType::tryFromValue($engineType);
		if (!$normalizedEngineType instanceof CertificateEngineType) {
			throw new \InvalidArgumentException("Invalid engine type: $engineType");
		}

		return $normalizedEngineType;
	}
}
