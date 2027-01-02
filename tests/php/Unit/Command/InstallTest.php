<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Command;

use InvalidArgumentException;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Command\Install;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Install\InstallService;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class InstallTest extends TestCase {
	private InstallService&MockObject $installService;
	private IAppConfig&MockObject $appConfig;
	private CommandTester $tester;

	#[\Override]
	protected function setUp(): void {
		$this->installService = $this->createMock(InstallService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->with('debug', false)
			->willReturn(false);
		$this->installService->method('getAvailableResources')
			->willReturn(['java', 'jsignpdf', 'pdftk', 'cfssl']);

		$this->tester = new CommandTester(new Install(
			$this->installService,
			$this->createStub(LoggerInterface::class),
			$this->appConfig,
			$config,
		));
	}

	#[DataProvider('singleResourceProvider')]
	public function testInstallsRequestedResource(string $option, string $resource): void {
		$this->installService->expects($this->once())
			->method('install')
			->with($resource);

		$status = $this->tester->execute([$option => true]);

		$this->assertSame(Command::SUCCESS, $status);
	}

	public static function singleResourceProvider(): array {
		return [
			'java' => ['--java', 'java'],
			'jsignpdf' => ['--jsignpdf', 'jsignpdf'],
			'pdftk' => ['--pdftk', 'pdftk'],
			'cfssl' => ['--cfssl', 'cfssl'],
		];
	}

	#[DataProvider('architectureProvider')]
	public function testNormalizesArchitectureAlias(string $input, string $expected): void {
		$this->installService->expects($this->once())
			->method('setArchitecture')
			->with($expected)
			->willReturnSelf();
		$this->installService->expects($this->once())
			->method('install')
			->with('java');

		$status = $this->tester->execute([
			'--java' => true,
			'--architecture' => $input,
		]);

		$this->assertSame(Command::SUCCESS, $status);
	}

	public static function architectureProvider(): array {
		return [
			'x86_64' => ['x86_64', 'x86_64'],
			'amd64' => ['amd64', 'x86_64'],
			'aarch64' => ['aarch64', 'aarch64'],
			'arm64' => ['arm64', 'aarch64'],
		];
	}

	public function testAllInstallsEveryResourceOnceWithoutChangingArchitecture(): void {
		$resources = ['java', 'jsignpdf', 'pdftk', 'cfssl'];
		$this->installService->expects($this->never())->method('setArchitecture');

		$installed = [];
		$this->installService->expects($this->exactly(count($resources)))
			->method('install')
			->willReturnCallback(static function (string $resource) use (&$installed): void {
				$installed[] = $resource;
			});
		$this->appConfig->expects($this->atLeastOnce())->method('getValueString')
			->with(Application::APP_ID, 'certificate_engine', 'openssl')
			->willReturn('cfssl');

		$status = $this->tester->execute(['--all' => true]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame($resources, $installed);
	}

	#[DataProvider('currentDistroProvider')]
	public function testAllDistrosInstallsJavaForBothDistros(
		string $currentDistro,
		array $expectedDistros,
	): void {
		$this->installService->method('getLinuxDistributionToDownloadJava')
			->willReturn($currentDistro);

		$distros = [];
		$this->installService->expects($this->exactly(2))
			->method('setDistro')
			->willReturnCallback(static function (string $distro) use (&$distros): void {
				$distros[] = $distro;
			});
		$this->installService->expects($this->exactly(2))
			->method('install')
			->with('java');

		$status = $this->tester->execute([
			'--java' => true,
			'--all-distros' => true,
		]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame($expectedDistros, $distros);
	}

	public static function currentDistroProvider(): array {
		return [
			'linux first keeps current last' => ['linux', ['alpine-linux', 'linux']],
			'alpine first keeps current last' => ['alpine-linux', ['linux', 'alpine-linux']],
		];
	}

	public function testRejectsDistroTogetherWithAllDistros(): void {
		$this->installService->expects($this->never())->method('install');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('--distro and --all-distros cannot be used together.');

		$this->tester->execute([
			'--java' => true,
			'--distro' => 'linux',
			'--all-distros' => true,
		]);
	}

	public function testFailsWhenNoResourceWasSelected(): void {
		$this->installService->expects($this->never())->method('install');

		$status = $this->tester->execute([]);

		$this->assertSame(Command::FAILURE, $status);
		$this->assertStringContainsString('Please inform what you want to install', $this->tester->getDisplay());
	}
	public function testUseLocalCertOptionSelectsDevelopmentTrustInDebugMode(): void {
		$installService = $this->createMock(InstallService::class);
		$installService->method('getAvailableResources')
			->willReturn(['java', 'jsignpdf', 'pdftk', 'cfssl']);
		$installService->expects($this->once())
			->method('useDevelopmentTrust');
		$installService->expects($this->once())
			->method('install')
			->with('java');

		$config = $this->createMock(IConfig::class);
		$config->expects($this->atLeastOnce())->method('getSystemValue')
			->with('debug', false)
			->willReturn(true);

		$tester = new CommandTester(new Install(
			$installService,
			$this->createStub(LoggerInterface::class),
			$this->createStub(IAppConfig::class),
			$config,
		));

		$status = $tester->execute([
			'--java' => true,
			'--use-local-cert' => true,
		]);

		$this->assertSame(Command::SUCCESS, $status);
	}

	public function testKnownInstallFailureIsStoredForUser(): void {
		$this->installService->method('install')
			->willThrowException(new LibresignException('Actionable install error'));
		$this->installService->expects($this->once())
			->method('saveErrorMessage')
			->with('Actionable install error');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Actionable install error');

		$this->tester->execute(['--java' => true]);
	}

	public function testUnexpectedInstallFailureIsNotStoredForUser(): void {
		$this->installService->method('install')
			->willThrowException(new \RuntimeException('internal technical error'));
		$this->installService->expects($this->never())
			->method('saveErrorMessage');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('internal technical error');

		$this->tester->execute(['--java' => true]);
	}

}
