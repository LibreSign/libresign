<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Install;

use OCA\Libresign\Exception\LibresignException;

/** Pinned upstream SHA-256 checksums for the managed, versioned release artifacts. */
final class DependencyReleaseChecksums {
	// Verified against the published SHA-256 sums and GitHub release asset digests.
	// When updating a dependency, verify its new artifact names and hashes together.
	private const array SHA256 = [
		// https://github.com/adoptium/temurin21-binaries/releases/tag/jdk-21.0.8%2B9
		'OpenJDK21U-jre_x64_linux_hotspot_21.0.8_9.tar.gz' => '968c283e104059dae86ea1d670672a80170f27a39529d815843ec9c1f0fa2a03',
		'OpenJDK21U-jre_x64_alpine-linux_hotspot_21.0.8_9.tar.gz' => 'f499e2d5c596fd531c8427b2fb207c9eeabed783adad32aeed64b03dd476a231',
		'OpenJDK21U-jre_aarch64_linux_hotspot_21.0.8_9.tar.gz' => 'f54f6e2a907c4aef95ce6d7388474c6d5d87ae87899dd309561672bcfda9121e',
		'OpenJDK21U-jre_aarch64_alpine-linux_hotspot_21.0.8_9.tar.gz' => 'f495749fce8d8974323f30428c1183168f90592dc90bb94c96edab33ffccc94e',
		// https://github.com/cloudflare/cfssl/releases/tag/v1.7.0
		'cfssl_1.7.0_linux_amd64' => '0f35f42860362c109da24acb16f87e1857f005dfc4b531693993e74433209424',
		'cfssl_1.7.0_linux_arm64' => 'ff898d779d3b59c18013a82d30586778318e5dabad9b9955d6e99c4068aad119',
		// https://github.com/intoolswetrust/jsignpdf/releases/tag/JSignPdf_3_1_0
		'jsignpdf-3.1.0-minimal.zip' => 'd1b4b1b2a40c5617b009b40b427047ad77b41e6d3ea367f84ea34035cd35263d',
	];

	public static function sha256(string $artifact): string {
		return self::SHA256[$artifact] ?? throw new LibresignException(
			'No pinned SHA-256 checksum is available for ' . $artifact . '. Update the dependency checksum manifest before installing this release.',
		);
	}
}
