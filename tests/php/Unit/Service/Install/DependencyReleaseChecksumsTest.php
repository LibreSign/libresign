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
	public function testEverySupportedArtifactHasADistinctValidSha256(): void {
		$artifacts = [];
		foreach (['x64', 'aarch64'] as $architecture) {
			foreach (['linux', 'alpine-linux'] as $distro) {
				$artifacts[] = sprintf('OpenJDK21U-jre_%s_%s_hotspot_%s.tar.gz', $architecture, $distro, str_replace('+', '_', DependencyReleaseChecksums::JAVA_VERSION));
			}
		}
		foreach (['amd64', 'arm64'] as $architecture) {
			$artifacts[] = 'cfssl_' . DependencyReleaseChecksums::CFSSL_VERSION . '_linux_' . $architecture;
		}
		$artifacts[] = 'jsignpdf-' . DependencyReleaseChecksums::JSIGNPDF_VERSION . '-minimal.zip';
		$hashes = [];
		foreach ($artifacts as $artifact) {
			$hash = DependencyReleaseChecksums::sha256($artifact);
			$this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash, $artifact);
			$hashes[] = $hash;
		}
		$this->assertCount(count($artifacts), array_unique($hashes));
	}

	public function testUnknownReleaseCannotBeInstalledWithoutPinnedChecksum(): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('No pinned SHA-256 checksum is available for jsignpdf-99.0.0-minimal.zip');
		DependencyReleaseChecksums::sha256('jsignpdf-99.0.0-minimal.zip');
	}
}
