<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCP\IAppConfig;

final class TimestampOptionsFactory {
	public function __construct(
		private PolicyService $policyService,
		private IAppConfig $appConfig,
	) {
	}

	public function create(): ?TimestampOptionsDto {
		$settings = TsaPolicyValue::decode($this->policyService->resolve(TsaPolicy::KEY)->getEffectiveValue());
		if (empty($settings['url'])) {
			return null;
		}
		$username = null;
		$password = null;
		if ($settings['auth_type'] === 'basic') {
			$username = $settings['username'] ?: null;
			$password = $this->appConfig->getValueString(Application::APP_ID, TsaPolicy::PASSWORD_APP_CONFIG_KEY, '') ?: null;
		}
		return new TimestampOptionsDto(
			tsaUrl: $settings['url'],
			hashAlgorithm: $settings['hash_algorithm'],
			username: $username,
			password: $password,
			policyOid: $settings['policy_oid'] ?: null,
		);
	}
}
