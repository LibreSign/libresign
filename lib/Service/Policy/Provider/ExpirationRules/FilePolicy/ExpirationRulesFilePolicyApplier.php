<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\ExpirationRules\FilePolicy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\AbstractFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\MaximumValidityPolicyValue;
use OCP\AppFramework\Http;
use OCP\IUser;

/**
 * Stores the maximum validity resolved for the requester on the request, so a
 * sent request keeps the value it was sent with when the policy changes later.
 *
 * Only maximum_validity is stored. renewal_interval limits how long a signer's
 * session stays open between actions, and expiry_in_days is the validity of
 * signer certificates; neither belongs to the request.
 */
final class ExpirationRulesFilePolicyApplier extends AbstractFilePolicyApplier {
	private const string KEY = ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY;

	#[\Override]
	public function apply(FileEntity $file, array $data): void {
		$user = ($data['userManager'] ?? null) instanceof IUser ? $data['userManager'] : null;
		$requestOverrides = $this->getOverrides($data);
		if ($this->inheritFrozenEnvelopeSnapshot($file, self::KEY)) {
			$this->assertFrozenValueIsKept($file, $requestOverrides);
			return;
		}

		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUser(self::KEY, $user, $requestOverrides)
			: $this->policyService->resolveForUser(self::KEY, $user, $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$this->storeMaximumValidity($file, $resolvedPolicy);
	}

	#[\Override]
	public function sync(FileEntity $file, array $data): void {
		$requestOverrides = $this->getOverrides($data);
		if ($this->isPolicySnapshotFrozen($file, self::KEY)) {
			$this->assertFrozenValueIsKept($file, $requestOverrides);
			return;
		}

		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUserId(self::KEY, $file->getUserId(), $requestOverrides)
			: $this->policyService->resolveForUserId(self::KEY, $file->getUserId(), $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$metadataBeforeUpdate = $file->getMetadata() ?? [];
		$this->storeMaximumValidity($file, $resolvedPolicy);
		if (($file->getMetadata() ?? []) !== $metadataBeforeUpdate) {
			$this->fileService->update($file);
		}
	}

	#[\Override]
	public function supportsCoreFlowSync(): bool {
		return true;
	}

	/** @return array<string, int> */
	private function getOverrides(array $data): array {
		return $this->extractSinglePolicyOverride($data, self::KEY, MaximumValidityPolicyValue::normalize(...));
	}

	/** @param array<string, int> $requestOverrides */
	private function assertOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy): void {
		$this->assertRequestOverrideAllowed($requestOverrides, $resolvedPolicy, 'Maximum validity override is blocked by %s.');
	}

	/**
	 * A sent request keeps its maximum validity. A client may still send the
	 * same value along an unrelated update, which changes nothing.
	 *
	 * @param array<string, int> $requestOverrides
	 */
	private function assertFrozenValueIsKept(FileEntity $file, array $requestOverrides): void {
		if (!array_key_exists(self::KEY, $requestOverrides)) {
			return;
		}

		$stored = $this->findFrozenSnapshotValue($file, self::KEY, MaximumValidityPolicyValue::wrap(...))['seconds'] ?? null;
		// For a legacy request, compare a resubmitted override with the requester's
		// current setting without storing it. Opening the link still uses runtime policy.
		$stored ??= MaximumValidityPolicyValue::normalize(
			$this->policyService->resolveForUserId(self::KEY, $file->getUserId())->getEffectiveValue(),
		);
		if ($stored === $requestOverrides[self::KEY]) {
			return;
		}

		throw new LibresignException(
			// TRANSLATORS Error shown when someone tries to change how long a signing request stays valid after the signing flow already started.
			$this->l10n->t('The maximum validity cannot be changed after the signing flow has started.'),
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}

	private function storeMaximumValidity(FileEntity $file, ResolvedPolicy $resolvedPolicy): void {
		$this->storePolicySnapshot(
			$file,
			$resolvedPolicy,
			MaximumValidityPolicyValue::normalize($resolvedPolicy->getEffectiveValue()),
		);
	}
}
