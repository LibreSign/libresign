<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Crl;

use OCA\Libresign\Service\Crl\CrlRevocationChecker;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Anyone can upload a PDF to the validation, so the addresses inside its
 * certificate must not make the server reach its own network.
 */
final class CrlDownloadLocalAccessTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('localAddresses')]
	public function testValidationDoesNotConnectToLocalAddresses(string $host): void {
		$server = stream_socket_server('tcp://127.0.0.1:0');
		$port = substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

		$privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
		$request = openssl_csr_new(['commonName' => 'Signer'], $privateKey);
		openssl_x509_export(openssl_csr_sign($request, null, $privateKey, 1), $certificate);

		Server::get(CrlRevocationChecker::class)->validate(['http://' . $host . ':' . $port . '/ca.crl'], $certificate);

		$this->assertFalse(@stream_socket_accept($server, 0), 'No connection may reach a local address');
	}

	public static function localAddresses(): array {
		return [
			'loopback address' => ['127.0.0.1'],
			'loopback name' => ['localhost'],
		];
	}
}
