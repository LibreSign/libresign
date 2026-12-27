<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileService;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\Policy\Contract\IFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCP\IL10N;

abstract class AbstractFilePolicyApplier implements IFilePolicyApplier {
	public function __construct(
		protected readonly PolicyService $policyService,
		protected readonly FileService $fileService,
		protected readonly ?IL10N $l10n = null,
		protected readonly ?FileMapper $fileMapper = null,
	) {
	}

	/**
	 * @param array{policyActiveContext?: array<string,mixed>} $data
	 * @return array{type: string, id: string}|null
	 */
	protected function extractActiveContext(array $data): ?array {
		if (!isset($data['policyActiveContext']) || !is_array($data['policyActiveContext'])) {
			return null;
		}

		$type = $data['policyActiveContext']['type'] ?? null;
		$id = $data['policyActiveContext']['id'] ?? null;
		if (!is_string($type) || !is_string($id) || $type === '' || $id === '') {
			return null;
		}

		return [
			'type' => $type,
			'id' => $id,
		];
	}

	/**
	 * @param callable(mixed):mixed|null $normalizer
	 * @return array<string, mixed>
	 */
	protected function extractSinglePolicyOverride(array $data, string $policyKey, ?callable $normalizer = null): array {
		if (!isset($data['policyOverrides']) || !is_array($data['policyOverrides']) || !array_key_exists($policyKey, $data['policyOverrides'])) {
			return [];
		}

		$value = $data['policyOverrides'][$policyKey];
		if ($normalizer !== null) {
			$value = $normalizer($value);
		}

		return [$policyKey => $value];
	}

	/** @param array<string, mixed> $requestOverrides */
	protected function assertRequestOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy, string $message): void {
		if ($requestOverrides === [] || $resolvedPolicy->canUseAsRequestOverride()) {
			return;
		}

		$blockedBy = $resolvedPolicy->getBlockedBy() ?? $resolvedPolicy->getSourceScope();
		$translatedMessage = $this->l10n instanceof IL10N
			// TRANSLATORS Error shown when a signature-request setting is blocked by a higher-level LibreSign policy. The placeholder receives the scope that blocked the override.
			? $this->l10n->t($message, [$blockedBy])
			: vsprintf($message, [$blockedBy]);

		throw new LibresignException($translatedMessage, 422);
	}

	/**
	 * Whether the request no longer accepts new values for these policies.
	 *
	 * A request freezes the first time it enters the signing flow and stays
	 * frozen if it later returns to DRAFT, and a document freezes with its
	 * envelope. A request saved before the freeze was recorded has no marker, so
	 * it is frozen while its status says it was sent.
	 */
	protected function isPolicySnapshotFrozen(FileEntity $file, string $policyKey, string ...$otherPolicyKeys): bool {
		$this->assertStoredOnRequest($policyKey, ...$otherPolicyKeys);

		return FileStatusService::isPolicySnapshotFrozen($file, $this->fileMapper?->findEnvelope($file));
	}

	/**
	 * Gives a new document of an envelope that already entered the signing flow the
	 * values the envelope froze, instead of the current policy configuration.
	 *
	 * The envelope answers first and the oldest document that stored the policy
	 * answers otherwise (the mapper lists documents by id), which is the order
	 * {@see FrozenFilePolicySnapshotResolver} uses for the geolocation policies.
	 * Nothing is
	 * written, and false is returned, unless every policy has a stored value, so
	 * that the caller resolves the policies normally.
	 */
	protected function inheritFrozenEnvelopeSnapshot(FileEntity $file, string $policyKey, string ...$otherPolicyKeys): bool {
		$this->assertStoredOnRequest($policyKey, ...$otherPolicyKeys);

		$envelope = $this->fileMapper?->findEnvelope($file);
		if (!$envelope instanceof FileEntity || !FileStatusService::isPolicySnapshotFrozen($envelope)) {
			return false;
		}

		$documents = null;
		$entries = [];
		foreach ([$policyKey, ...$otherPolicyKeys] as $key) {
			$entry = $this->readSnapshotEntry($envelope, $key);
			if ($entry === null) {
				$documents ??= $this->getDocumentsOldestFirst($envelope);
				foreach ($documents as $document) {
					$entry = $this->readSnapshotEntry($document, $key);
					if ($entry !== null) {
						break;
					}
				}
			}
			if ($entry === null) {
				return false;
			}
			$entries[$key] = $entry;
		}

		$metadata = $file->getMetadata() ?? [];
		foreach ($entries as $key => $entry) {
			$metadata['policy_snapshot'][$key] = [
				'effectiveValue' => $entry['effectiveValue'],
				'sourceScope' => $entry['sourceScope'] ?? null,
			];
		}
		$file->setMetadata($metadata);

		return true;
	}

	/**
	 * The value a frozen request stores for a policy, resolved with
	 * {@see FrozenFilePolicySnapshotResolver}: an envelope that stores none of its
	 * own answers with the value kept on its documents.
	 *
	 * @template T of array<string, mixed>
	 * @param \Closure(mixed): T $normalizeEffectiveValue
	 * @return T|null
	 */
	protected function findFrozenSnapshotValue(FileEntity $file, string $policyKey, \Closure $normalizeEffectiveValue): ?array {
		if ($this->fileMapper instanceof FileMapper) {
			return (new FrozenFilePolicySnapshotResolver($this->fileMapper, $policyKey, $normalizeEffectiveValue))->findSnapshot($file);
		}

		$entry = $this->readSnapshotEntry($file, $policyKey);
		return $entry === null ? null : $normalizeEffectiveValue($entry['effectiveValue']);
	}

	/**
	 * The raw value the request submitted for a policy, null when it submitted
	 * none, so that the frozen checks see a value before any normalization turns
	 * a missing one into a default.
	 */
	protected function extractSubmittedPolicyValue(array $data, string $policyKey): mixed {
		$policyOverrides = $data['policyOverrides'] ?? null;
		return is_array($policyOverrides) ? ($policyOverrides[$policyKey] ?? null) : null;
	}

	/** @return array<string, mixed>|null */
	protected function readSnapshotEntry(FileEntity $file, string $policyKey): ?array {
		$entry = ($file->getMetadata() ?? [])['policy_snapshot'][$policyKey] ?? null;
		return is_array($entry) && array_key_exists('effectiveValue', $entry) ? $entry : null;
	}

	/** @return list<FileEntity> */
	private function getDocumentsOldestFirst(FileEntity $envelope): array {
		$envelopeId = $envelope->getId();
		if ($envelopeId === null || !$this->fileMapper instanceof FileMapper) {
			return [];
		}

		return $this->fileMapper->getChildrenFiles($envelopeId);
	}

	private function assertStoredOnRequest(string ...$policyKeys): void {
		foreach ($policyKeys as $policyKey) {
			if ($this->policyService->getRequestLifecycle($policyKey) !== PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT) {
				throw new \LogicException(sprintf('The %s policy is not stored on the request, so it cannot be frozen.', $policyKey));
			}
		}
	}

	protected function storePolicySnapshot(FileEntity $file, ResolvedPolicy $resolvedPolicy, mixed $effectiveValue = null): void {
		$metadata = $file->getMetadata() ?? [];
		$policySnapshot = $metadata['policy_snapshot'] ?? [];
		$policySnapshot[$resolvedPolicy->getPolicyKey()] = [
			'effectiveValue' => $effectiveValue ?? $resolvedPolicy->getEffectiveValue(),
			'sourceScope' => $resolvedPolicy->getSourceScope(),
		];
		$metadata['policy_snapshot'] = $policySnapshot;
		$file->setMetadata($metadata);
	}
}
