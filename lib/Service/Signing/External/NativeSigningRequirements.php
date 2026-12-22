<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;

final class NativeSigningRequirements {
	private const MAX_EXTERNAL_VISIBLE_SIGNATURES = 1;

	public function __construct(
		private FileElementMapper $elements,
		private SignerGeolocationPolicyService $geolocation,
	) {
	}

	public function requiredFor(File $file, SignRequest $signRequest): bool {
		return $this->requiredRegardlessOfVisibleSignature($file, $signRequest)
			|| $this->countVisibleSignatures($file, $signRequest) > self::MAX_EXTERNAL_VISIBLE_SIGNATURES;
	}

	public function requiredRegardlessOfVisibleSignature(File $file, SignRequest $signRequest): bool {
		return $file->isEnvelope()
			|| $file->hasParent()
			|| $this->geolocation->getFrozenRequirement($signRequest) === SignerGeolocationMode::REQUIRED;
	}

	public function hasVisibleSignature(File $file, SignRequest $signRequest): bool {
		return $this->countVisibleSignatures($file, $signRequest) > 0;
	}

	private function countVisibleSignatures(File $file, SignRequest $signRequest): int {
		return count($this->elements->getByFileIdAndSignRequestId($file->getId(), $signRequest->getId()));
	}
}
