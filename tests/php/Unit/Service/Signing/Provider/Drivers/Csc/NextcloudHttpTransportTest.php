<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\Provider\Drivers\Csc;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\NextcloudHttpTransport;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

final class NextcloudHttpTransportTest extends TestCase {
	public function testUsesSsrfSafeNextcloudOptionsAndNeverRedirects(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('{"specs":"1.0.4.0"}');
		$response->method('getStatusCode')->willReturn(200);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->with(
			'https://csc.example.org/csc/v1/info',
			$this->callback(static fn (array $options): bool
				=> $options['headers']['Authorization'] === 'Bearer synthetic-token'
				&& $options['allow_redirects'] === false
				&& $options['nextcloud']['allow_local_address'] === false
				&& $options['http_errors'] === false
				&& $options['expect'] === false
				&& !array_key_exists('verify', $options)
				&& (string)$options['body'] === '{}'),
		)->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$received = $this->transport($service)->request(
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
			$this->callback(function (array $options) use ($expected): bool {
				$this->assertSame($expected, (string)$options['body']);
				return true;
			}),
		)->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		self::assertSame(200, $this->transport($service)->request(
			'POST', 'https://csc.example.org/csc/v1/info', [], $input,
		)->statusCode);
	}

	public function testResponseBudgetStopsWritesBeforeBufferingExcess(): void {
		$response = $this->createMock(IResponse::class);
		$response->expects($this->never())->method('getBody');
		$client = $this->createMock(IClient::class);
		$chunk = str_repeat('x', 1024 * 1024);
		$writeResults = [];
		$sinkSize = null;
		$client->expects($this->once())->method('post')->willReturnCallback(
			function (string $url, array $options) use ($response, $chunk, &$writeResults, &$sinkSize): IResponse {
				$sink = $options['sink'];
				for ($chunkIndex = 0; $chunkIndex < 4; $chunkIndex++) {
					$writeResults[] = $sink->write($chunk);
				}
				$writeResults[] = $sink->write('x');
				$sinkSize = $sink->getSize();
				return $response;
			},
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'External signing provider response exceeded {limitBytes} bytes',
			['limitBytes' => 4 * 1024 * 1024],
		);
		$result = $this->transport($service, logger: $logger)->request('POST', 'https://csc.example.org');
		self::assertSame([strlen($chunk), strlen($chunk), strlen($chunk), strlen($chunk), 0], $writeResults);
		self::assertSame(4 * 1024 * 1024, $sinkSize);
		self::assertSame(0, $result->statusCode);
		self::assertSame('', $result->body);
		self::assertSame('CSC response exceeded its size limit.', $result->transportError);
	}

