<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Crl;

use OCA\Libresign\Enum\CrlValidationStatus;
use OCA\Libresign\Exception\CrlGenerationInProgressException;
use OCA\Libresign\Service\Crl\CrlRevocationChecker;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\Crl\Ldap\LdapCrlDownloader;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CrlValidation\CrlValidationPolicy;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Minimal subclass that promotes the two pure-algorithm methods to public so
 * tests can call them directly without reflection.
 */
class CrlRevocationCheckerTestable extends CrlRevocationChecker {
	private ?CrlService $crlService = null;
	private string|false|null $remoteCrlContent = null;
	private ?array $execOpenSslCrlResult = null;

	public function publicIsSerialNumberInCrl(string $crlText, string $serialNumber): bool {
		return $this->isSerialNumberInCrl($crlText, $serialNumber);
	}

	public function publicExtractRevocationDateFromCrlText(string $crlText, array $serialNumbers): ?string {
		return $this->extractRevocationDateFromCrlText($crlText, $serialNumbers);
	}

	public function publicGetLocalCrlPattern(): string {
		return $this->getLocalCrlPattern();
	}

	public function publicGenerateLocalCrl(string $crlUrl): ?string {
		return $this->generateLocalCrl($crlUrl);
	}

	public function publicDownloadCrlContent(string $url): ?string {
		return $this->downloadCrlContent($url);
	}

	public function publicGetParsedCrlText(string $crlContent): ?string {
		return $this->getParsedCrlText($crlContent);
	}

	public function publicBuildValidationCacheKey(array $serialCandidates, string $crlContent): string {
		return $this->buildValidationCacheKey($serialCandidates, $crlContent);
	}

	public function setCrlService(CrlService $crlService): void {
		$this->crlService = $crlService;
	}

	public function setRemoteCrlContent(string|false|null $remoteCrlContent): void {
		$this->remoteCrlContent = $remoteCrlContent;
	}

	public function setExecOpenSslCrlResult(array $result): void {
		$this->execOpenSslCrlResult = $result;
	}

	#[\Override]
	protected function getCrlService(): CrlService {
		if ($this->crlService instanceof CrlService) {
			return $this->crlService;
		}

		return parent::getCrlService();
	}

	#[\Override]
	protected function fetchRemoteCrlContent(string $url): string|false {
		if ($this->remoteCrlContent !== null) {
			return $this->remoteCrlContent;
		}

		return parent::fetchRemoteCrlContent($url);
	}

	#[\Override]
	protected function execOpenSslCrl(string $tempCrlFile): array {
		if ($this->execOpenSslCrlResult !== null) {
			return $this->execOpenSslCrlResult;
		}

		return parent::execOpenSslCrl($tempCrlFile);
	}
}

final class CrlRevocationCheckerTest extends TestCase {
	private IConfig&MockObject $config;
	private PolicyService&MockObject $policyService;
	private IURLGenerator&MockObject $urlGenerator;
	private ITempManager&MockObject $tempManager;
	private LoggerInterface&MockObject $logger;
	private ICache&MockObject $crlCache;
	private CrlRevocationCheckerTestable $checker;
	private bool $externalValidationEnabled = true;
	private int $resolveCallCount = 0;

	protected function setUp(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->policyService
			->method('resolve')
			->willReturnCallback(function (string $policyKey): ResolvedPolicy {
				$this->resolveCallCount++;
				$this->assertSame(CrlValidationPolicy::KEY, $policyKey);

				return (new ResolvedPolicy())
					->setPolicyKey(CrlValidationPolicy::KEY)
					->setEffectiveValue($this->externalValidationEnabled);
			});
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->crlCache = $this->createMock(ICache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->crlCache);
		$ldapDownloader = $this->createStub(LdapCrlDownloader::class);

		$this->checker = new CrlRevocationCheckerTestable(
			$this->config,
			$this->policyService,
			$this->urlGenerator,
			$this->tempManager,
			$this->logger,
			$cacheFactory,
			$ldapDownloader,
			$this->createStub(IClientService::class),
		);
	}

