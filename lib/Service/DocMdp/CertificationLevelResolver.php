<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\DocMdp;

use OCA\Libresign\Db\File;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Signature\ExistingSignatures;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificationLevel;

final class CertificationLevelResolver {
	public function __construct(
		private ConfigService $currentConfiguration,
	) {
	}

	public static function storedLevel(File $file, ?File $envelope): ?DocMdpLevel {
		$policySnapshot = ($file->getMetadata() ?? [])['policy_snapshot'] ?? null;
		if (!is_array($policySnapshot) || !array_key_exists(DocMdpPolicy::KEY, $policySnapshot)) {
			return null;
		}
		return FileStatusService::isPolicySnapshotFrozen($file, $envelope) ? $file->getDocmdpLevelEnum() : null;
	}

	public function resolve(?DocMdpLevel $storedLevel, string $pdfContent): ?CertificationLevel {
		$level = $storedLevel;
		if (!$level instanceof \OCA\Libresign\Enum\DocMdpLevel && $this->currentConfiguration->isEnabled()) {
			$level = $this->currentConfiguration->getLevel();
		}
		if (!$level instanceof \OCA\Libresign\Enum\DocMdpLevel || !$level->isCertifying() || ExistingSignatures::areIn($pdfContent)) {
			return null;
		}
		return CertificationLevel::fromInt($level->value);
	}
}
