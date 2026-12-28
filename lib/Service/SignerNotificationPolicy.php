<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\SignRequestStatus;

class SignerNotificationPolicy {
	/**
	 * @param array<string, mixed> $signer Signer data with email, account or signRequestId key
	 * @param array<string, SignRequest[]> $signRequestIndex Indexed by identifierKey:identifierValue and by signRequestId:ID
	 * @return array{code:string, params:array}|null
	 */
	public function getValidationError(array $signer, array $signRequestIndex): ?array {
		// Dispatch matches any identifier in the entry, including an account alongside an email.
		$matchingSignRequests = [];
		foreach ($signer as $key => $value) {
			if (is_string($value)) {
				foreach ($signRequestIndex[$key . ':' . $value] ?? [] as $request) {
					$matchingSignRequests[] = $request;
				}
			}
		}
		if ($matchingSignRequests === []) {
			return [
				'code' => 'not_requested',
				'params' => [$signer['email'] ?? $signer['account'] ?? $signer['signRequestId'] ?? ''],
			];
		}

		foreach ($matchingSignRequests as $signRequest) {
			if ($signRequest->getSigned() !== null) {
				return [
					'code' => 'already_signed',
					'params' => [$signRequest->getDisplayName()],
				];
			}
		}

		// Same rule as notifying one participant: only people who can sign now,
		// or observers. Not those whose signing order is not reached yet, nor
		// those who rejected.
		foreach ($matchingSignRequests as $signRequest) {
			if (!in_array($signRequest->getStatusEnum(), [SignRequestStatus::ABLE_TO_SIGN, SignRequestStatus::OBSERVING], true)) {
				return [
					'code' => 'not_waiting',
					'params' => [],
				];
			}
		}

		return null;
	}
}
