<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\CertificateEngine\CfsslHandler;
use OCA\Libresign\Handler\CertificateEngine\IEngineHandler;
use OCA\Libresign\Handler\CertificateEngine\OpenSslHandler;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\Install\DependencyDownloader;
use OCA\Libresign\Service\Install\DependencyReleaseChecksums;
use OCA\Libresign\Service\Install\DependencyStorage;
use OCA\Libresign\Service\Install\InstallProcessManager;
use OCA\Libresign\Service\Install\InstallProgressStore;
use OCA\Libresign\Service\Install\InstallService;
use OCA\Libresign\Service\Install\InstallTarget;
use OCA\Libresign\Service\Install\JSignPdfRelease;
use OCA\Libresign\Service\Install\SignSetupService;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class InstallServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private InstallProgressStore&MockObject $progressStore;
	private DependencyDownloader&MockObject $dependencyDownloader;
	private CertificateEngineFactory&MockObject $certificateEngineFactory;
	private IAppConfig&MockObject $appConfig;
	private LoggerInterface&MockObject $logger;
	private SignSetupService&MockObject $signSetupService;
	private DependencyStorage&MockObject $dependencyStorage;
	private CaIdentifierService&MockObject $caIdentifierService;
	private InstallProcessManager&MockObject $installProcessManager;

	protected function getInstallService(): InstallService {
		$this->progressStore = $this->createMock(InstallProgressStore::class);
		$this->dependencyDownloader = $this->createMock(DependencyDownloader::class);
		$this->certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->signSetupService = $this->createMock(SignSetupService::class);
		$this->dependencyStorage = $this->createMock(DependencyStorage::class);
		$this->caIdentifierService = $this->createMock(CaIdentifierService::class);
		$this->installProcessManager = $this->createMock(InstallProcessManager::class);

		return new InstallService(
			$this->progressStore,
			$this->dependencyDownloader,
			$this->certificateEngineFactory,
			$this->appConfig,
			$this->logger,
			$this->signSetupService,
			$this->dependencyStorage,
			$this->caIdentifierService,
			$this->installProcessManager,
		);
	}

	public function testIsDownloadWipChecksResourcesAfterEmptyProgress(): void {
		$installService = $this->getInstallService();

		$this->progressStore->method('get')
			->willReturnCallback(
				static fn (InstallTarget $_target, string $resource): array
					=> $resource === 'jsignpdf' ? ['pid' => 123] : [],
			);
		$this->installProcessManager->method('findRunningPid')
			->willReturnCallback(
				static fn (string $resource): int => $resource === 'jsignpdf' ? 123 : 0,
			);

		$this->assertTrue($installService->isDownloadWip());
	}

	#[DataProvider('provideSignatureEngines')]
	public function testAsyncJavaInstallDelegatesResourceAndNormalizedTarget(string $signatureEngine): void {
		$installService = $this->getInstallService();
		$this->appConfig->method('getValueString')
			->with(Application::APP_ID, 'signature_engine', 'JSignPdf')
			->willReturn($signatureEngine);

		$this->installProcessManager->expects($this->once())
			->method('start')
			->with(
				'java',
				$this->callback(
					static function (InstallTarget $target): bool {
						self::assertSame(InstallTarget::normalizeArchitecture(php_uname('m')), $target->architecture());
						return true;
					},
				),
			)
			->willReturn(123);

		$installService->installJava(true);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function provideSignatureEngines(): array {
		return [
			'PhpNative' => ['PhpNative'],
			'JSignPdf' => ['JSignPdf'],
		];
	}

	public function testAsyncJSignPdfInstallIsSkippedForPhpNative(): void {
		$installService = $this->getInstallService();
		$this->appConfig->expects($this->atLeastOnce())->method('getValueString')
			->with(Application::APP_ID, 'signature_engine', 'JSignPdf')
			->willReturn('PhpNative');
		$this->installProcessManager->expects($this->never())->method('start');

		$installService->installJSignPdf(true);
	}

	public function testAsyncInstallStoresActionableErrorWhenProcessDoesNotStart(): void {
		$installService = $this->getInstallService();
		$this->progressStore->method('get')->willReturn([]);
		$this->installProcessManager->method('start')->willReturn(null);

		$this->progressStore->expects($this->once())
			->method('set')
			->with(
				$this->isInstanceOf(InstallTarget::class),
				'java',
				$this->callback(
					static fn (array $data): bool
						=> str_contains($data['error'] ?? '', 'could not start the background installer'),
				),
			);

		$installService->installJava(true);
	}

	#[DataProvider('provideSupportedArchitectures')]
	public function testInstallCfsslResolvesReleaseAssetsForSupportedArchitectures(
		string $libresignArch,
		string $cfsslArch,
	): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('CFSSL installation is supported on Linux only.');
		}

		$installService = $this->getInstallService();
		$installService->setArchitecture($libresignArch);

		$version = InstallService::CFSSL_VERSION;
		$artifact = sprintf('cfssl_%s_linux_%s', $version, $cfsslArch);
		$releaseBaseUrl = sprintf('https://github.com/cloudflare/cfssl/releases/download/v%s', $version);

		$this->signSetupService->method('verify')->willReturn(['missing']);

		$folderMock = $this->createMock(ISimpleFolder::class);
		$fileMock = $this->createMock(ISimpleFile::class);
		$this->dependencyStorage->method('resourceFolder')->willReturn($folderMock);
		$folderMock->expects($this->atLeastOnce())->method('newFile')->with('cfssl')->willReturn($fileMock);

		$tmpFile = $this->createExecutableTempFile();
		$this->dependencyStorage->expects($this->atLeastOnce())->method('pathOfFile')->with($fileMock)->willReturn($tmpFile);
		$this->dependencyStorage->expects($this->atLeastOnce())->method('pathOfFolder')->with($folderMock)->willReturn(dirname($tmpFile));

		$this->dependencyDownloader->expects($this->once())
			->method('download')
			->with(
				$releaseBaseUrl . '/' . $artifact,
				'cfssl ' . $cfsslArch,
				$tmpFile,
				DependencyReleaseChecksums::sha256($artifact),
				'sha256',
				$this->callback('is_callable'),
			);

		$this->appConfig->expects($this->once())
			->method('setValueString')
			->with(Application::APP_ID, 'cfssl_bin', dirname($tmpFile) . '/cfssl');

		try {
			$installService->installCfssl();
		} finally {
			@unlink($tmpFile);
		}
	}

	/**
	 * @param class-string<IEngineHandler> $engineClass
	 * @param array<string, string> $differences
	 */
	#[DataProvider('provideCfsslServerStop')]
	public function testInstallCfsslStopsTheServerThatRunsTheReplacedBinary(
		string $engineClass,
		array $differences,
		bool $shouldStop,
	): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('CFSSL installation is supported on Linux only.');
		}

		$installService = $this->getInstallService();
		$installService->setArchitecture('x86_64');
		$this->signSetupService->method('verify')->willReturn($differences);
		$this->appConfig->method('getValueString')->willReturn('/path/to/cfssl');

		$tmpFile = $this->createExecutableTempFile();
		$this->dependencyStorage->method('resourceFolder')->willReturn($this->createStub(ISimpleFolder::class));
		$this->dependencyStorage->method('pathOfFile')->willReturn($tmpFile);
		$this->dependencyStorage->method('pathOfFolder')->willReturn(dirname($tmpFile));

		$stopped = false;
		$engine = $this->createStub($engineClass);
		if ($engine instanceof CfsslHandler) {
			$engine->method('stopIfRunning')
				->willReturnCallback(static function () use (&$stopped): void {
					$stopped = true;
				});
		}
		$this->certificateEngineFactory->method('getEngine')->willReturn($engine);

		try {
			$installService->installCfssl();
		} finally {
			@unlink($tmpFile);
		}

		$this->assertSame($shouldStop, $stopped);
	}

	public static function provideCfsslServerStop(): \Generator {
		yield 'binary replaced while CFSSL is the engine' => [CfsslHandler::class, ['missing' => ''], true];
		yield 'binary already up to date' => [CfsslHandler::class, [], false];
		yield 'binary replaced while OpenSSL is the engine' => [OpenSslHandler::class, ['missing' => ''], false];
	}

	#[DataProvider('providePinnedJavaArchives')]
	public function testJavaDownloadsUsePinnedReleaseChecksum(string $architecture, string $distro, string $archiveArchitecture): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('Java installation is supported on Linux only.');
		}
		$service = $this->getInstallService()->setArchitecture($architecture);
		$service->setDistro($distro);
		$archive = sprintf('OpenJDK21U-jre_%s_%s_hotspot_%s.tar.gz', $archiveArchitecture, $distro, str_replace('+', '_', InstallService::JAVA_URL_PATH_NAME));
		$url = 'https://github.com/adoptium/temurin21-binaries/releases/download/jdk-' . InstallService::JAVA_URL_PATH_NAME . '/' . $archive;
		$this->expectArchiveDownload($archive, $url, 'java ' . $architecture . ' ' . $distro, DependencyReleaseChecksums::sha256($archive));
		$service->installJava();
	}

	public static function providePinnedJavaArchives(): array {
		return [
			'x86_64 linux' => ['x86_64', 'linux', 'x64'],
			'x86_64 alpine' => ['x86_64', 'alpine-linux', 'x64'],
			'aarch64 linux' => ['aarch64', 'linux', 'aarch64'],
			'aarch64 alpine' => ['aarch64', 'alpine-linux', 'aarch64'],
		];
	}

	public function testJSignPdfDownloadUsesPinnedReleaseChecksum(): void {
		$service = $this->getInstallService();
		$this->appConfig->expects($this->atLeastOnce())->method('getValueString')
			->with(Application::APP_ID, 'signature_engine', 'JSignPdf')
			->willReturn('JSignPdf');
		$this->expectArchiveDownload(
			JSignPdfRelease::archiveName(),
			JSignPdfRelease::downloadUrl(),
			'JSignPdf',
			DependencyReleaseChecksums::sha256(JSignPdfRelease::archiveName()),
		);
		$service->installJSignPdf();
	}

	private function expectArchiveDownload(string $archive, string $url, string $name, string $hash): void {
		$this->signSetupService->method('verify')->willReturn(['missing']);
		$folder = $this->createMock(ISimpleFolder::class);
		$file = $this->createMock(ISimpleFile::class);
		$this->dependencyStorage->method('resourceFolder')->willReturn($folder);
		$folder->method('getFile')->with($archive)->willReturn($file);
		$path = '/synthetic/' . $archive;
		$this->dependencyStorage->method('pathOfFile')->with($file)->willReturn($path);
		// Stop at the verified download boundary; no extraction or real filesystem writes.
		$this->dependencyDownloader->expects($this->once())->method('download')
			->with($url, $name, $path, $hash, 'sha256', $this->callback('is_callable'))
			->willThrowException(new \RuntimeException('Expected download boundary'));
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Expected download boundary');
	}

	private function createExecutableTempFile(): string {
		$tmpFile = tempnam(sys_get_temp_dir(), 'cfssl-test-');
		$this->assertNotFalse($tmpFile);
		$this->assertTrue(chmod($tmpFile, 0700));

		return $tmpFile;
	}

	#[DataProvider('provideUninstall')]
	public function testUninstallForgetsTheDependency(string $method, string $pathKey, bool $folderIsMissing): void {
		$installService = $this->getInstallService();
		$config = [$pathKey => '/path/of/the/dependency', 'unrelated' => 'value'];
		$this->appConfig->method('getValueString')
			->willReturnCallback(static function (string $_app, string $key, string $default = '') use (&$config): string {
				return $config[$key] ?? $default;
			});
		$this->appConfig->method('deleteKey')
			->willReturnCallback(static function (string $_app, string $key) use (&$config): void {
				unset($config[$key]);
			});
		$folder = $this->createMock(ISimpleFolder::class);
		$delete = $folder->expects($this->once())->method('delete');
		if ($folderIsMissing) {
			$delete->willThrowException(new NotFoundException());
		}
		$this->dependencyStorage->method('resourceFolder')->willReturn($folder);

		$installService->{$method}();

		$this->assertSame(['unrelated' => 'value'], $config);
	}

	public static function provideUninstall(): \Generator {
		$dependencies = [
			'java' => ['uninstallJava', 'java_path'],
			'jsignpdf' => ['uninstallJSignPdf', 'jsignpdf_path'],
			'jsignpdf from an old version' => ['uninstallJSignPdf', 'jsignpdf_jar_path'],
			'pdftk' => ['uninstallPdftk', 'pdftk_path'],
			'cfssl' => ['uninstallCfssl', 'cfssl_bin'],
		];
		foreach ($dependencies as $name => [$method, $pathKey]) {
			yield $name => [$method, $pathKey, false];
			yield $name . ', folder already gone' => [$method, $pathKey, true];
		}
	}

	public function testSetArchitectureRejectsUnsupportedArchitecture(): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('CFSSL installation is supported on Linux only.');
		}

		$installService = $this->getInstallService();

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Unsupported architecture "armv7l". Supported architectures: x86_64, aarch64');

		$installService->setArchitecture('armv7l');
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideSupportedArchitectures(): array {
		return [
			'x86_64 / amd64' => ['x86_64', 'amd64'],
			'aarch64 / arm64' => ['aarch64', 'arm64'],
		];
	}
}
