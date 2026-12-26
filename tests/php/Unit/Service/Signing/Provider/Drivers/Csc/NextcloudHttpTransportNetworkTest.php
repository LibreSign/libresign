<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use OC\Http\Client\ClientService;
use OC\Http\Client\DnsPinMiddleware;
use OC\Http\Client\NegativeDnsCache;
use OC\Net\HostnameClassifier;
use OC\Net\IpAddressClassifier;
use OC\Security\RemoteHostValidator;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\NextcloudHttpTransport;
use OCP\Diagnostics\IEventLogger;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\ServerVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

final class NextcloudHttpTransportNetworkTest extends TestCase {
	private const string PUBLIC_ADDRESS = '203.0.113.10';
	private const string SERVICE_URL = 'https://csc.example.org/csc/v1/info';

	/** @var list<array{url: string, options: array<string, mixed>}> */
	private array $sentRequests = [];

	/** @return array<string, array{string, list<string>}> */
	public static function forbiddenDestinations(): array {
		return [
			'metadata address' => ['https://169.254.169.254/', [self::PUBLIC_ADDRESS]],
			'loopback address' => ['https://127.0.0.1/', [self::PUBLIC_ADDRESS]],
			'IPv6 loopback address' => ['https://[::1]/', [self::PUBLIC_ADDRESS]],
			'local host name' => ['https://localhost/', [self::PUBLIC_ADDRESS]],
			'name resolved to loopback' => [self::SERVICE_URL, ['127.0.0.1']],
			'name resolved to metadata' => [self::SERVICE_URL, ['169.254.169.254']],
			'name resolved to a private network' => [self::SERVICE_URL, ['10.0.0.5']],
			'name resolved to a carrier network' => [self::SERVICE_URL, ['100.64.0.1']],
			'name resolved to a private IPv6 network' => [self::SERVICE_URL, ['fd00::1']],
			'name resolved to a mapped private address' => [self::SERVICE_URL, ['::ffff:10.0.0.5']],
			'name resolved to public and private addresses' => [self::SERVICE_URL, [self::PUBLIC_ADDRESS, '10.0.0.5']],
			'name without an address' => [self::SERVICE_URL, []],
		];
	}

	/** @param list<string> $resolvedAddresses */
	#[DataProvider('forbiddenDestinations')]
	public function testNothingIsSentToAForbiddenDestination(string $url, array $resolvedAddresses): void {
		try {
			$this->transport($resolvedAddresses, new Response(200, [], '{}'))->request('POST', $url, [], '{}');
			self::fail('The destination was not refused');
		} catch (ExternalSigningRequestNotSentException) {
		}
		self::assertSame([], $this->sentRequests);
	}

	public function testTheConnectionIsPinnedToTheCheckedAddress(): void {
		$received = $this->transport([self::PUBLIC_ADDRESS], new Response(200, [], '{}'))->request('POST', self::SERVICE_URL, [], '{}');

		self::assertSame(200, $received->statusCode);
		self::assertCount(1, $this->sentRequests);
		self::assertContains('csc.example.org:443:' . self::PUBLIC_ADDRESS, $this->sentRequests[0]['options']['curl'][CURLOPT_RESOLVE]);
	}

	/** @return array<string, array{int}> */
	public static function redirectStatuses(): array {
		return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
	}

	#[DataProvider('redirectStatuses')]
	public function testARedirectIsReturnedWithoutBeingFollowed(int $status): void {
		$redirect = new Response($status, ['Location' => 'https://other.example.org/']);

		$received = $this->transport([self::PUBLIC_ADDRESS], $redirect)->request('POST', self::SERVICE_URL, [], '{}');

		self::assertSame($status, $received->statusCode);
		self::assertSame([self::SERVICE_URL], array_column($this->sentRequests, 'url'));
	}

	/** @param list<string> $resolvedAddresses */
	private function transport(array $resolvedAddresses, Response $response): NextcloudHttpTransport {
		$systemConfig = $this->createMock(IConfig::class);
		$systemConfig->method('getSystemValueBool')->willReturnCallback(static fn (string $key, bool $default = false): bool => $default);
		$systemConfig->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => $default);
		$logger = new NullLogger();
		$addressClassifier = new IpAddressClassifier();
		$dnsPinning = $this->getMockBuilder(DnsPinMiddleware::class)
			->setConstructorArgs([$this->createMock(NegativeDnsCache::class), $addressClassifier, $logger])
			->onlyMethods(['dnsGetRecord'])
			->getMock();
		$dnsPinning->method('dnsGetRecord')->willReturnCallback(
			static fn (string $hostname, int $type): array => self::dnsRecords($resolvedAddresses, $type));
		$nextcloudClients = new ClientService($systemConfig, $this->createMock(ICertificateManager::class), $dnsPinning,
			new RemoteHostValidator($systemConfig, new HostnameClassifier(), $addressClassifier, $logger),
			$this->createMock(IEventLogger::class), $logger, new ServerVersion());
		$answer = function (RequestInterface $request, array $options) use ($response): PromiseInterface {
			$this->sentRequests[] = ['url' => (string)$request->getUri(), 'options' => $options];
			return Create::promiseFor($response);
		};
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturnCallback(static fn (): IClient => $nextcloudClients->newClient($answer));
		return new NextcloudHttpTransport($clientService, $systemConfig, $logger);
	}

	/**
	 * @param list<string> $addresses
	 * @return list<array<string, string>>
	 */
	private static function dnsRecords(array $addresses, int $type): array {
		$records = [];
		foreach ($addresses as $address) {
			$isIpv6 = str_contains($address, ':');
			if ($type === DNS_A && !$isIpv6) {
				$records[] = ['ip' => $address];
			}
			if ($type === DNS_AAAA && $isIpv6) {
				$records[] = ['ipv6' => $address];
			}
		}
		return $records;
	}
}
