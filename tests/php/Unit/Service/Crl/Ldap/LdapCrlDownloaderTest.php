<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Crl\Ldap;

use OC\Net\HostnameClassifier;
use OC\Net\IpAddressClassifier;
use OC\Security\RemoteHostValidator;
use OCA\Libresign\Service\Crl\Ldap\ILdapConnection;
use OCA\Libresign\Service\Crl\Ldap\LdapCrlDownloader;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LdapCrlDownloaderTest extends TestCase {
	private LoggerInterface&MockObject $logger;
	private ICacheFactory&MockObject $cacheFactory;
	private ICache&MockObject $cache;
	private ILdapConnection&MockObject $ldap;
	private LdapCrlDownloader $downloader;

	/** Reusable fake LDAP connection handle (any object will do). */
	private object $fakeConn;

	/** @var list<string> */
	private array $addresses = ['93.184.215.14'];

	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cache = $this->createMock(ICache::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')->willReturn($this->cache);
		$this->ldap = $this->createMock(ILdapConnection::class);
		$this->ldap->method('resolveHost')
			->willReturnCallback(fn (): array => $this->addresses);
		$this->fakeConn = new \stdClass();

		$this->downloader = new LdapCrlDownloader(
			$this->logger,
			$this->cacheFactory,
			new RemoteHostValidator(
				$this->createStub(IConfig::class),
				new HostnameClassifier(),
				new IpAddressClassifier(),
				$this->logger,
			),
			$this->ldap,
		);
	}

	// --------------------------------------------------------------------- //
	// isLdapUrl                                                               //
	// --------------------------------------------------------------------- //

	#[DataProvider('dataProviderIsLdapUrl')]
	public function testIsLdapUrlRecognizesSchemes(string $url, bool $expected): void {
		$this->assertSame($expected, $this->downloader->isLdapUrl($url));
	}

	public static function dataProviderIsLdapUrl(): array {
		return [
			'ldap lowercase' => ['ldap://ldap.example.com/cn=CRL,o=Org', true],
			'ldaps lowercase' => ['ldaps://ldap.example.com/cn=CRL,o=Org', true],
			'LDAP uppercase' => ['LDAP://ldap.example.com/cn=CRL,o=Org', true],
			'ldap hostless URL from AD CDP' => ['ldap:///CN=Example%20Issuing%20CA1,CN=CDP,CN=Public%20Key%20Services,DC=example,DC=local?certificateRevocationList?base?objectClass=cRLDistributionPoint', true],
			'http not ldap' => ['http://crl.example.com/crl.crl', false],
			'https not ldap' => ['https://crl.example.com/crl.crl', false],
			'empty string' => ['', false],
		];
	}

	// --------------------------------------------------------------------- //
	// download — cache                                                        //
	// --------------------------------------------------------------------- //

	public function testDownloadReturnsCachedValueWithoutCallingLdap(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';
		$cachedData = 'binary-crl-data';

		$this->cache->method('get')->willReturn($cachedData);
		$this->ldap->expects($this->never())->method('connect');

		$result = $this->downloader->download($url);

		$this->assertSame($cachedData, $result);
	}

	public function testDownloadDecodesSerializedCachedValueWithoutCallingLdap(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';
		$cachedData = 'binary-crl-data';

		$this->cache->method('get')->willReturn('base64:' . base64_encode($cachedData));
		$this->ldap->expects($this->never())->method('connect');

		$result = $this->downloader->download($url);

		$this->assertSame($cachedData, $result);
	}

	public function testDownloadCachesSuccessfulFetchResult(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList;binary?base';
		$crlData = 'binary-crl-content';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(new \stdClass());
		$this->ldap->method('getEntries')->willReturn([
			'count' => 1,
			0 => ['certificaterevocationlist' => [0 => $crlData, 'count' => 1]],
		]);

		$this->cache
			->expects($this->once())
			->method('set')
			->with(sha1($url), 'base64:' . base64_encode($crlData), 86400);

		$result = $this->downloader->download($url);

		$this->assertSame($crlData, $result);
	}

	public function testDownloadDoesNotCacheNullResult(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willThrowException(new \RuntimeException('no server'));

		$this->cache->expects($this->never())->method('set');

		$result = $this->downloader->download($url);

		$this->assertNull($result);
	}

	// --------------------------------------------------------------------- //
	// download — URL parsing                                                  //
	// --------------------------------------------------------------------- //

	public function testDownloadReturnsNullForUnparsableUrl(): void {
		// Triple-slash LDAP URLs are considered malformed by parse_url
		$url = 'ldap:///cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->expects($this->never())->method('connect');

		$this->assertNull($this->downloader->download($url));
	}

	public function testDownloadReturnsNullAndLogsWarningWhenDnMissing(): void {
		$url = 'ldap://ldap.example.com/';

		$this->cache->method('get')->willReturn(null);
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('missing host or DN'));
		$this->ldap->expects($this->never())->method('connect');

		$this->assertNull($this->downloader->download($url));
	}

	// --------------------------------------------------------------------- //
	// download — connection URI                                               //
	// --------------------------------------------------------------------- //

	#[DataProvider('dataProviderConnectionUri')]
	public function testDownloadConnectsToTheVerifiedAddress(string $url, string $expectedUri, array $addresses = ['93.184.215.14']): void {
		$this->addresses = $addresses;
		$this->cache->method('get')->willReturn(null);
		$this->ldap->expects($this->once())
			->method('connect')
			->with($expectedUri)
			->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(false);

		$this->downloader->download($url);
	}

	public static function dataProviderConnectionUri(): array {
		return [
			'ldap default port' => ['ldap://ldap.example.com/cn=CRL,o=Org', 'ldap://93.184.215.14:389'],
			'ldaps keeps the name of the certificate' => ['ldaps://ldap.example.com/cn=CRL,o=Org', 'ldaps://ldap.example.com:636'],
			'explicit port' => ['ldap://ldap.example.com:3389/cn=CRL,o=Org', 'ldap://93.184.215.14:3389'],
			'uppercase scheme' => ['LDAP://ldap.example.com/cn=CRL,o=Org', 'ldap://93.184.215.14:389'],
			'IPv6 host' => ['ldap://[2606:4700::1111]/cn=CRL,o=Org', 'ldap://[2606:4700::1111]:389', ['2606:4700::1111']],
		];
	}

	#[DataProvider('dataProviderRefusedHosts')]
	public function testDownloadDoesNotConnectToRefusedHosts(string $url, array $addresses): void {
		$this->cache->method('get')->willReturn(null);
		$this->addresses = $addresses;

		$this->ldap->expects($this->never())->method('connect');

		$this->assertNull($this->downloader->download($url));
	}

	public static function dataProviderRefusedHosts(): array {
		return [
			'loopback address' => ['ldap://127.0.0.1/cn=CRL,o=Org', ['127.0.0.1']],
			'IPv6 loopback address' => ['ldap://[::1]/cn=CRL,o=Org', ['::1']],
			'private address' => ['ldaps://10.0.0.5/cn=CRL,o=Org', ['10.0.0.5']],
			'metadata service address' => ['ldap://169.254.169.254/cn=CRL,o=Org', ['169.254.169.254']],
			'local name' => ['ldap://localhost/cn=CRL,o=Org', ['127.0.0.1']],
			'public name of a private address' => ['ldap://ldap.example.com/cn=CRL,o=Org', ['192.168.0.10']],
			'one of the addresses is private' => ['ldaps://ldap.example.com/cn=CRL,o=Org', ['93.184.215.14', '192.168.0.10']],
			'unknown name' => ['ldap://ldap.example.com/cn=CRL,o=Org', []],
		];
	}

	// --------------------------------------------------------------------- //
	// download — connection failure                                           //
	// --------------------------------------------------------------------- //

	public function testDownloadReturnsNullWhenConnectThrows(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')
			->willThrowException(new \RuntimeException('ldap_connect failed'));

		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('Failed to connect'));

		$this->assertNull($this->downloader->download($url));
	}

	// --------------------------------------------------------------------- //
	// download — LDAP query results                                           //
	// --------------------------------------------------------------------- //

	public function testDownloadReturnsNullWhenReadReturnsNoResult(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(false);

		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('LDAP search returned no result'));

		$this->assertNull($this->downloader->download($url));
	}

	public function testDownloadReturnsNullWhenEntriesCountIsZero(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(new \stdClass());
		$this->ldap->method('getEntries')->willReturn(['count' => 0]);

		$this->assertNull($this->downloader->download($url));
	}

	public function testDownloadReturnsNullWhenAttributeNotFound(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(new \stdClass());
		// Entry exists but the attribute is absent
		$this->ldap->method('getEntries')->willReturn([
			'count' => 1,
			0 => ['dn' => 'cn=CRL,o=Org'],
		]);

		$this->assertNull($this->downloader->download($url));
	}

	// --------------------------------------------------------------------- //
	// download — scope routing                                                //
	// --------------------------------------------------------------------- //

	#[DataProvider('dataProviderScope')]
	public function testDownloadUsesCorrectMethodForScope(
		string $scope,
		string $expectedMethod,
	): void {
		$urlBase = 'ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList;binary?';
		$url = $urlBase . $scope;

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('getEntries')->willReturn(['count' => 0]);

		$this->ldap->expects($this->once())->method($expectedMethod)->willReturn(false);
		// The other two scope methods must never be called
		foreach (['read', 'listEntries', 'search'] as $m) {
			if ($m !== $expectedMethod) {
				$this->ldap->expects($this->never())->method($m);
			}
		}

		$this->downloader->download($url);
	}

	public static function dataProviderScope(): array {
		return [
			'base scope (default)' => ['base', 'read'],
			'one scope' => ['one', 'listEntries'],
			'onelevel scope' => ['onelevel', 'listEntries'],
			'sub scope' => ['sub', 'search'],
			'subtree scope' => ['subtree', 'search'],
			'empty = default' => ['', 'read'],
		];
	}

	// --------------------------------------------------------------------- //
	// download — resource cleanup (finally block)                            //
	// --------------------------------------------------------------------- //

	public function testDownloadCallsUnbindEvenWhenGetEntriesThrows(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->method('read')->willReturn(new \stdClass());
		$this->ldap->method('getEntries')
			->willThrowException(new \Exception('unexpected ldap error'));

		// unbind MUST be called regardless of the exception
		$this->ldap->expects($this->once())
			->method('unbind')
			->with($this->fakeConn);

		$this->assertNull($this->downloader->download($url));
	}

	public function testDownloadDoesNotCallUnbindWhenConnectFails(): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')
			->willThrowException(new \RuntimeException('no server'));

		// $ldapConn was never assigned, so unbind must not be called
		$this->ldap->expects($this->never())->method('unbind');

		$this->assertNull($this->downloader->download($url));
	}

	// --------------------------------------------------------------------- //
	// download — attribute is requested with ;binary, then without it        //
	// --------------------------------------------------------------------- //

	#[DataProvider('dataProviderBinaryAttributeEntryKey')]
	public function testDownloadRequestsAttributeWithBinaryOption(string $entryKey): void {
		$url = 'ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList;binary?base';
		$crlData = 'binary-crl-data';

		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);

		$this->ldap->expects($this->once())->method('read')
			->with(
				$this->fakeConn,
				$this->anything(),
				$this->anything(),
				['certificateRevocationList;binary'],
			)
			->willReturn(new \stdClass());

		$this->ldap->method('getEntries')->willReturn([
			'count' => 1,
			0 => [$entryKey => [0 => $crlData, 'count' => 1]],
		]);

		$this->assertSame($crlData, $this->downloader->download($url));
	}

	#[DataProvider('dataProviderRequestedAttributes')]
	public function testDownloadRequestsAttributesWithBinaryOptionFirst(string $url, array $expectedAttributes): void {
		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);
		$this->ldap->expects($this->once())->method('read')
			->with($this->fakeConn, $this->anything(), $this->anything(), $expectedAttributes)
			->willReturn(false);

		$this->assertNull($this->downloader->download($url));
	}

	#[DataProvider('dataProviderBareAttributeFallback')]
	public function testDownloadRetriesWithBareAttributeWhenEntryLacksTheValue(array $secondEntry, ?string $expected): void {
		$this->cache->method('get')->willReturn(null);
		$this->ldap->method('connect')->willReturn($this->fakeConn);

		$requested = [];
		$this->ldap->expects($this->exactly(2))->method('read')
			->willReturnCallback(function (mixed $ldap, string $dn, string $filter, array $attributes) use (&$requested): object {
				$requested[] = $attributes;
				return new \stdClass();
			});
		$this->ldap->method('getEntries')->willReturnOnConsecutiveCalls(
			['count' => 1, 0 => ['count' => 0]],
			['count' => 1, 0 => $secondEntry],
		);

		$this->assertSame($expected, $this->downloader->download('ldap://ldap.example.com/cn=CRL,o=Org'));
		$this->assertSame([['certificateRevocationList;binary'], ['certificateRevocationList']], $requested);
	}

	public static function dataProviderBareAttributeFallback(): array {
		return [
			'server does not recognize the option' => [['certificaterevocationlist' => [0 => 'crl-data', 'count' => 1]], 'crl-data'],
			'entry has no CRL at all' => [['count' => 0], null],
		];
	}

	public static function dataProviderRequestedAttributes(): array {
		$crlAttributes = ['certificateRevocationList;binary'];

		return [
			'binary option in the URL' => ['ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList;binary?base', $crlAttributes],
			'bare attribute in the URL' => ['ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList?base', $crlAttributes],
			'both forms in the URL' => ['ldap://ldap.example.com/cn=CRL,o=Org?certificateRevocationList;binary,certificateRevocationList?base', $crlAttributes],
			'no query in the URL' => ['ldap://ldap.example.com/cn=CRL,o=Org', $crlAttributes],
			'empty attribute list' => ['ldap://ldap.example.com/cn=CRL,o=Org??base', $crlAttributes],
			'several attributes in the URL' => [
				'ldap://ldap.example.com/cn=CRL,o=Org?authorityRevocationList;binary,certificateRevocationList?base',
				['authorityRevocationList;binary', 'certificateRevocationList;binary'],
			],
		];
	}

	public static function dataProviderBinaryAttributeEntryKey(): array {
		return [
			'server echoes the option' => ['certificaterevocationlist;binary'],
			'server returns the bare name' => ['certificaterevocationlist'],
		];
	}
}