	public function testLogsTheSizeLimitWhenTheClientAbortsAnOversizedResponse(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(static function (string $url, array $options): never {
			$options['sink']->write(str_repeat('x', 4 * 1024 * 1024 + 1));
			throw new RequestException('cURL error 23', new Request('POST', $url), null, null, ['errno' => 23]);
		});
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'External signing provider response exceeded {limitBytes} bytes',
			['limitBytes' => 4 * 1024 * 1024],
		);
		$result = $this->transport($service, logger: $logger)->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC response exceeded its size limit.', $result->transportError);
	}

	public function testNeverExposesTransportErrorSecrets(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \RuntimeException('leaked-secret'));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$received = $this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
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
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->isType('string'),
			['exceptionClass' => \RuntimeException::class],
		);
		$result = $this->transport($service, logger: $logger)->request('POST', 'https://csc.example.org');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
		$this->assertStringNotContainsString('private-token', $result->transportError);
	}

	public function testReportsABlockedRequestAsNotSentAndLogsWithoutTheExceptionMessage(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new LocalServerException('Host "secret.example.org" violates local access rules'));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->logicalNot($this->stringContains('secret')),
			['exceptionClass' => LocalServerException::class],
		);
		$this->expectException(ExternalSigningRequestNotSentException::class);
		$this->transport($service, logger: $logger)->request('POST', 'https://secret.example.org', [], '{}');
	}

	/** @return array<string, array{\Exception}> */
	public static function failuresBeforeTheRequestLeaves(): array {
		$request = new Request('POST', 'https://csc.example.org');
		return [
			'blocked or unresolvable host' => [new LocalServerException('No DNS record found for csc.example.org')],
			'connection refused' => [new ConnectException('cURL error 7', $request, null, ['errno' => 7, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'unresolvable proxy' => [new ConnectException('cURL error 5', $request, null, ['errno' => 5, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'unresolvable host' => [new ConnectException('cURL error 6', $request, null, ['errno' => 6, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'TLS handshake failure' => [new ConnectException('cURL error 35', $request, null, ['errno' => 35, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'rejected server certificate' => [new RequestException('cURL error 60', $request, null, null, ['errno' => 60, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'unsupported protocol' => [new RequestException('cURL error 1', $request, null, null, ['errno' => 1, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'malformed URL' => [new RequestException('cURL error 3', $request, null, null, ['errno' => 3, 'pretransfer_time' => 0.0, 'request_size' => 0])],
			'request rejected while being built' => [new \InvalidArgumentException('"Bearer secret" is not valid header value')],
			'connection timed out before anything was written' => [new ConnectException('cURL error 28', $request, null, ['errno' => 28, 'pretransfer_time' => 0.0, 'request_size' => 0])],
		];
	}

	#[DataProvider('failuresBeforeTheRequestLeaves')]
	public function testReportsFailuresBeforeTheRequestLeavesAsNotSent(\Exception $failure): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException($failure);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->expectException(ExternalSigningRequestNotSentException::class);
		$this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
	}

	public function testKeepsAnUnsupportedStatusLineAfterTheRequestWasWrittenAsATransportFailure(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new RequestException(
			'cURL error 1: Unsupported HTTP version in response',
			new Request('POST', 'https://csc.example.org'),
			null,
			null,
			['errno' => 1, 'pretransfer_time' => 0.000154, 'request_size' => 154],
		));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = $this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
	}

	public function testKeepsAnInvalidResponseHeaderAsATransportFailure(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new RequestException(
			'An error was encountered while creating the response',
			new Request('POST', 'https://csc.example.org'),
			null,
			new \InvalidArgumentException('Header name must be an RFC 7230 compatible string'),
			['errno' => 23],
		));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = $this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
	}

	public function testKeepsATimeoutAfterSendingAsATransportFailure(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(
			new ConnectException('cURL error 28', new Request('POST', 'https://csc.example.org'), null, ['errno' => 28, 'pretransfer_time' => 0.000178, 'request_size' => 154]),
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'External signing provider request failed with {exceptionClass}, cURL error {curlErrorNumber}',
			['exceptionClass' => ConnectException::class, 'curlErrorNumber' => 28],
		);
		$result = $this->transport($service, logger: $logger)->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
	}

	public function testPropagatesProgrammingErrorsFromTheClient(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \TypeError('unexpected argument'));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->expectException(\TypeError::class);
		$this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
	}

	public function testRefusesFollowingRedirectBeforeNetwork(): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		$this->transport($service)->request('POST', 'https://csc.example.org', [], '', 10, true);
	}

	public function testTreatsAStreamedBodyAsTransportFailure(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(fopen('php://memory', 'rb'));
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = $this->transport($service)->request('POST', 'https://csc.example.org', [], '{}');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
	}

	public function testSendsABodyThatGuzzleCannotRewindToResendTheRequest(): void {
		$sentBody = null;
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturnCallback(
			function (string $url, array $options) use (&$sentBody): IResponse {
				$sentBody = $options['body'];
				return $this->createConfiguredMock(IResponse::class, ['getStatusCode' => 200, 'getBody' => '{}']);
			},
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->transport($service)->request('POST', 'https://csc.example.org', [], '{"hashes":["x"]}');
		$this->assertInstanceOf(StreamInterface::class, $sentBody);
		$this->assertFalse($sentBody->isSeekable());
		$this->assertSame('{"hashes":["x"]}', $sentBody->getContents());
	}

	public function testUsesAFreshClientForEveryRequestSoNoConnectionIsReused(): void {
		$response = $this->createConfiguredMock(IResponse::class, ['getStatusCode' => 200, 'getBody' => '{}']);
		$firstClient = $this->createMock(IClient::class);
		$firstClient->expects($this->once())->method('post')->willReturn($response);
		$secondClient = $this->createMock(IClient::class);
		$secondClient->expects($this->once())->method('post')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->expects($this->exactly(2))->method('newClient')->willReturnOnConsecutiveCalls($firstClient, $secondClient);
		$transport = $this->transport($service);
		$transport->request('POST', 'https://csc.example.org', [], '{}');
		$transport->request('POST', 'https://csc.example.org', [], '{}');
	}

	public function testDoesNotRetryHttp503(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(503);
		$response->method('getBody')->willReturn('unavailable');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturn($response);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->assertSame(503, $this->transport($service)->request('POST', 'https://csc.example.org')->statusCode);
	}

	/** @return array<string, array{string}> */
	public static function invalidHeaders(): array {
		return [
			'header injection' => ["Authorization: Bearer secret\r\nX-Extra: injected"],
			'control character in the value' => ["Authorization: Bearer sec\x01ret"],
			'delete character in the value' => ["Authorization: Bearer sec\x7Fret"],
			'space in the name' => ['Bad Name: value'],
			'underscore in the name' => ['Bad_Name: value'],
			'missing colon' => ['Authorization'],
		];
	}

	#[DataProvider('invalidHeaders')]
	public function testRejectsInvalidHeadersBeforeNetwork(string $header): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		$this->transport($service)->request('POST', 'https://csc.example.org', [$header]);
	}

	public function testTreatsTransferInterruptedAfterSuccessHeadersAsTransportFailure(): void {
		$interrupted = new RequestException(
			'cURL error 18: transfer closed with outstanding read data remaining',
			new Request('POST', 'https://csc.example.org'),
			new Response(200),
			null,
			['errno' => 18],
		);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willThrowException($interrupted);
		$client->expects($this->never())->method('getResponseFromThrowable');
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$result = $this->transport($service)->request('POST', 'https://csc.example.org');
		$this->assertSame(0, $result->statusCode);
		$this->assertSame('CSC transport failed.', $result->transportError);
	}

	/** @return array<string, array{array<string, bool>}> */
	public static function unsafeSystemSettings(): array {
		return [
			'local remote servers allowed' => [['allow_local_remote_servers' => true]],
			'dns pinning disabled' => [['dns_pinning' => false]],
		];
	}

	/** @param array<string, bool> $systemValues */
	#[DataProvider('unsafeSystemSettings')]
	public function testRefusesToRunWhenSystemSettingsWeakenSsrfProtection(array $systemValues): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(ExternalSigningRequestNotSentException::class);
		$this->transport($service, $this->config($systemValues))->request('POST', 'https://csc.example.org', [], '{}');
	}

	/** @return array<string, array{string, int}> */
	public static function unsupportedRequestShapes(): array {
		return [
			'GET method' => ['GET', 10],
			'zero timeout' => ['POST', 0],
		];
	}

	/** @return array<string, array{string}> */
	public static function nonHttpsUrls(): array {
		return [
			'clear-text HTTP' => ['http://csc.example.org/csc/v1/info'],
			'uppercase clear-text HTTP' => ['HTTP://csc.example.org/csc/v1/info'],
			'other scheme' => ['ftp://csc.example.org/csc/v1/info'],
			'no scheme' => ['csc.example.org/csc/v1/info'],
		];
	}

	#[DataProvider('nonHttpsUrls')]
	public function testRefusesNonHttpsUrlsBeforeNetwork(string $url): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		$this->transport($service)->request('POST', $url, ['Authorization: Bearer synthetic-token'], '{}');
	}

	public function testAcceptsAnUppercaseHttpsScheme(): void {
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturn(
			$this->createConfiguredMock(IResponse::class, ['getStatusCode' => 200, 'getBody' => '{}']),
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		self::assertSame(200, $this->transport($service)->request('POST', 'HTTPS://csc.example.org/csc/v1/info', [], '{}')->statusCode);
	}

	#[DataProvider('unsupportedRequestShapes')]
	public function testRejectsUnsupportedRequestShapeBeforeNetwork(string $method, int $timeoutSeconds): void {
		$service = $this->createMock(IClientService::class);
		$service->expects($this->never())->method('newClient');
		$this->expectException(\InvalidArgumentException::class);
		$this->transport($service)->request($method, 'https://csc.example.org', [], '{}', $timeoutSeconds);
	}

	private function transport(IClientService $service, ?IConfig $config = null, ?LoggerInterface $logger = null): NextcloudHttpTransport {
		return new NextcloudHttpTransport($service, $config ?? $this->config(), $logger ?? $this->createMock(LoggerInterface::class));
	}

	/** @param array<string, bool> $systemValues */
	private function config(array $systemValues = []): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			static fn (string $key, bool $default = false): bool => $systemValues[$key] ?? $default,
		);
		return $config;
	}
}
