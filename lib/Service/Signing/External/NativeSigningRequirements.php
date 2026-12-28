<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;

final class NativeSigningRequirements {
	private const int MAX_EXTERNAL_VISIBLE_SIGNATURES = 1;

	public function __construct(
		private FileElementMapper $elements,
		private SignerGeolocationPolicyService $geolocation,
	) {
	}

	public function requiredFor(File $file, SignRequest $signRequest): bool {
		return $this->requiredRegardlessOfVisibleSignature($file, $signRequest)
			|| count($this->visibleSignatures($file->getId(), $signRequest)) > self::MAX_EXTERNAL_VISIBLE_SIGNATURES;
	}

	public function requiredRegardlessOfVisibleSignature(File $file, SignRequest $signRequest): bool {
		return $file->isEnvelope()
			|| $file->hasParent()
			|| $this->geolocation->getFrozenRequirement($signRequest) === SignerGeolocationMode::REQUIRED;
	}

	public function requiredOncePlaced(FileElement $placed, SignRequest $signRequest): bool {
		$others = array_filter(
			$this->elements->getByFileIdAndSignRequestId($placed->getFileId(), $signRequest->getId(), forUpdate: true),
			static fn (FileElement $existing): bool => $existing->getId() !== $placed->getId(),
		);
		return count($others) + 1 > self::MAX_EXTERNAL_VISIBLE_SIGNATURES;
	}

	/** @return FileElement[] */
	private function visibleSignatures(int $fileId, SignRequest $signRequest): array {
		return $this->elements->getByFileIdAndSignRequestId($fileId, $signRequest->getId());
	}
}
