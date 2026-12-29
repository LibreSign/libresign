<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\Policy\Contract\IFilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\PolicyProviders;
use OCA\Libresign\Service\Policy\Provider\Signature\FilePolicy\SignatureFlowFilePolicyApplier;
use OCP\IL10N;

class FilePolicyApplier {
	/** @var list<IFilePolicyApplier> */
	private readonly array $appliers;

	public function __construct(
		private readonly PolicyService $policyService,
		private readonly FileService $fileService,
		private readonly IL10N $l10n,
		private readonly FileMapper $fileMapper,
	) {
		$this->appliers = $this->discoverAppliers();
	}

	/**
	 * Apply all policies to a freshly built FileEntity before the first insert.
	 */
	public function applyAll(FileEntity $file, array $data): void {
		foreach ($this->appliers as $applier) {
			$applier->apply($file, $data);
		}
	}

	/**
	 * Re-evaluate and persist signing-critical file policies on an existing file.
	 * Use this when updating a file located by UUID.
	 *
	 * Once the request is frozen every policy takes part, so that none of them
	 * silently ignores a value that differs from the stored one.
	 */
	public function syncCoreFlowPolicies(FileEntity $file, array $data): void {
		$isFrozen = FileStatusService::isPolicySnapshotFrozen($file, $this->fileMapper->findEnvelope($file));
		foreach ($this->appliers as $applier) {
			if ($isFrozen || $applier->supportsCoreFlowSync()) {
				$applier->sync($file, $data);
			}
		}
	}

	/**
	 * Resolve only the signing order policy of a file. A new envelope needs it
	 * before its signers are added; its other policies live on its documents.
	 */
	public function syncSignatureFlow(FileEntity $file, array $data): void {
		foreach ($this->appliers as $applier) {
			if ($applier instanceof SignatureFlowFilePolicyApplier) {
				$applier->sync($file, $data);
			}
		}
	}

	/**
	 * Re-evaluate and persist all three policies on an existing file.
	 * Use this when updating a file located by node ID.
	 */
	public function syncAllPolicies(FileEntity $file, array $data): void {
		foreach ($this->appliers as $applier) {
			$applier->sync($file, $data);
		}
	}

	/** @return list<IFilePolicyApplier> */
	private function discoverAppliers(): array {
		$appliers = [];
		$discoveredApplierClasses = [];

		foreach (PolicyProviders::BY_KEY as $providerClass) {
			$applierClass = $this->buildFileApplierClassFromProvider($providerClass);
			if ($applierClass === null || !class_exists($applierClass)) {
				continue;
			}

			// A provider that answers for several policy keys is listed once per
			// key, and one applier owns all of them: building it again per key
			// would run the same file policy several times on every request.
			if (isset($discoveredApplierClasses[$applierClass])) {
				continue;
			}

			$discoveredApplierClasses[$applierClass] = true;

			// The file mapper is an optional extra: an applier that needs it declares
			// a fourth constructor parameter, every other applier simply ignores it.
			$instance = new $applierClass($this->policyService, $this->fileService, $this->l10n, $this->fileMapper);
			if (!$instance instanceof IFilePolicyApplier) {
				continue;
			}

			$appliers[] = $instance;
		}

		return $appliers;
	}

	/** @param class-string $providerClass */
	private function buildFileApplierClassFromProvider(string $providerClass): ?string {
		$lastSeparator = strrpos($providerClass, '\\');
		if ($lastSeparator === false) {
			return null;
		}

		$namespace = substr($providerClass, 0, $lastSeparator);
		$shortName = substr($providerClass, $lastSeparator + 1);
		$baseName = str_ends_with($shortName, 'Policy')
			? substr($shortName, 0, -strlen('Policy'))
			: $shortName;

		return $namespace . '\\FilePolicy\\' . $baseName . 'FilePolicyApplier';
	}
}
