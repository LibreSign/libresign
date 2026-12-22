<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
use OCA\Libresign\Service\Signature\TimestampOptionsFactory;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\DocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\DocumentTimestampApplier;
use OCP\IAppConfig;

trait SyntheticTimestamps {
	private string $timestampUrl = '';

	private function timestamper(?SyntheticTimestampAuthority $authority = null, ?DocumentTimestampApplierInterface $applier = null): DocumentTimestamper {
		$policyService = $this->createMock(PolicyService::class);
		$policyService->method('resolve')->willReturnCallback(
			fn (): ResolvedPolicy => (new ResolvedPolicy())->setEffectiveValue(TsaPolicyValue::encode(['url' => $this->timestampUrl])),
		);
		$applier ??= $authority === null ? new DocumentTimestampApplier() : new DocumentTimestampApplier(timestampTokenProvider: $authority);
		return new DocumentTimestamper(new TimestampOptionsFactory($policyService, $this->createMock(IAppConfig::class)), $applier);
	}
}
