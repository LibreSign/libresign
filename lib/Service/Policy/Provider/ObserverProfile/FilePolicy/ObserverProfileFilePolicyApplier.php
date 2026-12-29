<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\ObserverProfile\FilePolicy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\AbstractFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicyValue;
use OCP\AppFramework\Http;
use OCP\IUser;

final class ObserverProfileFilePolicyApplier extends AbstractFilePolicyApplier {
	#[\Override]
	public function apply(FileEntity $file, array $data): void {
		$user = ($data['userManager'] ?? null) instanceof IUser ? $data['userManager'] : null;
		$requestOverrides = $this->extractSinglePolicyOverride(
			$data,
			ObserverProfilePolicy::KEY,
			ObserverProfilePolicyValue::normalize(...),
		);
		if ($this->inheritFrozenEnvelopeSnapshot($file, ObserverProfilePolicy::KEY)) {
			$this->assertFrozenObserverProfileIsKept($file, $data);
			return;
		}

		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUser(ObserverProfilePolicy::KEY, $user, $requestOverrides)
			: $this->policyService->resolveForUser(ObserverProfilePolicy::KEY, $user, $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$this->storeObserverProfilePolicySnapshot($file, $resolvedPolicy);
	}

	#[\Override]
	public function sync(FileEntity $file, array $data): void {
		// A request saved before the observer profile was stored has no value to
		// keep, so it still adopts the live policy below. An envelope that stores
		// none of its own keeps the value its documents store.
		if ($this->isPolicySnapshotFrozen($file, ObserverProfilePolicy::KEY)
			&& $this->findFrozenObserverProfile($file) !== null
		) {
			$this->assertFrozenObserverProfileIsKept($file, $data);
			return;
		}

		if (!$this->requestContainsObserver($data)) {
			return;
		}

		if (ObserverProfilePolicyValue::getSnapshotEffectiveValue($file) === true) {
			return;
		}

		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUserId(ObserverProfilePolicy::KEY, $file->getUserId(), [])
			: $this->policyService->resolveForUserId(ObserverProfilePolicy::KEY, $file->getUserId(), [], $activeContext);
		if (!ObserverProfilePolicyValue::normalize($resolvedPolicy->getEffectiveValue())) {
			return;
		}

		$metadataBeforeUpdate = $file->getMetadata() ?? [];
		$this->storeObserverProfilePolicySnapshot($file, $resolvedPolicy);
		if (($file->getMetadata() ?? []) !== $metadataBeforeUpdate) {
			$this->fileService->update($file);
		}
	}

	#[\Override]
	public function supportsCoreFlowSync(): bool {
		return true;
	}

	/** @param array<string, mixed> $requestOverrides */
	private function assertOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy): void {
		$this->assertRequestOverrideAllowed($requestOverrides, $resolvedPolicy, 'Observer profile override is blocked by %s.');
	}

	/**
	 * A frozen request keeps the observer profile it was sent with, so it neither
	 * accepts another value nor an observer it was not sent with, whatever the
	 * live policy now allows. A client may still send the stored value along an
	 * unrelated update, which changes nothing.
	 */
	private function assertFrozenObserverProfileIsKept(FileEntity $file, array $data): void {
		$storedValue = $this->findFrozenObserverProfile($file);
		$submittedValue = $this->extractSubmittedPolicyValue($data, ObserverProfilePolicy::KEY);
		if (($submittedValue === null || ObserverProfilePolicyValue::normalize($submittedValue) === $storedValue)
			&& ($storedValue === true || !$this->requestContainsObserver($data))
		) {
			return;
		}

		throw new LibresignException(
			// TRANSLATORS Error shown when someone tries to change the observer profile of a request, or to add an observer to a request that was sent without it, after the signing flow already started.
			$this->l10n?->t('The observer profile cannot be changed after the signing flow has started.')
				?? 'The observer profile cannot be changed after the signing flow has started.',
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}

	private function findFrozenObserverProfile(FileEntity $file): ?bool {
		$stored = $this->findFrozenSnapshotValue(
			$file,
			ObserverProfilePolicy::KEY,
			static fn (mixed $value): array => ['enabled' => ObserverProfilePolicyValue::normalize($value)],
		);
		return $stored['enabled'] ?? null;
	}

	private function storeObserverProfilePolicySnapshot(FileEntity $file, ResolvedPolicy $resolvedPolicy): void {
		parent::storePolicySnapshot(
			$file,
			$resolvedPolicy,
			ObserverProfilePolicyValue::normalize($resolvedPolicy->getEffectiveValue()),
		);
	}

	/** @param array<string, mixed> $data */
	private function requestContainsObserver(array $data): bool {
		$signers = $data['signers'] ?? null;
		if (!is_array($signers)) {
			return false;
		}

		foreach ($signers as $signer) {
			if (!is_array($signer)) {
				continue;
			}

			$roleValue = $signer['participantRole'] ?? ParticipantRole::SIGNER->value;
			if ($roleValue === ParticipantRole::OBSERVER->value) {
				return true;
			}
		}

		return false;
	}
}
