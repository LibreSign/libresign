<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\SetupCheck;

if (!function_exists('OCA\Libresign\SetupCheck\file_exists')) {
	function file_exists(string $filename): bool {
		return \OCA\Libresign\Tests\Mock\FileSystemMock::fileExists($filename);
	}
}

if (!function_exists('OCA\Libresign\SetupCheck\exec')) {
	function exec(string $command, &$output = null, &$result_code = null): string|false {
		return \OCA\Libresign\Tests\Mock\ExecMock::exec($command, $output, $result_code);
	}
}

namespace OCA\Libresign\Tests\Unit\SetupCheck;

use OCA\Libresign\Helper\JavaHelper;
use OCA\Libresign\Service\Install\InstallService;
use OCA\Libresign\Service\Install\SetupTrustMode;
use OCA\Libresign\Service\Install\SignSetupService;
use OCA\Libresign\SetupCheck\JavaSetupCheck;
use OCA\Libresign\Tests\Mock\ExecMock;
use OCA\Libresign\Tests\Mock\FileSystemMock;
use OCA\Libresign\Vendor\LibreSign\WhatOSAmI\OperatingSystem;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class JavaSetupCheckTest extends TestCase {
	private IL10N&MockObject $l10n;
	private JavaHelper&MockObject $javaHelper;
	private SignSetupService&MockObject $signSetupService;
	private IURLGenerator&MockObject $urlGenerator;
	private IAppManager&MockObject $appManager;
	private LoggerInterface&MockObject $logger;
	private IConfig&MockObject $systemConfig;
	private OperatingSystem&MockObject $operatingSystem;

	protected function setUp(): void {
		parent::setUp();
		FileSystemMock::$files = [];
		ExecMock::$commands = [];

		$this->l10n = $this->createMock(IL10N::class);
		$this->javaHelper = $this->createMock(JavaHelper::class);
		$this->signSetupService = $this->createMock(SignSetupService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->systemConfig = $this->createMock(IConfig::class);
		$this->operatingSystem = $this->createMock(OperatingSystem::class);
	}

	protected function tearDown(): void {
		FileSystemMock::$files = [];
		ExecMock::$commands = [];
		parent::tearDown();
	}

	private function getInstance(): JavaSetupCheck {
		return new JavaSetupCheck(
			$this->l10n,
			$this->javaHelper,
			$this->signSetupService,
			$this->urlGenerator,
			$this->appManager,
			$this->logger,
			$this->operatingSystem,
			$this->systemConfig
		);
	}

	public function testJavaNotInstalled(): void {
		$this->javaHelper->method('getJavaPath')->willReturn('');
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string): string => $string);

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertSame('Java not installed', $result->getDescription());
	}

	public function testJavaBinaryNotFound(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = false;

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Java binary not found', $result->getDescription());
	}

	private static function javaVersionBanner(): string {
		return 'openjdk version "' . explode('+', InstallService::JAVA_URL_PATH_NAME)[0] . '" 2025-07-15 LTS';
	}

	private static function javaVersionOutput(): array {
		return [
			self::javaVersionBanner(),
			'OpenJDK Runtime Environment Temurin-' . InstallService::JAVA_URL_PATH_NAME . ' (build ' . InstallService::JAVA_URL_PATH_NAME . '-LTS)',
		];
	}

	public function testJavaVersionBuildMustMatchThePinnedRelease(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;
		$wrongBuild = explode('+', InstallService::JAVA_URL_PATH_NAME)[0] . '+9999';
		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => [self::javaVersionBanner(), 'OpenJDK Runtime Environment Temurin-' . $wrongBuild . ' (build ' . $wrongBuild . '-LTS)'],
			'result_code' => 0,
		];
		$this->signSetupService->method('verify')->willReturn([]);
		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));
		$result = $this->getInstance()->run();
		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString($wrongBuild, $result->getDescription());
		$this->assertStringContainsString(InstallService::JAVA_URL_PATH_NAME, $result->getDescription());
	}

	public function testJavaVersionInvalid(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;
		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => ['openjdk version "11.0.18"'],
			'result_code' => 0
		];
		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = UTF-8'],
			'result_code' => 0
		];

		$this->signSetupService->method('verify')->willReturn([]);

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Invalid java version', $result->getDescription());
	}

	public function testJavaSuccess(): void {
		$javaPath = '/fake/java';
		$this->operatingSystem->expects($this->never())
			->method('getSELinuxStatus');
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;
		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0
		];
		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = UTF-8'],
			'result_code' => 0
		];

		$this->signSetupService->method('verify')->willReturn([]);

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('success', $result->getSeverity());
		$this->assertStringContainsString('Java version: ' . self::javaVersionBanner(), $result->getDescription());
		$this->assertStringContainsString('Java binary: ' . $javaPath, $result->getDescription());
	}

	public function testJavaVerifyResourceIntegrityFails(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['HASH_FILE_ERROR' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with($this->anything(), 'java')
			->willReturn($verifyResult);

		$this->logger->expects($this->once())
			->method('error')
			->with('Unable to verify binary integrity', ['result' => $verifyResult]);

		$this->appManager->expects($this->atLeastOnce())->method('isEnabledForUser')->with('logreader')->willReturn(false);

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Unable to verify binary integrity', $result->getDescription());
	}

	public function testJavaExecutionFails(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => ['some error output'],
			'result_code' => 1
		];

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertSame('Failure to check Java version.', $result->getDescription());
	}

	public function testJavaEmptyOutput(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => [],
			'result_code' => 0
		];

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Failed to execute Java', $result->getDescription());
	}

	public static function selinuxStatusProvider(): array {
		return [
			'enforcing' => [OperatingSystem::SELINUX_ENFORCING],
			'permissive' => [OperatingSystem::SELINUX_PERMISSIVE],
			'unavailable' => [OperatingSystem::SELINUX_UNAVAILABLE],
			'unknown' => [OperatingSystem::SELINUX_UNKNOWN],
		];
	}

	#[DataProvider('selinuxStatusProvider')]
	public function testJavaExecutionFailsWithSELinux(string $status): void {
		$javaPath = '/fake/java';

		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->method('getSystemValueBool')->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => ['Permission denied'],
			'result_code' => 1,
		];

		$this->operatingSystem->expects($this->once())
			->method('getSELinuxStatus')
			->willReturn($status);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('error', $result->getSeverity());

		if ($status === OperatingSystem::SELINUX_ENFORCING) {
			$this->assertStringContainsString('SELinux is enforcing', $result->getDescription());
			$this->assertStringContainsString('SELinux audit logs', $result->getDescription());
		} else {
			$this->assertSame('Failure to check Java version.', $result->getDescription());
		}
	}

	#[DataProvider('selinuxStatusProvider')]
	public function testJavaEmptyOutputWithSELinux(string $status): void {
		$javaPath = '/fake/java';

		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->method('getSystemValueBool')->willReturn(false);

		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => [],
			'result_code' => 0,
		];

		$this->operatingSystem->expects($this->once())
			->method('getSELinuxStatus')
			->willReturn($status);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('error', $result->getSeverity());

		if ($status === OperatingSystem::SELINUX_ENFORCING) {
			$this->assertStringContainsString('SELinux is enforcing', $result->getDescription());
			$this->assertStringContainsString('SELinux audit logs', $result->getDescription());
		} else {
			$this->assertStringContainsString('Failed to execute Java', $result->getDescription());
		}
	}

	public function testJavaEncodingNotFound(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0
		];

		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['alguma outra coisa'],
			'result_code' => 0
		];

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Java encoding not found', $result->getDescription());
	}

	public function testJavaEncodingNonUtf8(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->method('verify')->willReturn([]);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0
		];

		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = ISO-8859-1'],
			'result_code' => 0
		];

		$this->l10n
			->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('info', $result->getSeverity());
		$this->assertStringContainsString('Non-UTF-8 encoding detected', $result->getDescription());
		$this->assertStringContainsString('ISO-8859-1', $result->getDescription());
	}

	public function testGetName(): void {
		$instance = $this->getInstance();
		$this->assertSame('Java', $instance->getName());
	}

	public function testGetCategory(): void {
		$instance = $this->getInstance();
		$this->assertSame('system', $instance->getCategory());
	}

	public function testVerifyResourceIntegritySignatureDataNotFoundWithoutDebug(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['SIGNATURE_DATA_NOT_FOUND' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Binary integrity signature data not found', $result->getDescription());
		$this->assertStringContainsString('running from source code', $result->getLinkToDoc());
	}

	public function testVerifyResourceIntegrityEmptySignatureDataWithoutDebug(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['EMPTY_SIGNATURE_DATA' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Binary integrity signature data is empty', $result->getDescription());
	}

	public function testVerifyResourceIntegritySignatureDataNotFoundWithDebug(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(true);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['SIGNATURE_DATA_NOT_FOUND' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0
		];
		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = UTF-8'],
			'result_code' => 0
		];

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('success', $result->getSeverity());
	}

	public function testDebugModeUsesProductionSignatureWhenValid(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')
			->with('debug', false)
			->willReturn(true);

		FileSystemMock::$files[$javaPath] = true;
		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0,
		];
		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = UTF-8'],
			'result_code' => 0,
		];

		$this->signSetupService->expects($this->once())
			->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn([]);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('success', $result->getSeverity());
	}

	public function testDebugModeFallsBackToLocalCertificate(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')
			->with('debug', false)
			->willReturn(true);

		FileSystemMock::$files[$javaPath] = true;
		ExecMock::$commands[$javaPath . ' -version 2>&1'] = [
			'output' => self::javaVersionOutput(),
			'result_code' => 0,
		];
		ExecMock::$commands[$javaPath . ' -XshowSettings:properties -version 2>&1'] = [
			'output' => ['native.encoding = UTF-8'],
			'result_code' => 0,
		];

		$this->signSetupService->expects($this->exactly(2))
			->method('verify')
			->willReturnCallback(
				static function (string $architecture, string $resource, SetupTrustMode $mode): array {
					self::assertSame(php_uname('m'), $architecture);
					self::assertSame('java', $resource);
					return $mode === SetupTrustMode::Production
						? ['HASH_FILE_ERROR' => 'Production certificate validation failed']
						: [];
				}
			);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('success', $result->getSeverity());
	}

	public function testDebugModeDoesNotFallbackForInvalidHash(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')
			->with('debug', false)
			->willReturn(true);

		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = [
			'INVALID_HASH' => [
				'java' => [
					'expected' => 'expected',
					'current' => 'current',
				],
			],
		];

		$this->signSetupService->expects($this->once())
			->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('error', $result->getSeverity());
	}

	public function testDebugModeReturnsLocalIntegrityFailureAfterFallback(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')
			->with('debug', false)
			->willReturn(true);

		FileSystemMock::$files[$javaPath] = true;

		$this->signSetupService->expects($this->exactly(2))
			->method('verify')
			->willReturnCallback(
				static function (string $architecture, string $resource, SetupTrustMode $mode): array {
					self::assertSame(php_uname('m'), $architecture);
					self::assertSame('java', $resource);
					if ($mode === SetupTrustMode::Production) {
						return ['HASH_FILE_ERROR' => 'Production certificate validation failed'];
					}
					return [
						'INVALID_HASH' => [
							'java' => [
								'expected' => 'expected',
								'current' => 'current',
							],
						],
					];
				}
			);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$result = $this->getInstance()->run();

		$this->assertSame('error', $result->getSeverity());
	}

	public function testVerifyResourceIntegrityHashFileErrorWithDebug(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(true);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['HASH_FILE_ERROR' => true];
		$modes = [];
		$this->signSetupService->expects($this->exactly(2))
			->method('verify')
			->willReturnCallback(
				static function (string $architecture, string $resource, SetupTrustMode $mode) use (&$modes, $verifyResult): array {
					self::assertSame(php_uname('m'), $architecture);
					self::assertSame('java', $resource);
					$modes[] = $mode;
					return $verifyResult;
				}
			);

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame([SetupTrustMode::Production, SetupTrustMode::Development], $modes);
		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Unable to verify binary integrity', $result->getDescription());
		$this->assertStringContainsString('Check your nextcloud.log file', $result->getLinkToDoc());
	}

	public function testVerifyResourceIntegrityHashFileErrorWithoutDebugWithLogReader(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['HASH_FILE_ERROR' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		$this->appManager->expects($this->atLeastOnce())->method('isEnabledForUser')->with('logreader')->willReturn(true);

		$this->urlGenerator->expects($this->atLeastOnce())->method('linkToRouteAbsolute')
			->with('settings.adminsettings.form', ['section' => 'logging'])
			->willReturn('https://example.com/settings/logging');

		$this->logger->expects($this->once())
			->method('error')
			->with('Unable to verify binary integrity', $this->anything());

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Unable to verify binary integrity', $result->getDescription());
		$this->assertStringContainsString('Check your nextcloud.log file on', $result->getLinkToDoc());
	}

	public function testVerifyResourceIntegrityHashFileErrorWithoutDebugAndNoLogReader(): void {
		$javaPath = '/fake/java';
		$this->javaHelper->method('getJavaPath')->willReturn($javaPath);
		$this->systemConfig->expects($this->atLeastOnce())->method('getSystemValueBool')->with('debug', false)->willReturn(false);
		FileSystemMock::$files[$javaPath] = true;

		$verifyResult = ['HASH_FILE_ERROR' => true];
		$this->signSetupService->expects($this->atLeastOnce())->method('verify')
			->with(php_uname('m'), 'java', SetupTrustMode::Production)
			->willReturn($verifyResult);

		$this->appManager->expects($this->atLeastOnce())->method('isEnabledForUser')->with('logreader')->willReturn(false);

		$this->logger->expects($this->once())
			->method('error')
			->with('Unable to verify binary integrity', $this->anything());

		$this->l10n->method('t')->willReturnCallback(fn (string $string, $params = []): string => vsprintf($string, $params));

		$instance = $this->getInstance();
		$result = $instance->run();

		$this->assertSame('error', $result->getSeverity());
		$this->assertStringContainsString('Unable to verify binary integrity', $result->getDescription());
		$this->assertStringContainsString('Check your nextcloud.log file', $result->getLinkToDoc());
	}
}
