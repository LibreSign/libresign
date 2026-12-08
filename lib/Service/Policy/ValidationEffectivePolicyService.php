<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy;

use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\SignatureRejectionPolicy;

final class ValidationEffectivePolicyService {
	public function __construct(
		private PolicyService $policyService,
	) {
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function appendEffectivePolicies(array $payload, bool $includeFrozenRejectionPolicies = false): array {
		$effectivePolicies = $this->getPublicValidationEffectivePolicies($payload, $includeFrozenRejectionPolicies);
		$payload = $this->removePolicySnapshots($payload);
		$payload['effective_policies'] = $effectivePolicies;

		return $payload;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{policies: array<string, array<string, mixed>>}
	 */
	public function getPublicValidationEffectivePolicies(array $payload, bool $includeFrozenRejectionPolicies = false): array {
		$requesterUserId = $this->extractRequesterUserId($payload);
		$resolvedPolicyStates = $requesterUserId !== null
			? $this->policyService->resolveKnownPolicyStatesForUserIdWithoutUserScope($requesterUserId)
			: $this->policyService->resolveKnownPolicyStates();

		$resolvedPolicyStates = $this->preferPolicySnapshotWhenAvailable($resolvedPolicyStates, $payload);

		$policies = $this->projectPublicValidationPolicies($resolvedPolicyStates);
		if ($includeFrozenRejectionPolicies) {
			$policies = array_merge(
				$policies,
				$this->projectFrozenRejectionPolicies($payload),
			);
		}

		return [
			'policies' => $policies,
		];
	}

	/**
	 * Project only the signer-facing frozen rejection settings from the document snapshot.
	 *
	 * Never falls back to live administrative policies so existing requests keep the exact
	 * rules frozen when the request was saved or sent.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, array<string, mixed>>
	 */
	private function projectFrozenRejectionPolicies(array $payload): array {
		$snapshot = $this->findRejectionPolicySnapshot($payload);
		if ($snapshot === null) {
			return [];
		}

		$projected = [];
		foreach ([SignatureRejectionPolicy::KEY_ENABLED, SignatureRejectionPolicy::KEY_COMMENT_MODE] as $policyKey) {
			$entry = $snapshot[$policyKey] ?? null;
			if (is_array($entry) && array_key_exists('effectiveValue', $entry)) {
				$projected[$policyKey] = [
					'policyKey' => $policyKey,
					'effectiveValue' => $entry['effectiveValue'],
				];
			}
		}

		return $projected;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<array-key, mixed>|null
	 */
	private function findRejectionPolicySnapshot(array $payload): ?array {
		$topLevel = $this->extractPolicySnapshotFromMetadata($payload['metadata'] ?? null);
		if ($topLevel !== null && $this->hasRejectionKeys($topLevel)) {
			return $topLevel;
		}

		$files = $payload['files'] ?? null;
		if (is_array($files)) {
			foreach ($files as $child) {
				if (!is_array($child)) {
					continue;
				}
				$childSnapshot = $this->extractPolicySnapshotFromMetadata($child['metadata'] ?? null);
				if ($childSnapshot !== null && $this->hasRejectionKeys($childSnapshot)) {
					return $childSnapshot;
				}
			}
		}

		return null;
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	private function extractPolicySnapshotFromMetadata(mixed $metadata): ?array {
		if (!is_array($metadata)) {
			return null;
		}

		$policySnapshot = $metadata['policy_snapshot'] ?? null;

		return is_array($policySnapshot) ? $policySnapshot : null;
	}

	/**
	 * @param array<array-key, mixed> $policySnapshot
	 */
	private function hasRejectionKeys(array $policySnapshot): bool {
		return array_key_exists(SignatureRejectionPolicy::KEY_ENABLED, $policySnapshot)
			|| array_key_exists(SignatureRejectionPolicy::KEY_COMMENT_MODE, $policySnapshot);
	}

	/**
	 * @param array<string, array<string, mixed>> $resolvedPolicyStates
	 * @return array<string, array<string, mixed>>
	 */
	private function projectPublicValidationPolicies(array $resolvedPolicyStates): array {
		$legalInformation = $resolvedPolicyStates[LegalInformationPolicy::KEY] ?? null;
		if (!is_array($legalInformation)) {
			return [];
		}

		$effectiveValue = $legalInformation['effectiveValue'] ?? null;
		if (!is_string($effectiveValue)) {
			return [];
		}

		return [
			LegalInformationPolicy::KEY => [
				'policyKey' => LegalInformationPolicy::KEY,
				'effectiveValue' => $effectiveValue,
			],
		];
	}

	/**
	 * @param array<array-key, mixed> $payload
	 * @return array<array-key, mixed>
	 */
	private function removePolicySnapshots(array $payload): array {
		unset($payload['policy_snapshot']);

		foreach ($payload as $key => $value) {
			if (is_array($value)) {
				$payload[$key] = $this->removePolicySnapshots($value);
			}
		}

		return $payload;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function extractRequesterUserId(array $payload): ?string {
		$requestedBy = $payload['requested_by'] ?? null;
		if (!is_array($requestedBy)) {
			return null;
		}

		$userId = $requestedBy['userId'] ?? null;
		if (!is_string($userId)) {
			return null;
		}

		$userId = trim($userId);

		return $userId !== '' ? $userId : null;
	}

	/**
	 * @param array<string, array<string, mixed>> $resolvedPolicyStates
	 * @param array<string, mixed> $payload
	 * @return array<string, array<string, mixed>>
	 */
	private function preferPolicySnapshotWhenAvailable(array $resolvedPolicyStates, array $payload): array {
		$metadata = $payload['metadata'] ?? null;
		if (!is_array($metadata)) {
			return $resolvedPolicyStates;
		}

		$policySnapshot = $metadata['policy_snapshot'] ?? null;
		if (!is_array($policySnapshot)) {
			return $resolvedPolicyStates;
		}

		$legalInformationSnapshot = $policySnapshot[LegalInformationPolicy::KEY] ?? null;
		if (!is_array($legalInformationSnapshot)) {
			return $resolvedPolicyStates;
		}

		$effectiveValue = $legalInformationSnapshot['effectiveValue'] ?? null;
		$sourceScope = $legalInformationSnapshot['sourceScope'] ?? null;
		if (!is_string($effectiveValue) || !is_string($sourceScope)) {
			return $resolvedPolicyStates;
		}

		$resolvedPolicyStates[LegalInformationPolicy::KEY] = array_merge(
			$resolvedPolicyStates[LegalInformationPolicy::KEY] ?? [
				'policyKey' => LegalInformationPolicy::KEY,
				'effectiveValue' => '',
				'inheritedValue' => null,
				'sourceScope' => 'system',
				'visible' => true,
				'editableByCurrentActor' => false,
				'allowedValues' => [],
				'canSaveAsUserDefault' => false,
				'canUseAsRequestOverride' => false,
				'preferenceWasCleared' => false,
				'blockedBy' => null,
				'groupCount' => 0,
				'userCount' => 0,
				'everyoneCount' => 0,
			],
			[
				'policyKey' => LegalInformationPolicy::KEY,
				'effectiveValue' => $effectiveValue,
				'sourceScope' => $sourceScope,
			],
		);

		return $resolvedPolicyStates;
	}
}
