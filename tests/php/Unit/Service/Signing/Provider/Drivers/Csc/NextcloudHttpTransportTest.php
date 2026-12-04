<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\NextcloudHttpTransport;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class NextcloudHttpTransportTest extends TestCase {
	public function testUsesSsrfSafeNextcloudOptionsAndNeverRedirects(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('{"specs":"1.0.4.0"}');
		$response->method('getStatusCode')->willReturn(200);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->with(
			'https://csc.example.org/csc/v1/info',
			$this->callback(static fn (array $opts): bool
				=> $opts['headers']['Authorization'] === 'Bearer synthetic-token'
				&& $opts['allow_redirects'] === false
				&& $opts['nextcloud']['allow_local_address'] === false
				&& $opts['http_errors'] === false
				&& !array_key_exists('verify', $opts)
				&& $opts['body'] === '{}'),
		)->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$received = (new NextcloudHttpTransport($service, $this->config()))->request(
			'POST', 'https://csc.example.org/csc/v1/info', ['Authorization: Bearer synthetic-token'], '{}',
		);
		$this->assertSame(200, $received->statusCode);
		$this->assertSame('{"specs":"1.0.4.0"}', $received->body);
	}

	/** @return array<string, array{string, string}> */
	public static function jsonRequestBodies(): array {
		return [
			'upstream empty parameters' => ['[]', '{}'],
			'probe empty object' => ['{}', '{}'],
			'nonempty object unchanged' => ['{"credentialID":"synthetic"}', '{"credentialID":"synthetic"}'],
		];
	}

	#[DataProvider('jsonRequestBodies')]
	public function testCscRequestsUseJsonObjects(string $input, string $expected): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('{}');
		$response->method('getStatusCode')->willReturn(200);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->with(
			'https://csc.example.org/csc/v1/info',
			$this->callback(static fn (array $options): bool => $options['body'] === $expected),
		)->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		self::assertSame(200, (new NextcloudHttpTransport($service, $this->config()))->request(
			'POST', 'https://csc.example.org/csc/v1/info', [], $input,
		)->statusCode);
	}

	public function testResponseBudgetStopsWritesBeforeBufferingExcess(): void {
		$response = $this->createMock(IResponse::class);
		$response->expects($this->never())->method('getBody');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturnCallback(
			function (string $url, array $options) use ($response): IResponse {
				$sink = $options['sink'];
				self::assertInstanceOf(StreamInterface::class, $sink);
				$chunk = str_repeat('x', 1024 * 1024);
				for ($i = 0; $i < 4; $i++) {
					self::assertSame(strlen($chunk), $sink->write($chunk));
				}
				self::assertSame(0, $sink->write('x'));
				self::assertSame(4 * 1024 * 1024, $sink->getSize());
				return $response;
			},
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = (new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org');
		self::assertSame(0, $result->statusCode);
		self::assertSame('', $result->body);
		self::assertSame('CSC response exceeded its size limit.', $result->transportError);
	}

	public function testNeverExposesTransportErrorSecrets(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \RuntimeException('leaked-secret'));
		$client->method('getResponseFromThrowable')->willThrowException(new \RuntimeException('leaked-secret'));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$received = (new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $received->statusCode);
		$this->assertSame('CSC transport failed.', $received->transportError);
		$this->assertStringNotContainsString('leaked-secret', $received->transportError);
	}

	public function testRedactsExceptionsFromResponseBodyAccess(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willThrowException(new \RuntimeException('Bearer private-token'));
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = (new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
		$this->assertStringNotContainsString('private-token', $result->transportError);
	}

	public function testRefusesFollowingRedirectBeforeNetwork(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		(new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org', [], '', 10, true);
	}

	public function testDoesNotRetryHttp503(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(503);
		$response->method('getBody')->willReturn('unavailable');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->assertSame(503, (new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org')->statusCode);
	}

	public function testRejectsInvalidHeadersBeforeNetwork(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		(new NextcloudHttpTransport($service, $this->config()))->request(
			'POST', 'https://csc.example.org', ["Authorization: Bearer secret\r\nX-Extra: injected"],
		);
	}

	public function testReturnsHttpErrorResponseFromTransportExceptionWithoutRetry(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(503);
		$response->method('getBody')->willReturn('temporarily unavailable');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willThrowException(new \RuntimeException('upstream error'));
		$client->expects($this->once())->method('getResponseFromThrowable')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = (new NextcloudHttpTransport($service, $this->config()))->request('POST', 'https://csc.example.org');
		$this->assertSame(503, $result->statusCode);
		$this->assertSame('temporarily unavailable', $result->body);
	}

	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(static fn (string $key, bool $default = false): bool => $default);
		return $config;
	}
}
