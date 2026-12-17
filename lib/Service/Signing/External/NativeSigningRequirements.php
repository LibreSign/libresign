<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;

final class NativeSigningRequirements {
	public function __construct(
		private FileElementMapper $elements,
		private SignerGeolocationPolicyService $geolocation,
	) {
	}

	public function requiredFor(AuthorizedRequest $request): bool {
		if ($request->file->isEnvelope() || $request->file->hasParent()) {
			return true;
		}
		if ($this->geolocation->getFrozenRequirement($request->signRequest) === SignerGeolocationMode::REQUIRED) {
			return true;
		}
		return $this->elements->getByFileIdAndSignRequestId($request->file->getId(), $request->signRequest->getId()) !== [];
	}
}