	#[DataProvider('dataProviderCrlRevocationDateExtraction')]
	public function testExtractRevocationDateFromCrlText(
		string $crlText,
		array $serialNumbers,
		?string $expectedDate,
		string $description,
	): void {
		$result = $this->checker->publicExtractRevocationDateFromCrlText($crlText, $serialNumbers);

		$this->assertSame($expectedDate, $result, $description);
	}

	public static function dataProviderCrlRevocationDateExtraction(): array {
		$crlText = implode("\n", [
			'Revoked Certificates:',
			'    Serial Number: 0A',
			'        Revocation Date: Jan 28 12:34:56 2026 GMT',
			'    Serial Number: 0B',
			'        Revocation Date: Jan 29 01:02:03 2026 GMT',
		]);

		return [
			'Extract first revocation date' => [
				$crlText,
				['0A'],
				'2026-01-28T12:34:56+00:00',
				'Expected revocation date for serial 0A',
			],
			'Extract second revocation date with hex' => [
				$crlText,
				['0B', '0C'],
				'2026-01-29T01:02:03+00:00',
				'Expected revocation date for serial 0B',
			],
			'Revocation date not found' => [
				$crlText,
				['0D'],
				null,
				'No revocation date should be returned when serial not present',
			],
		];
	}

	#[DataProvider('dataProviderCrlExternalValidationDisabled')]
	public function testValidateReturnsDisabledWhenSettingOff(
		array $crlUrls,
		CrlValidationStatus $expectedStatus,
		string $description,
	): void {
		$this->mockExternalValidationEnabled(false);

		$this->config
			->method('getSystemValue')
			->with('trusted_domains', [])
			->willReturn([]);

		$result = $this->checker->validate($crlUrls, '');

		$this->assertSame($expectedStatus, $result['status'], $description);
	}

	public static function dataProviderCrlExternalValidationDisabled(): array {
		return [
			'all external HTTP URLs skipped' => [
				['http://crl.external.example.com/crl.crl'],
				CrlValidationStatus::DISABLED,
				'External HTTP CRL URL should return disabled when setting is off',
			],
			'all external LDAP URLs skipped' => [
				['ldap://ldap.external.example.com/cn=CRL,o=Example'],
				CrlValidationStatus::DISABLED,
				'External LDAP CRL URL should return disabled when setting is off',
			],
			'mix of external URLs all skipped' => [
				[
					'http://crl.external.example.com/crl.crl',
					'ldap://ldap.external.example.com/cn=CRL,o=Example',
				],
				CrlValidationStatus::DISABLED,
				'All external CRL URLs should return disabled when setting is off',
			],
			'empty URL list' => [
				[],
				CrlValidationStatus::DISABLED,
				'Empty URL list should return disabled when external validation is off',
			],
		];
	}

	public function testValidateReturnsNoUrlsForEmptyListWhenSettingOn(): void {
		$this->mockExternalValidationEnabled(true);

		$result = $this->checker->validate([], '');

		$this->assertSame(CrlValidationStatus::NO_URLS, $result['status'], 'Empty URL list should return no_urls when external validation is on');
	}

	public function testValidateDoesNotReturnDisabledWhenSettingOn(): void {
		$this->mockExternalValidationEnabled(true);

		$this->config->expects($this->atLeastOnce())
			->method('getSystemValue')
			->with('trusted_domains', [])
			->willReturn([]);

		// With the setting on, an inaccessible external URL should fail, not be skipped.
		$result = $this->checker->validate(['http://crl.unreachable.invalid/crl.crl'], '');

		$this->assertNotSame(CrlValidationStatus::DISABLED, $result['status'], 'Status should not be disabled when external validation is enabled');
	}

