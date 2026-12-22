<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCP\IUser;

final class SignerIdentity {
	public function __construct(
		private SubjectAlternativeNameService $subjectAlternativeNames,
		private IdentifyMethodService $identifyMethods,
	) {
	}

	public function commonName(array $certificateData): string {
		return self::displayValue($certificateData['subject']['CN'] ?? '');
	}

	public function email(array $certificateData, ?IUser $user, ?SignRequest $signRequest): ?string {
		$certificateEmail = $this->subjectAlternativeNames->extractEmailFromCertificate($certificateData);
		if (!empty($certificateEmail)) {
			return $certificateEmail;
		}
		$accountEmail = $user?->getEMailAddress();
		if (!empty($accountEmail)) {
			return $accountEmail;
		}
		if ($signRequest === null) {
			return $accountEmail;
		}
		$identifyMethod = $this->identifyMethods->getIdentifiedMethod($signRequest->getId());
		return $identifyMethod->getName() === IdentifyMethodService::IDENTIFY_EMAIL
			? $identifyMethod->getEntity()->getIdentifierValue()
			: $accountEmail;
	}

	public static function displayValue(mixed $certificateField): string {
		if (!is_array($certificateField)) {
			return $certificateField === null ? '' : (string)$certificateField;
		}
		$flattened = [];
		array_walk_recursive($certificateField, static function (mixed $item) use (&$flattened): void {
			if ($item !== null) {
				$flattened[] = (string)$item;
			}
		});
		return implode(', ', array_filter(
			$flattened,
			static fn (string $item): bool => !preg_match('/^account:\s*/i', $item),
		));
	}
}
