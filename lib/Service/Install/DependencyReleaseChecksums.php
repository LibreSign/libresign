<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Install;

use OCA\Libresign\Exception\LibresignException;

/** Managed releases and their pinned SHA-256 checksums, updated together by Renovate. */
final class DependencyReleaseChecksums {
	// Digest order: x64 Linux, x64 Alpine, aarch64 Linux, aarch64 Alpine.
	// renovate: datasource=custom.temurin21 depName=adoptium/temurin21-binaries
	public const string JAVA_VERSION = '21.0.13.1+2';
	private const string JAVA_SHA256 = '18f44fab9065217f3ba61d0eef8a7b5f3c3713aa7293001b0d4ac10ede3850f0:72835f41a468ae949fc058f8ec6a73d303ca3e5ea165621e08aacb36bb537bba:52bc58323d9266538a6361a3cf8365fc1186dd9510d7f33f623681c4aabb7e72:0236751150c82f1ef91be8cc32a36091a95e97650285fea848f2bb82311e5da7';

	// Digest order: amd64, arm64.
	// renovate: datasource=custom.cfssl depName=cloudflare/cfssl
	public const string CFSSL_VERSION = '1.7.2';
	private const string CFSSL_SHA256 = '1b48416f782180ba3b9bb5ac5be2612a430008d0455a108149db26b0a94ad200:2cac637448ff67eb4d81a8305ada466fa5fb14c4ec1eef6d31794722c3f1860c';

	// renovate: datasource=custom.jsignpdf depName=intoolswetrust/jsignpdf
	public const string JSIGNPDF_VERSION = '3.3.0';
	private const string JSIGNPDF_SHA256 = '9061379000534f30f6b06d7d2d12a68e07953c5303156f0b6167aced3d950d5b';

	public static function sha256(string $artifact): string {
		$javaVersion = str_replace('+', '_', self::JAVA_VERSION);
		$javaHashes = explode(':', self::JAVA_SHA256);
		$cfsslHashes = explode(':', self::CFSSL_SHA256);
		if (count($javaHashes) !== 4 || count($cfsslHashes) !== 2) {
			throw new LibresignException('The managed dependency checksum manifest is incomplete.');
		}
		$checksums = array_combine([
			'OpenJDK21U-jre_x64_linux_hotspot_' . $javaVersion . '.tar.gz',
			'OpenJDK21U-jre_x64_alpine-linux_hotspot_' . $javaVersion . '.tar.gz',
			'OpenJDK21U-jre_aarch64_linux_hotspot_' . $javaVersion . '.tar.gz',
			'OpenJDK21U-jre_aarch64_alpine-linux_hotspot_' . $javaVersion . '.tar.gz',
			'cfssl_' . self::CFSSL_VERSION . '_linux_amd64',
			'cfssl_' . self::CFSSL_VERSION . '_linux_arm64',
			'jsignpdf-' . self::JSIGNPDF_VERSION . '-minimal.zip',
		], [
			...$javaHashes,
			...$cfsslHashes,
			self::JSIGNPDF_SHA256,
		]);
		$hash = $checksums[$artifact] ?? null;
		if ($hash === null || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
			throw new LibresignException(
				'No pinned SHA-256 checksum is available for ' . $artifact . '. Update the dependency checksum manifest before installing this release.',
			);
		}
		return $hash;
	}
}
