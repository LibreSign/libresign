<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\HttpClientInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\ValueObject\HttpResponse;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

final class NextcloudHttpTransport implements HttpClientInterface {
	private const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;
	private const CURL_ERRORS_BEFORE_SENDING = [
		CURLE_UNSUPPORTED_PROTOCOL,
		CURLE_URL_MALFORMAT,
		CURLE_COULDNT_RESOLVE_PROXY,
		CURLE_COULDNT_RESOLVE_HOST,
		CURLE_COULDNT_CONNECT,
		CURLE_SSL_CONNECT_ERROR,
		CURLE_SSL_CACERT,
	];

	public function __construct(
		private readonly IClientService $clientService,
		private readonly IConfig $systemConfig,
		private readonly LoggerInterface $logger,
		private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES,
	) {
	}

	/** @param array<int, string> $headers */
	#[\Override]
	public function request(
		string $method,
		string $url,
		array $headers = [],
		string $body = '',
		int $timeoutSeconds = 10,
		bool $followRedirects = false,
	): HttpResponse {
		$this->assertSafeRequest($method, $timeoutSeconds, $followRedirects);
		$httpHeaders = self::parseHeaders($headers);
		$client = $this->clientService->newClient();
		$requestBody = new NoSeekStream(Utils::streamFor($body === '[]' ? '{}' : $body));
		$stream = Utils::streamFor();
		$limit = $this->maxResponseBytes;
		$written = 0;
		$overflow = false;
		$sink = FnStream::decorate($stream, [
			'write' => static function (string $chunk) use ($stream, $limit, &$written, &$overflow): int {
				if (strlen($chunk) > $limit - $written) {
					$overflow = true;
					return 0;
				}
				$count = $stream->write($chunk);
				$written += $count;
				return $count;
			},
		]);
		try {
			try {
				$response = $this->send($client, $url, $requestBody, $timeoutSeconds, $httpHeaders, $sink);
			} catch (\Exception $exception) {
				if ($overflow) {
					return $this->sizeLimitExceeded();
				}
				$this->logFailure($exception);
				if (self::failedBeforeSending($exception)) {
					throw new ExternalSigningRequestNotSentException('External signing request was not sent.');
				}
				return new HttpResponse(0, '', 'CSC transport failed.');
			}
			if ($overflow) {
				return $this->sizeLimitExceeded();
			}
			return $this->toResponse($response);
		} finally {
			$sink->close();
		}
	}

	private function assertSafeRequest(string $method, int $timeoutSeconds, bool $followRedirects): void {
		if (strtoupper($method) !== 'POST' || $followRedirects || $timeoutSeconds < 1) {
			throw new \InvalidArgumentException('CSC transport only supports non-redirecting POST requests.');
		}
		if ($this->systemConfig->getSystemValueBool('allow_local_remote_servers', false)
			|| !$this->systemConfig->getSystemValueBool('dns_pinning', true)) {
			throw new ExternalSigningRequestNotSentException('CSC transport requires local-address blocking and DNS pinning.');
		}
	}

	/** @param array<int, string> $headers
	 * @return array<string, string>
	 */
	private static function parseHeaders(array $headers): array {
		$parsed = [];
		foreach ($headers as $header) {
			if (!is_string($header) || !str_contains($header, ':') || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $header)) {
				throw new \InvalidArgumentException('Invalid CSC HTTP header.');
			}
			[$name, $value] = explode(':', $header, 2);
			if (!preg_match('/^[A-Za-z0-9-]+$/D', $name)) {
				throw new \InvalidArgumentException('Invalid CSC HTTP header name.');
			}
			$parsed[$name] = ltrim($value);
		}
		return $parsed;
	}

	/** @param array<string, string> $headers */
	private function send(IClient $client, string $url, NoSeekStream $body, int $timeoutSeconds, array $headers, StreamInterface $sink): IResponse {
		return $client->post($url, [
			'headers' => $headers,
			'body' => $body,
			'sink' => $sink,
			'timeout' => $timeoutSeconds,
			'connect_timeout' => $timeoutSeconds,
			'allow_redirects' => false,
			'http_errors' => false,
			'expect' => false,
			'nextcloud' => ['allow_local_address' => false],
		]);
	}

	private static function failedBeforeSending(\Exception $exception): bool {
		return $exception instanceof LocalServerException
			|| $exception instanceof \InvalidArgumentException
			|| in_array(self::curlErrorNumber($exception), self::CURL_ERRORS_BEFORE_SENDING, true)
			|| self::timedOutBeforeWritingTheRequest($exception);
	}

	private static function timedOutBeforeWritingTheRequest(\Exception $exception): bool {
		$context = self::handlerContext($exception);
		return ($context['errno'] ?? null) === CURLE_OPERATION_TIMEDOUT
			&& ($context['request_size'] ?? null) === 0
			&& in_array($context['pretransfer_time'] ?? null, [0, 0.0], true);
	}

	private static function curlErrorNumber(\Exception $exception): ?int {
		$curlErrorNumber = self::handlerContext($exception)['errno'] ?? null;
		return is_int($curlErrorNumber) ? $curlErrorNumber : null;
	}

	/** @return array<string, mixed> */
	private static function handlerContext(\Exception $exception): array {
		if (!$exception instanceof RequestException && !$exception instanceof ConnectException) {
			return [];
		}
		return $exception->getHandlerContext();
	}

	private function toResponse(IResponse $response): HttpResponse {
		try {
			$statusCode = $response->getStatusCode();
			$body = $response->getBody();
		} catch (\Exception $exception) {
			$this->logFailure($exception);
			return new HttpResponse(0, '', 'CSC transport failed.');
		}
		if (!is_string($body)) {
			return new HttpResponse(0, '', 'CSC transport failed.');
		}
		return new HttpResponse($statusCode, $body);
	}

	private function sizeLimitExceeded(): HttpResponse {
		$this->logger->warning('External signing provider response exceeded {limitBytes} bytes', [
			'limitBytes' => $this->maxResponseBytes,
		]);
		return new HttpResponse(0, '', 'CSC response exceeded its size limit.');
	}

	private function logFailure(\Exception $exception): void {
		$curlErrorNumber = self::curlErrorNumber($exception);
		if ($curlErrorNumber === null) {
			$this->logger->warning('External signing provider request failed with {exceptionClass}', [
				'exceptionClass' => $exception::class,
			]);
			return;
		}
		$this->logger->warning('External signing provider request failed with {exceptionClass}, cURL error {curlErrorNumber}', [
			'exceptionClass' => $exception::class,
			'curlErrorNumber' => $curlErrorNumber,
		]);
	}
}
