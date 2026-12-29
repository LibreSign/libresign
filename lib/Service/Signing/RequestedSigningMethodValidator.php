<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCP\AppFramework\Http;
use OCP\IL10N;

class RequestedSigningMethodValidator {
	public function __construct(
		private ExperimentalFeaturesService $experimentalFeatures,
		private IntegrationAccess $integrationAccess,
		private NativeSigningRequirements $nativeRequirements,
		private IL10N $l10n,
	) {
	}

	public function assertCanRequire(File $file, SignRequest $signRequest, RequestedSigningMethod $requested): void {
		if ($requested === RequestedSigningMethod::LIBRESIGN) {
			return;
		}
		if ($this->isAlreadySaved($signRequest, $requested)) {
			if ($requested === RequestedSigningMethod::EXTERNAL_CERTIFICATE
				&& $this->nativeRequirements->requiredRegardlessOfVisibleSignature($file, $signRequest)) {
				throw $this->cannotRequire();
			}
			return;
		}
		if (!$this->experimentalFeatures->isEnabled()
			|| !$signRequest->getParticipantRoleEnum()->canSign()
			|| $this->nativeRequirements->requiredRegardlessOfVisibleSignature($file, $signRequest)
			|| ($requested === RequestedSigningMethod::EXTERNAL_CERTIFICATE && $this->nativeRequirements->requiredFor($file, $signRequest))
			|| !$this->integrationAccess->ownerPolicyAllows($file)) {
			throw $this->cannotRequire();
		}
	}

	private function cannotRequire(): LibresignException {
		return new LibresignException(
			// TRANSLATORS Error shown to the person requesting signatures who asked a signer to sign with a certificate from an external signing service, which this signer or document cannot do.
			$this->l10n->t('This signer cannot be asked to sign with a certificate from an external signing service.'),
			Http::STATUS_UNPROCESSABLE_ENTITY,
		);
	}

	public function assertCanHaveVisibleSignature(SignRequest $signRequest, FileElement $fileElement): void {
		if (RequestedSigningMethod::forRequest($signRequest) === RequestedSigningMethod::EXTERNAL_CERTIFICATE
			&& $this->nativeRequirements->requiredOncePlaced($fileElement, $signRequest)) {
			throw new LibresignException(
				// TRANSLATORS Error shown to the person requesting signatures who places a second visible signature for a signer that must sign with a certificate from an external signing service, which can add only one.
				$this->l10n->t('A signer who must sign with a certificate from an external signing service can have only one visible signature.'),
				Http::STATUS_UNPROCESSABLE_ENTITY,
			);
		}
	}

	private function isAlreadySaved(SignRequest $signRequest, RequestedSigningMethod $requested): bool {
		$metadata = $signRequest->getMetadata() ?? [];
		return ($metadata[RequestedSigningMethod::METADATA_KEY] ?? null) === $requested->value;
	}
}