	public function testValidateResolvesPolicyForRequesterWhenProvided(): void {
		$resolved = (new ResolvedPolicy())
			->setPolicyKey(CrlValidationPolicy::KEY)
			->setEffectiveValue(false);
		$this->resolveCallCount = 0;

		$this->policyService
			->expects($this->once())
			->method('resolveForUserId')
			->with(CrlValidationPolicy::KEY, 'requester')
			->willReturn($resolved);

		$this->config->expects($this->atLeastOnce())
			->method('getSystemValue')
			->with('trusted_domains', [])
			->willReturn([]);

		$result = $this->checker->validate(['http://crl.external.example.com/crl.crl'], '', 'requester');

		$this->assertSame(CrlValidationStatus::DISABLED, $result['status']);
		$this->assertSame(0, $this->resolveCallCount);
	}

	public function testValidateChecksLocalUrlsEvenWhenExternalValidationDisabled(): void {
		$this->mockExternalValidationEnabled(false);

		// Make the domain trusted so isLocalCrlUrl returns true for this host.
		$this->config->expects($this->atLeastOnce())
			->method('getSystemValue')
			->with('trusted_domains', [])
			->willReturn(['cloud.example.com']);

		// A URL on the trusted (local) host must be attempted even when external
		// validation is disabled. It will fail here because there is no real CRL,
		// but it must NOT be counted as a disabled/skipped URL.
		$result = $this->checker->validate(
			['http://cloud.example.com/apps/libresign/crl/instance/1/openssl'],
			''
		);

		$this->assertNotSame(CrlValidationStatus::DISABLED, $result['status'], 'Local CRL URLs must not be skipped when external validation is disabled');
	}

	/**
	 * In a given request the CRL route resolves to one specific host. The tests
	 * below assert that the recognition pattern does not depend on that host.
	 */
	private function mockCrlRouteUrlGenerator(): void {
		$this->urlGenerator
			->method('linkToRouteAbsolute')
			->with('libresign.crl.getRevocationList', [
				'instanceId' => 'INSTANCEID',
				'generation' => 999999,
				'engineType' => 'ENGINETYPE',
			])
			->willReturn('https://cloud.example.com/apps/libresign/crl/libresign_INSTANCEID_999999_ENGINETYPE.crl');
	}

	#[DataProvider('dataProviderLocalCrlUrlsWithDifferentHosts')]
	public function testGetLocalCrlPatternMatchesAnyHost(
		string $url,
		string $expectedInstanceId,
		string $expectedGeneration,
		string $expectedEngineType,
	): void {
		// A certificate's embedded CRL DP host is fixed at issuance and may differ
		// from the current request host (e.g. signing through the API from another
		// origin). The pattern must still recognise the local CRL and capture its
		// instanceId / generation / engineType regardless of the host.
		$this->mockCrlRouteUrlGenerator();

		$pattern = $this->checker->publicGetLocalCrlPattern();

		$this->assertSame(1, preg_match($pattern, $url, $matches), 'Local CRL URL should match');
		$this->assertSame($expectedInstanceId, $matches[1], 'instanceId should be captured');
		$this->assertSame($expectedGeneration, $matches[2], 'generation should be captured');
		$this->assertSame($expectedEngineType, $matches[3], 'engineType should be captured');
	}

	public static function dataProviderLocalCrlUrlsWithDifferentHosts(): array {
		return [
			'same host' => ['https://cloud.example.com/apps/libresign/crl/libresign_abc123_4_o.crl', 'abc123', '4', 'o'],
			'different host and port' => ['http://localhost:9000/apps/libresign/crl/libresign_abc123_4_o.crl', 'abc123', '4', 'o'],
			'different host with index.php' => ['http://host.docker.internal:9000/index.php/apps/libresign/crl/libresign_abc123_4_o.crl', 'abc123', '4', 'o'],
		];
	}

	public function testGetLocalCrlPatternRejectsNonCrlUrls(): void {
		$this->mockCrlRouteUrlGenerator();

		$pattern = $this->checker->publicGetLocalCrlPattern();

		$this->assertDoesNotMatchRegularExpression(
			$pattern,
			'https://cloud.example.com/apps/libresign/crl/not-a-crl.txt',
			'A non-CRL path must not match the local CRL pattern',
		);
	}

