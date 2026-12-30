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
	public const string JAVA_VERSION = '21.0.8+9';
	private const string JAVA_SHA256 = '968c283e104059dae86ea1d670672a80170f27a39529d815843ec9c1f0fa2a03:f499e2d5c596fd531c8427b2fb207c9eeabed783adad32aeed64b03dd476a231:f54f6e2a907c4aef95ce6d7388474c6d5d87ae87899dd309561672bcfda9121e:f495749fce8d8974323f30428c1183168f90592dc90bb94c96edab33ffccc94e';

	// Digest order: amd64, arm64.
	// renovate: datasource=custom.cfssl depName=cloudflare/cfssl
	public const string CFSSL_VERSION = '1.7.2';
	private const string CFSSL_SHA256 = '1b48416f782180ba3b9bb5ac5be2612a430008d0455a108149db26b0a94ad200:2cac637448ff67eb4d81a8305ada466fa5fb14c4ec1eef6d31794722c3f1860c';

	// renovate: datasource=custom.jsignpdf depName=intoolswetrust/jsignpdf
	public const string JSIGNPDF_VERSION = '3.2.1';
	private const string JSIGNPDF_SHA256 = '519ef80502efbc349db62a256f8cd8d4e0c4fbe57984856adb2eed66cebd43b4';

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
