<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\Provider\Drivers\Csc;

use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\Response;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\CurlHttpClient;
use PHPUnit\Framework\TestCase;

final class CscHttpContractTest extends TestCase {
	private const string PINNED_CERTIFICATE_SHA256 = '0000000000000000000000000000000000000000000000000000000000000000';

	private static MockWebServer $server;

	public static function setUpBeforeClass(): void {
		self::$server = new MockWebServer();
		self::$server->start();
	}

	public static function tearDownAfterClass(): void {
		self::$server->stop();
	}

	public function testRealHttpDiscoveryUsesCscPostPaths(): void {
		self::$server->setResponseOfPath('/csc/v1/info', new Response('{"specs":"1.0.4.0"}'));
		self::$server->setResponseOfPath('/csc/v1/credentials/list', new Response('{"credentialIDs":[]}'));
		$adapter = CscIntegration::forSyntheticLab(new CurlHttpClient(), self::$server->getServerRoot(), self::PINNED_CERTIFICATE_SHA256);
		$this->assertSame([], $adapter->certificates());
		$last = self::$server->getLastRequest();
		$this->assertInstanceOf(\donatj\MockWebServer\RequestInfo::class, $last);
		$this->assertSame('POST', $last->getRequestMethod());
		$this->assertSame('/csc/v1/credentials/list', $last->getRequestUri());
	}

	public function testUnsupportedCscVersionFails(): void {
		self::$server->setResponseOfPath('/csc/v1/info', new Response('{"specs":"2.2.0.0"}'));
		$this->expectException(SignerException::class);
		CscIntegration::forSyntheticLab(new CurlHttpClient(), self::$server->getServerRoot(), self::PINNED_CERTIFICATE_SHA256)->certificates();
	}

	public function testMalformedJsonFails(): void {
		self::$server->setResponseOfPath('/csc/v1/info', new Response('not-json'));
		$this->expectException(SignerException::class);
		CscIntegration::forSyntheticLab(new CurlHttpClient(), self::$server->getServerRoot(), self::PINNED_CERTIFICATE_SHA256)->certificates();
	}

	public function testHttp302IsNotFollowed(): void {
		self::$server->setResponseOfPath('/csc/v1/info', new Response('', ['Location' => 'http://127.0.0.1:1/private'], 302));
		$this->expectException(SignerException::class);
		$this->expectExceptionMessage('HTTP 302');
		CscIntegration::forSyntheticLab(new CurlHttpClient(), self::$server->getServerRoot(), self::PINNED_CERTIFICATE_SHA256)->certificates();
	}
}
