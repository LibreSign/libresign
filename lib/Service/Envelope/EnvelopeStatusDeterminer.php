<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Envelope;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;

class EnvelopeStatusDeterminer {
	/**
	 * A signer who rejected will not sign, so the envelope is over once everybody
	 * else signed: complete when at least one signature was applied, canceled when
	 * every signer rejected.
	 *
	 * @param FileEntity[] $childFiles
	 * @param array<int, array> $signRequestsMap
	 * @param list<SignRequest> $rootRequests
	 */
	public function determineStatus(array $childFiles, array $signRequestsMap, array $rootRequests = []): int {
		$totalSignRequests = 0;
		$signedSignRequests = 0;
		$rejectedSignRequests = 0;
		$hasPendingPublication = self::hasUnfinishedRootRequests($rootRequests);

		foreach ($childFiles as $childFile) {
			$signRequests = $signRequestsMap[$childFile->getId()] ?? [];

			foreach ($signRequests as $signRequest) {
				if ($signRequest->isObserver()) {
					continue;
				}

				$totalSignRequests++;

				if ($signRequest->hasPendingSignaturePublication($childFile)) {
					$hasPendingPublication = true;
				}
				if ($signRequest->getSigned()) {
					$signedSignRequests++;
				} elseif ($signRequest->getStatusEnum() === SignRequestStatus::REJECTED) {
					$rejectedSignRequests++;
				}
			}
		}

		if ($totalSignRequests === 0) {
			return FileStatus::DRAFT->value;
		}

		if (!$hasPendingPublication && $signedSignRequests + $rejectedSignRequests === $totalSignRequests) {
			return $signedSignRequests > 0
				? FileStatus::SIGNED->value
				: FileStatus::CANCELED->value;
		}

		if ($signedSignRequests === 0) {
			return FileStatus::ABLE_TO_SIGN->value;
		}

		return FileStatus::PARTIAL_SIGNED->value;
	}

	/** @param list<SignRequest> $requests */
	public static function hasUnfinishedRootRequests(array $requests): bool {
		foreach ($requests as $request) {
			if (!$request->isObserver()
				&& ($request->hasPendingSignaturePublication()
					|| ($request->getSigned() === null && $request->getStatusEnum() !== SignRequestStatus::REJECTED))) {
				return true;
			}
		}
		return false;
	}

}