	public function testGenerateLocalCrlMemoizesPerRequest(): void {
		$this->mockCrlRouteUrlGenerator();

		$crlService = $this->createMock(CrlService::class);
		$crlService->expects($this->once())
			->method('generateCrlDer')
			->with('abc123', 4, 'o')
			->willReturn('memoized-der');

		$this->checker->setCrlService($crlService);

		$url = 'https://cloud.example.com/apps/libresign/crl/libresign_abc123_4_o.crl';

		$this->assertSame('memoized-der', $this->checker->publicGenerateLocalCrl($url));
		$this->assertSame('memoized-der', $this->checker->publicGenerateLocalCrl($url));
	}

	public function testDownloadCrlContentCachesEncodedBinaryValue(): void {
		$binaryContent = "\x30\x82\x01\x00";

		$this->crlCache->expects($this->once())
			->method('get')
			->with(sha1('https://crl.example.com/current.crl'))
			->willReturn(null);

		$this->crlCache->expects($this->once())
			->method('set')
			->with(
				sha1('https://crl.example.com/current.crl'),
				'base64:' . base64_encode($binaryContent),
				86400
			);

		$this->checker->setRemoteCrlContent($binaryContent);

		$this->assertSame($binaryContent, $this->checker->publicDownloadCrlContent('https://crl.example.com/current.crl'));
	}

	public function testDownloadCrlContentDecodesEncodedCachedBinaryValue(): void {
		$binaryContent = "\x30\x82\x01\x00";

		$this->crlCache->expects($this->once())
			->method('get')
			->with(sha1('https://crl.example.com/current.crl'))
			->willReturn('base64:' . base64_encode($binaryContent));

		$this->crlCache->expects($this->never())
			->method('set');

		$this->assertSame($binaryContent, $this->checker->publicDownloadCrlContent('https://crl.example.com/current.crl'));
	}

	#[DataProvider('dataProviderIsSerialNumberInCrl')]
	public function testIsSerialNumberInCrlNormalizesSerialNumber(
		string $crlText,
		string $serialNumber,
		bool $expected,
		string $description,
	): void {
		$result = $this->checker->publicIsSerialNumberInCrl($crlText, $serialNumber);

		$this->assertSame($expected, $result, $description);
	}

	public static function dataProviderIsSerialNumberInCrl(): array {
		return [
			'exact uppercase match' => [
				"    Serial Number: AB\n",
				'AB',
				true,
				'Exact serial in CRL text should match',
			],
			'lowercase input normalised to uppercase' => [
				"    Serial Number: AB\n",
				'ab',
				true,
				'Lowercase serial input should be uppercased before comparison',
			],
			'leading zeros in input stripped before comparison' => [
				"    Serial Number: AB\n",
				'00AB',
				true,
				'Leading zeros in the input serial should be stripped',
			],
			'leading zeros in CRL covered by regex wildcard' => [
				"    Serial Number: 00AB\n",
				'AB',
				true,
				'Leading zeros in the CRL text are matched by the 0* regex wildcard',
			],
			'zero serial number preserved' => [
				"    Serial Number: 0\n",
				'0',
				true,
				'Serial number zero should match Serial Number: 0',
			],
			'all-zero input normalised to single zero' => [
				"    Serial Number: 0\n",
				'000',
				true,
				'All-zero input (000) should be normalised to 0',
			],
			'serial not present returns false' => [
				"    Serial Number: AB\n",
				'CD',
				false,
				'Serial absent from CRL text should not match',
			],
		];
	}

	private function mockExternalValidationEnabled(bool $enabled): void {
		$this->externalValidationEnabled = $enabled;
	}

