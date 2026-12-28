<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Provider\LegalInformation\FilePolicy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\AbstractFilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCP\AppFramework\Http;
use OCP\IUser;

class LegalInformationFilePolicyApplier extends AbstractFilePolicyApplier {

	#[\Override]
	public function apply(FileEntity $file, array $data): void {
		$user = ($data['userManager'] ?? null) instanceof IUser ? $data['userManager'] : null;
		if ($this->inheritFrozenEnvelopeSnapshot($file, LegalInformationPolicy::KEY)) {
			$this->assertFrozenLegalInformationIsKept($file, $data);
			return;
		}

		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUser(LegalInformationPolicy::KEY, $user, $requestOverrides)
			: $this->policyService->resolveForUser(LegalInformationPolicy::KEY, $user, $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$this->storePolicySnapshot($file, $resolvedPolicy);
	}

	#[\Override]
	public function sync(FileEntity $file, array $data): void {
		if ($this->isPolicySnapshotFrozen($file, LegalInformationPolicy::KEY)) {
			$this->assertFrozenLegalInformationIsKept($file, $data);
			return;
		}

		$requestOverrides = $this->getOverrides($data);
		$activeContext = $this->extractActiveContext($data);
		$resolvedPolicy = $activeContext === null
			? $this->policyService->resolveForUserId(LegalInformationPolicy::KEY, $file->getUserId(), $requestOverrides)
			: $this->policyService->resolveForUserId(LegalInformationPolicy::KEY, $file->getUserId(), $requestOverrides, $activeContext);
		$this->assertOverrideAllowed($requestOverrides, $resolvedPolicy);
		$metadataBeforeUpdate = $file->getMetadata() ?? [];
		$this->storePolicySnapshot($file, $resolvedPolicy);
		$metadataChanged = ($file->getMetadata() ?? []) !== $metadataBeforeUpdate;

		if ($metadataChanged) {
			$this->fileService->update($file);
		}
	}

	#[\Override]
	public function supportsCoreFlowSync(): bool {
		return false;
	}

	/** @return array<string, string> */
	private function getOverrides(array $data): array {
		return $this->extractSinglePolicyOverride($data, LegalInformationPolicy::KEY);
	}

	/** @param array<string, string> $requestOverrides */
	private function assertOverrideAllowed(array $requestOverrides, ResolvedPolicy $resolvedPolicy): void {
		$this->assertRequestOverrideAllowed($requestOverrides, $resolvedPolicy, 'Legal information override is blocked by %s.');
	}

	/**
	 * A frozen request keeps the legal information it was sent with. A client may
	 * still send that same text along an unrelated update, which changes nothing.
	 */
	private function assertFrozenLegalInformationIsKept(FileEntity $file, array $data): void {
		$submittedValue = $this->extractSubmittedPolicyValue($data, LegalInformationPolicy::KEY);
		if ($submittedValue === null) {
			return;
		}

		// The resolver answers with arrays, so the text travels wrapped in one.
		$normalize = static fn (mixed $value): array => ['text' => is_scalar($value) ? (string)$value : ''];
		// Validation shows the text each document stores, so that is the one to
		// keep. An envelope stores none and answers with the one of its documents.
		$ownEntry = $this->readSnapshotEntry($file, LegalInformationPolicy::KEY);
		$storedText = $ownEntry === null
			? $this->findFrozenSnapshotValue($file, LegalInformationPolicy::KEY, $normalize)
			: $normalize($ownEntry['effectiveValue']);
		if ($storedText !== null && is_scalar($submittedValue) && (string)$submittedValue === $storedText['text']) {
			return;
		}

		throw new LibresignException(
			// TRANSLATORS Error shown when someone tries to change the legal information of a document after the signing flow already started.
			$this->l10n?->t('The legal information cannot be changed after the signing flow has started.')
				?? 'The legal information cannot be changed after the signing flow has started.',
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}
}
