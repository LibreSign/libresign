<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract\HttpClientInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\ValueObject\HttpResponse;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

final class NextcloudHttpTransport implements HttpClientInterface {
	private const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;
	private const CURL_ERRORS_BEFORE_SENDING = [
		CURLE_UNSUPPORTED_PROTOCOL,
		CURLE_URL_MALFORMAT,
		CURLE_COULDNT_RESOLVE_PROXY,
		CURLE_COULDNT_RESOLVE_HOST,
		CURLE_COULDNT_CONNECT,
		CURLE_OPERATION_TIMEDOUT,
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
		$this->assertSafeRequest($method, $url, $timeoutSeconds, $followRedirects);
		$httpHeaders = self::parseHeaders($headers);
		$client = $this->clientService->newClient();
		// CSC parameters are JSON objects, but pdf-signer's CscClient encodes an
		// empty payload as []. Drop this once CscClient sends {} itself.
		$requestBody = new NonRewindableRequestBody($body === '[]' ? '{}' : $body);
		$sink = new BoundedResponseSink($this->maxResponseBytes);
		try {
			try {
				$response = $this->send($client, $url, $requestBody, $timeoutSeconds, $httpHeaders, $sink);
			} catch (\Exception $exception) {
				if ($sink->hasOverflowed()) {
					return $this->sizeLimitExceeded();
				}
				$this->logFailure($exception);
				if (self::failedBeforeSending($exception)) {
					throw new ExternalSigningRequestNotSentException('External signing request was not sent.');
				}
				return new HttpResponse(0, '', 'CSC transport failed.');
			}
			if ($sink->hasOverflowed()) {
				return $this->sizeLimitExceeded();
			}
			return $this->toResponse($response);
		} finally {
			$sink->close();
		}
	}

	private function assertSafeRequest(string $method, string $url, int $timeoutSeconds, bool $followRedirects): void {
		if (strtoupper($method) !== 'POST' || $followRedirects || $timeoutSeconds < 1) {
			throw new \InvalidArgumentException('CSC transport only supports non-redirecting POST requests.');
		}
		// The request always carries the provider credentials, so never send it in clear text,
		// even if a caller builds the URL from somewhere other than the validated integration.
		if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
			throw new \InvalidArgumentException('CSC transport only supports HTTPS URLs.');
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
	private function send(IClient $client, string $url, NonRewindableRequestBody $body, int $timeoutSeconds, array $headers, BoundedResponseSink $sink): IResponse {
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
			|| self::curlFailedWithoutWritingTheRequest($exception);
	}

	private static function curlFailedWithoutWritingTheRequest(\Exception $exception): bool {
		$context = self::handlerContext($exception);
		return in_array(self::curlErrorNumber($exception), self::CURL_ERRORS_BEFORE_SENDING, true)
			&& ($context['request_size'] ?? null) === 0
			&& in_array($context['pretransfer_time'] ?? null, [0, 0.0], true);
	}

	private static function curlErrorNumber(\Exception $exception): ?int {
		$curlErrorNumber = self::handlerContext($exception)['errno'] ?? null;
		return is_int($curlErrorNumber) ? $curlErrorNumber : null;
	}

	/**
	 * IClient throws the exceptions of the Guzzle bundled with Nextcloud, which is not
	 * part of OCP. If a future Guzzle changes them, this returns no context and the
	 * failure is reported as a transport failure, never as a request that was not sent,
	 * so a request is never assumed safe to resend.
	 *
	 * @return array<string, mixed>
	 */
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
