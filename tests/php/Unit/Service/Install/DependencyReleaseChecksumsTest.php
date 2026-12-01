<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Install;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Install\DependencyReleaseChecksums;
use PHPUnit\Framework\TestCase;

final class DependencyReleaseChecksumsTest extends TestCase {
	public function testUnknownReleaseCannotBeInstalledWithoutPinnedChecksum(): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('No pinned SHA-256 checksum is available for jsignpdf-99.0.0-minimal.zip');
		DependencyReleaseChecksums::sha256('jsignpdf-99.0.0-minimal.zip');
	}
}
