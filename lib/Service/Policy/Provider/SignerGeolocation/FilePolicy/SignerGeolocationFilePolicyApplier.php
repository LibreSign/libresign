<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\SignerGeolocation\FilePolicy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\AbstractFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicyValue;
use OCP\AppFramework\Http;
use OCP\IUser;

class SignerGeolocationFilePolicyApplier extends AbstractFilePolicyApplier {

	#[\Override]
	public function apply(FileEntity $file, array $data): void {
		if ($this->inheritFrozenEnvelopeSnapshot($file, SignerGeolocationPolicy::KEY)) {
			$this->assertFrozenGeolocationIsKept($file, $data);
			return;
		}

		$user = ($data['userManager'] ?? null) instanceof IUser ? $data['userManager'] : null;
		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUser(SignerGeolocationPolicy::KEY, $user, $requestOverrides)
			: $this->policyService->resolveForUser(SignerGeolocationPolicy::KEY, $user, $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$this->storeSignerGeolocationPolicySnapshot($file, $resolvedPolicy);
	}

	#[\Override]
	public function sync(FileEntity $file, array $data): void {
		if ($this->isPolicySnapshotFrozen($file, SignerGeolocationPolicy::KEY)) {
			$this->assertFrozenGeolocationIsKept($file, $data);
			return;
		}

		if ($this->hasSnapshot($file)) {
			return;
		}

		if ($file->isEnvelope()) {
			return;
		}

		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUserId(SignerGeolocationPolicy::KEY, $file->getUserId(), $requestOverrides)
			: $this->policyService->resolveForUserId(SignerGeolocationPolicy::KEY, $file->getUserId(), $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$metadataBeforeUpdate = $file->getMetadata() ?? [];
		$this->storeSignerGeolocationPolicySnapshot($file, $resolvedPolicy);
		$metadataChanged = ($file->getMetadata() ?? []) !== $metadataBeforeUpdate;

		if ($metadataChanged) {
			$this->fileService->update($file);
		}
	}

	#[\Override]
	public function supportsCoreFlowSync(): bool {
		return true;
	}

	/** @return array<string, array{mode: string}> */
	private function getOverrides(array $data): array {
		return $this->extractSinglePolicyOverride(
			$data,
			SignerGeolocationPolicy::KEY,
			static fn (mixed $value): array => SignerGeolocationPolicyValue::normalize($value),
		);
	}

	/** @param array<string, mixed> $requestOverrides */
	private function assertOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy): void {
		$this->assertRequestOverrideAllowed($requestOverrides, $resolvedPolicy, 'Signer geolocation flow override is blocked by %s.');
	}

	/**
	 * A frozen request keeps the device location requirement it was sent with,
	 * which is the requirement and not any location collected from a signer. An
	 * envelope stores it on its documents. A client may still send the stored
	 * value along an unrelated update, which changes nothing.
	 */
	private function assertFrozenGeolocationIsKept(FileEntity $file, array $data): void {
		$submittedValue = $this->extractSubmittedPolicyValue($data, SignerGeolocationPolicy::KEY);
		if ($submittedValue === null) {
			return;
		}

		$storedValue = $this->findFrozenSnapshotValue($file, SignerGeolocationPolicy::KEY, SignerGeolocationPolicyValue::normalize(...));
		if ($storedValue !== null && SignerGeolocationPolicyValue::normalize($submittedValue) === $storedValue) {
			return;
		}

		throw new LibresignException(
			// TRANSLATORS Error shown when someone tries to change whether the signer's device location is requested after the signing flow already started.
			$this->l10n?->t('The device-reported location cannot be changed after the signing flow has started.')
				?? 'The device-reported location cannot be changed after the signing flow has started.',
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}

	private function storeSignerGeolocationPolicySnapshot(FileEntity $file, ResolvedPolicy $resolvedPolicy): void {
		parent::storePolicySnapshot(
			$file,
			$resolvedPolicy,
			SignerGeolocationPolicyValue::normalize($resolvedPolicy->getEffectiveValue()),
		);
	}

	private function hasSnapshot(FileEntity $file): bool {
		$metadata = $file->getMetadata() ?? [];
		$policySnapshot = $metadata['policy_snapshot'] ?? null;
		if (!is_array($policySnapshot)) {
			return false;
		}

		$entry = $policySnapshot[SignerGeolocationPolicy::KEY] ?? null;
		return is_array($entry) && array_key_exists('effectiveValue', $entry);
	}
}
