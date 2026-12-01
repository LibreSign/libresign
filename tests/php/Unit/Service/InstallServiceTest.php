<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\CaIdentifierService;
use OCA\Libresign\Service\Install\DependencyDownloader;
use OCA\Libresign\Service\Install\DependencyStorage;
use OCA\Libresign\Service\Install\InstallProcessManager;
use OCA\Libresign\Service\Install\InstallProgressStore;
use OCA\Libresign\Service\Install\InstallService;
use OCA\Libresign\Service\Install\InstallTarget;
use OCA\Libresign\Service\Install\JSignPdfRelease;
use OCA\Libresign\Service\Install\SignSetupService;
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
					static fn (InstallTarget $target): bool
						=> $target->architecture() === InstallTarget::normalizeArchitecture(php_uname('m')),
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
		$this->appConfig->method('getValueString')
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
		string $expectedHash,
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
		$folderMock->method('newFile')->with('cfssl')->willReturn($fileMock);

		$tmpFile = $this->createExecutableTempFile();
		$this->dependencyStorage->method('pathOfFile')->with($fileMock)->willReturn($tmpFile);
		$this->dependencyStorage->method('pathOfFolder')->with($folderMock)->willReturn(dirname($tmpFile));

		$this->dependencyDownloader->expects($this->once())
			->method('download')
			->with(
				$releaseBaseUrl . '/' . $artifact,
				'cfssl ' . $cfsslArch,
				$tmpFile,
				$expectedHash,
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

	#[DataProvider('providePinnedJavaArchives')]
	public function testJavaDownloadsUsePinnedReleaseChecksum(string $architecture, string $distro, string $archiveArchitecture, string $expectedHash): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('Java installation is supported on Linux only.');
		}
		$service = $this->getInstallService()->setArchitecture($architecture);
		$service->setDistro($distro);
		$archive = sprintf('OpenJDK21U-jre_%s_%s_hotspot_%s.tar.gz', $archiveArchitecture, $distro, str_replace('+', '_', InstallService::JAVA_URL_PATH_NAME));
		$url = 'https://github.com/adoptium/temurin21-binaries/releases/download/jdk-' . InstallService::JAVA_URL_PATH_NAME . '/' . $archive;
		$this->expectArchiveDownload($archive, $url, 'java ' . $architecture . ' ' . $distro, $expectedHash);
		$service->installJava();
	}

	public static function providePinnedJavaArchives(): array {
		return [
			'x86_64 linux' => ['x86_64', 'linux', 'x64', '968c283e104059dae86ea1d670672a80170f27a39529d815843ec9c1f0fa2a03'],
			'x86_64 alpine' => ['x86_64', 'alpine-linux', 'x64', 'f499e2d5c596fd531c8427b2fb207c9eeabed783adad32aeed64b03dd476a231'],
			'aarch64 linux' => ['aarch64', 'linux', 'aarch64', 'f54f6e2a907c4aef95ce6d7388474c6d5d87ae87899dd309561672bcfda9121e'],
			'aarch64 alpine' => ['aarch64', 'alpine-linux', 'aarch64', 'f495749fce8d8974323f30428c1183168f90592dc90bb94c96edab33ffccc94e'],
		];
	}

	public function testJSignPdfDownloadUsesPinnedReleaseChecksum(): void {
		$service = $this->getInstallService();
		$this->appConfig->method('getValueString')
			->with(Application::APP_ID, 'signature_engine', 'JSignPdf')
			->willReturn('JSignPdf');
		$this->expectArchiveDownload(
			JSignPdfRelease::archiveName(),
			JSignPdfRelease::downloadUrl(),
			'JSignPdf',
			'd1b4b1b2a40c5617b009b40b427047ad77b41e6d3ea367f84ea34035cd35263d',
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
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function provideSupportedArchitectures(): array {
		return [
			'x86_64 / amd64' => ['x86_64', 'amd64', '0f35f42860362c109da24acb16f87e1857f005dfc4b531693993e74433209424'],
			'aarch64 / arm64' => ['aarch64', 'arm64', 'ff898d779d3b59c18013a82d30586778318e5dabad9b9955d6e99c4068aad119'],
		];
	}
}
