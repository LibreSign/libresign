<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;

final class FooterPolicyResolver {
	private ?File $resolvedFile = null;
	private string $resolvedValue = '';

	public function __construct(
		private FileMapper $files,
		private PolicyService $policies,
	) {
	}

	public function valueFor(File $file): string {
		if ($this->resolvedFile !== $file) {
			$storedFooter = FooterPolicyValue::getSnapshotEffectiveValue($file);
			$this->resolvedValue = $storedFooter !== null && FileStatusService::isPolicySnapshotFrozen($file, $this->files->findEnvelope($file))
				? $storedFooter
				: (string)$this->policies->resolve(FooterPolicy::KEY)->getEffectiveValue();
			$this->resolvedFile = $file;
		}

		return $this->resolvedValue;
	}
}
