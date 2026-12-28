<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
use OCA\Libresign\Service\Signature\TimestampOptionsFactory;
use OCA\Libresign\Service\TsaValidationService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\DocumentTimestampApplierInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\ProcessRunnerInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\DocumentTimestampApplier;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\ShellProcessRunner;
use OCP\IAppConfig;

trait SyntheticTimestamps {
	private string $timestampUrl = '';
	private bool $timestampHostUnknown = false;

	private function timestamper(?SyntheticTimestampAuthority $authority = null, ?DocumentTimestampApplierInterface $applier = null, ProcessRunnerInterface $processRunner = new ShellProcessRunner()): DocumentTimestamper {
		$policyService = $this->createMock(PolicyService::class);
		$policyService->method('resolve')->willReturnCallback(
			fn (): ResolvedPolicy => (new ResolvedPolicy())->setEffectiveValue(TsaPolicyValue::encode(['url' => $this->timestampUrl])),
		);
		$configuration = $this->createMock(TsaValidationService::class);
		$configuration->method('validateConfiguration')->willReturnCallback(function (): void {
			if ($this->timestampHostUnknown) {
				throw new LibresignException('Synthetic timestamp host is unknown');
			}
		});
		$applier ??= $authority instanceof \OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestampAuthority ? new DocumentTimestampApplier(timestampTokenProvider: $authority) : new DocumentTimestampApplier();
		return new DocumentTimestamper(new TimestampOptionsFactory($policyService, $this->createMock(IAppConfig::class)), $configuration, $applier, $processRunner);
	}
}
