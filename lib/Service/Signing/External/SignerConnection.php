<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\RequestMetadataService;

final class SignerConnection {
	public function __construct(
		private PolicyService $policies,
		private RequestMetadataService $requestMetadata,
		private SignRequestMapper $signRequests,
	) {
	}

	public function record(SignRequest $signRequest): void {
		if (!$this->policies->resolve(CollectMetadataPolicy::KEY)->getEffectiveValue()) {
			return;
		}
		$connection = array_filter($this->requestMetadata->collectMetadata(), static fn (?string $value): bool => $value !== null && $value !== '');
		if ($connection !== []) {
			$signRequest->setMetadata($this->signRequests->mergeMetadata($signRequest->getId(), $connection));
		}
	}
}
