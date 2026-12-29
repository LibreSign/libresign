<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Service\CertificatePolicyService;
use OCA\Libresign\Tests\Integration\AppDataTestCase;

final class CertificatePolicyServiceTest extends AppDataTestCase {
	public function testNewPolicyReplacesThePreviousOne(): void {
		$service = \OCP\Server::get(CertificatePolicyService::class);
		$fixtures = __DIR__ . '/../../fixtures/pdfs/';

		try {
			foreach (['small_valid.pdf', 'small_valid-signed.pdf', 'small_valid.pdf'] as $policy) {
				$service->updateFile($fixtures . $policy);

				$this->assertSame(file_get_contents($fixtures . $policy), $service->getFile()->getContent());
			}
		} finally {
			$service->deleteFile();
		}

		$this->assertSame('', $service->getCps());
	}
}