	public function testGetParsedCrlTextCachesResultPerRequest(): void {
		$crlContent = 'FAKE-DER-CONTENT';
		$crlText = "Revoked Certificates:\n    Serial Number: 0A\n        Revocation Date: Jan 28 12:34:56 2026 GMT";

		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn(tempnam(sys_get_temp_dir(), 'crl_test_'));

		$this->checker->setExecOpenSslCrlResult([explode("\n", $crlText), 0]);

		$this->crlCache->expects($this->once())
			->method('get')
			->willReturn(null);
		$this->crlCache->expects($this->once())
			->method('set');

		$first = $this->checker->publicGetParsedCrlText($crlContent);
		$second = $this->checker->publicGetParsedCrlText($crlContent);

		$this->assertSame($first, $second, 'Second call must return cached result');
	}

	public function testGetParsedCrlTextReturnsDistributedCacheHit(): void {
		$crlContent = 'FAKE-DER-CONTENT';
		$cachedText = 'already-parsed-text';

		$this->crlCache->expects($this->once())
			->method('get')
			->with('parsed_text:' . sha1($crlContent))
			->willReturn($cachedText);

		$this->tempManager->expects($this->never())
			->method('getTemporaryFile');

		$result = $this->checker->publicGetParsedCrlText($crlContent);

		$this->assertSame($cachedText, $result);
	}

	public function testBuildValidationCacheKeyIsDeterministic(): void {
		$serials = ['AB', 'ab'];
		$crlContent = 'SOME-DER-CONTENT';

		$key1 = $this->checker->publicBuildValidationCacheKey($serials, $crlContent);
		$key2 = $this->checker->publicBuildValidationCacheKey($serials, $crlContent);

		$this->assertSame($key1, $key2, 'Same inputs must produce same cache key');
	}

	public function testBuildValidationCacheKeyDiffersForDifferentSerials(): void {
		$crlContent = 'SOME-DER-CONTENT';

		$key1 = $this->checker->publicBuildValidationCacheKey(['AA'], $crlContent);
		$key2 = $this->checker->publicBuildValidationCacheKey(['BB'], $crlContent);

		$this->assertNotSame($key1, $key2, 'Different serials must produce different cache keys');
	}

	public function testBuildValidationCacheKeyDiffersForDifferentCrlContent(): void {
		$serials = ['AB'];

		$key1 = $this->checker->publicBuildValidationCacheKey($serials, 'CONTENT-A');
		$key2 = $this->checker->publicBuildValidationCacheKey($serials, 'CONTENT-B');

		$this->assertNotSame($key1, $key2, 'Different CRL content must produce different cache keys');
	}

	public function testGenerateLocalCrlLogsDebugWhenAlreadyInProgress(): void {
		$this->mockCrlRouteUrlGenerator();

		$exception = new CrlGenerationInProgressException('CRL generation is already in progress for abc123/4/o');
		$crlService = $this->createMock(CrlService::class);
		$crlService->expects($this->once())
			->method('generateCrlDer')
			->willThrowException($exception);

		$this->checker->setCrlService($crlService);

		$this->logger->expects($this->never())->method('warning');
		$this->logger->expects($this->once())
			->method('debug')
			->with(
				'Local CRL generation is already in progress',
				['reason' => $exception->getMessage()]
			);

		$url = 'https://cloud.example.com/apps/libresign/crl/libresign_abc123_4_o.crl';
		$result = $this->checker->publicGenerateLocalCrl($url);

		$this->assertNull($result);
	}

	public function testGenerateLocalCrlLogsWarningForUntypedExceptionMentioningInProgress(): void {
		$this->mockCrlRouteUrlGenerator();

		$crlService = $this->createMock(CrlService::class);
		$crlService->expects($this->once())
			->method('generateCrlDer')
			->willThrowException(new \RuntimeException('Upstream job is already in progress'));

		$this->checker->setCrlService($crlService);

		$this->logger->expects($this->never())->method('debug');
		$this->logger->expects($this->once())->method('warning');

		$url = 'https://cloud.example.com/apps/libresign/crl/libresign_abc123_4_o.crl';
		$result = $this->checker->publicGenerateLocalCrl($url);

		$this->assertNull($result);
	}

}
