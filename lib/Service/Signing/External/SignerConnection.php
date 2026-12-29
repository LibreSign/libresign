<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\RequestMetadataService;

final class SignerConnection {
	public function __construct(
		private PolicyService $policies,
		private RequestMetadataService $requestMetadata,
	) {
	}

	/** @return array<string, string> */
	public function collect(): array {
		if (!$this->policies->resolve(CollectMetadataPolicy::KEY)->getEffectiveValue()) {
			return [];
		}
		return array_filter($this->requestMetadata->collectMetadata(), static fn (?string $value): bool => $value !== null && $value !== '');
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @param array<string, string> $connection
	 * @return array<string, mixed>
	 */
	public static function apply(array $metadata, array $connection): array {
		unset($metadata['remote-address'], $metadata['user-agent']);
		return $metadata + array_intersect_key($connection, ['remote-address' => true, 'user-agent' => true]);
	}
}
