<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\FilePolicy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\AbstractFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicyValue;
use OCP\AppFramework\Http;
use OCP\IUser;

class IdentificationDocumentsFilePolicyApplier extends AbstractFilePolicyApplier {

	#[\Override]
	public function apply(FileEntity $file, array $data): void {
		$user = ($data['userManager'] ?? null) instanceof IUser ? $data['userManager'] : null;
		if ($this->inheritFrozenEnvelopeSnapshot($file, IdentificationDocumentsPolicy::KEY)) {
			$this->assertFrozenIdentificationDocumentsAreKept($file, $data);
			return;
		}

		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUser(IdentificationDocumentsPolicy::KEY, $user, $requestOverrides)
			: $this->policyService->resolveForUser(IdentificationDocumentsPolicy::KEY, $user, $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$this->storeIdentificationDocumentsPolicySnapshot($file, $resolvedPolicy);
	}

	#[\Override]
	public function sync(FileEntity $file, array $data): void {
		if ($this->isPolicySnapshotFrozen($file, IdentificationDocumentsPolicy::KEY)) {
			$this->assertFrozenIdentificationDocumentsAreKept($file, $data);
			return;
		}

		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUserId(IdentificationDocumentsPolicy::KEY, $file->getUserId(), $requestOverrides)
			: $this->policyService->resolveForUserId(IdentificationDocumentsPolicy::KEY, $file->getUserId(), $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$metadataBeforeUpdate = $file->getMetadata() ?? [];
		$this->storeIdentificationDocumentsPolicySnapshot($file, $resolvedPolicy);
		$metadataChanged = ($file->getMetadata() ?? []) !== $metadataBeforeUpdate;

		if ($metadataChanged) {
			$this->fileService->update($file);
		}
	}

	#[\Override]
	public function supportsCoreFlowSync(): bool {
		return true;
	}

	/** @return array<string, array{enabled: bool, approvers: list<string>}> */
	private function getOverrides(array $data): array {
		return $this->extractSinglePolicyOverride(
			$data,
			IdentificationDocumentsPolicy::KEY,
			static fn (mixed $value): array => IdentificationDocumentsPolicyValue::normalize($value, false),
		);
	}

	/** @param array<string, mixed> $requestOverrides */
	private function assertOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy): void {
		$this->assertRequestOverrideAllowed($requestOverrides, $resolvedPolicy, 'Identification documents flow override is blocked by %s.');
	}

	/**
	 * A frozen request keeps the identification documents requirement it was sent
	 * with. A client may still send that same value along an unrelated update,
	 * which changes nothing.
	 */
	private function assertFrozenIdentificationDocumentsAreKept(FileEntity $file, array $data): void {
		$submittedValue = $this->extractSubmittedPolicyValue($data, IdentificationDocumentsPolicy::KEY);
		if ($submittedValue === null) {
			return;
		}

		$storedValue = $this->findFrozenSnapshotValue(
			$file,
			IdentificationDocumentsPolicy::KEY,
			static fn (mixed $value): array => IdentificationDocumentsPolicyValue::normalize($value, false),
		);
		if ($storedValue !== null && IdentificationDocumentsPolicyValue::normalize($submittedValue, false) === $storedValue) {
			return;
		}

		throw new LibresignException(
			// TRANSLATORS Error shown when someone tries to change whether signers must submit identification documents after the signing flow already started.
			$this->l10n?->t('The identification documents flow cannot be changed after the signing flow has started.')
				?? 'The identification documents flow cannot be changed after the signing flow has started.',
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}

	private function storeIdentificationDocumentsPolicySnapshot(FileEntity $file, ResolvedPolicy $resolvedPolicy): void {
		parent::storePolicySnapshot(
			$file,
			$resolvedPolicy,
			IdentificationDocumentsPolicyValue::normalize($resolvedPolicy->getEffectiveValue(), false),
		);
	}
}
