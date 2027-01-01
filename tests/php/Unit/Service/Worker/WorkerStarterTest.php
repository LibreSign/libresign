<?php

declare(strict_types=1);
/** SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Worker;

use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\BackgroundJob\SignFileJob;
use OCA\Libresign\Service\Worker\WorkerConfiguration;
use OCA\Libresign\Service\Worker\WorkerStarter;
use OCA\Libresign\Vendor\Symfony\Component\Process\Process;
use OCP\IBinaryFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerStarterTest extends TestCase {
	public function testCannotStartWithoutCliPhp(): void {
		$finder = $this->createMock(IBinaryFinder::class);
		$finder->expects($this->atLeastOnce())->method('findBinaryPath')->with('php')->willReturn(false);
		$starter = new WorkerStarter($finder, $this->createStub(WorkerConfiguration::class));
		$this->expectException(\RuntimeException::class);
		$starter->startWorker();
	}
	public function testUsesArgumentArrayAndExitsWhenQueueDrains(): void {
		$finder = $this->createMock(IBinaryFinder::class);
		$finder->expects($this->atLeastOnce())->method('findBinaryPath')->with('php')->willReturn('/usr/bin/php');
		$config = $this->createMock(WorkerConfiguration::class);
		$config->method('getSigningJobClasses')->willReturn([SignFileJob::class]);
		$process = $this->createMock(Process::class);
		$process->expects($this->once())->method('setOptions')->with(['create_new_console' => true]);
		$process->expects($this->once())->method('disableOutput')->willReturnSelf();
		$process->expects($this->once())->method('start');
		$process->method('getPid')->willReturn(10001);
		$starter = new class($finder, $config, $process) extends WorkerStarter {
			public array $command = [];
			public function __construct(
				IBinaryFinder $finder,
				WorkerConfiguration $config,
				private Process $process,
			) {
				parent::__construct($finder, $config);
			}
			protected function createProcess(array $command): Process {
				$this->command = $command;
				return $this->process;
			}
		};
		$this->assertSame(10001, $starter->startWorker());
		$this->assertSame([
			'/usr/bin/php',
			\OC::$SERVERROOT . '/occ',
			'background-job:worker',
			SignFileJob::class,
			'--stop_after=30m',
			'--interval=0',
		], $starter->command);
	}

	public function testNotificationWorkerUsesTheNotificationClassOnly(): void {
		$finder = $this->createMock(IBinaryFinder::class);
		$finder->method('findBinaryPath')->willReturn('/usr/bin/php');
		$config = $this->createMock(WorkerConfiguration::class);
		$config->method('getNotificationJobClasses')->willReturn([DeliverNotification::class]);
		$process = $this->createMock(Process::class);
		$process->method('getPid')->willReturn(10002);
		$starter = new class($finder, $config, $process) extends WorkerStarter {
			public array $command = [];
			public function __construct(
				IBinaryFinder $finder,
				WorkerConfiguration $config,
				private Process $process,
			) {
				parent::__construct($finder, $config);
			}
			protected function createProcess(array $command): Process {
				$this->command = $command;
				return $this->process;
			}
		};
		$this->assertSame(10002, $starter->startWorker(WorkerConfiguration::NOTIFICATION));
		$this->assertSame([
			'/usr/bin/php', \OC::$SERVERROOT . '/occ', 'background-job:worker',
			DeliverNotification::class, '--stop_after=30m', '--interval=0',
		], $starter->command);
	}

	/** @return array<string, array{string}> */
	public static function detachedWorkerPools(): array {
		return [
			'signing' => [WorkerConfiguration::SIGNING],
			'notification' => [WorkerConfiguration::NOTIFICATION],
		];
	}

	#[DataProvider('detachedWorkerPools')]
	public function testDetachedWorkerSurvivesOutputAfterRequestReleasesProcess(string $pool): void {
		if (PHP_OS_FAMILY !== 'Linux') {
			$this->markTestSkipped('Detached Linux worker lifetime');
		}
		$marker = tempnam(sys_get_temp_dir(), 'worker-detach-');
		$this->assertNotFalse($marker);
		unlink($marker);
		// The worker writes to stdout/stderr only after WorkerStarter returns,
		// when Symfony has destroyed the parent-owned Process object.
		$script = 'usleep(350000); fwrite(STDOUT, "job output\\n"); fwrite(STDERR, "job warning\\n"); file_put_contents('
			. var_export($marker, true) . ', "completed");';
		$finder = $this->createMock(IBinaryFinder::class);
		$finder->method('findBinaryPath')->willReturn(PHP_BINARY);
		$starter = new class($finder, $this->createMock(WorkerConfiguration::class), $script) extends WorkerStarter {
			public function __construct(
				IBinaryFinder $finder,
				WorkerConfiguration $config,
				private string $script,
			) {
				parent::__construct($finder, $config);
			}
			protected function createProcess(array $command): Process {
				return new Process([PHP_BINARY, '-r', $this->script]);
			}
		};
		try {
			$this->assertGreaterThan(0, $starter->startWorker($pool));
			$deadline = microtime(true) + 4;
			$markerContent = null;
			do {
				// The child may have created the file but not yet written its contents.
				// Wait for the completed marker, not merely for the file to exist.
				$markerContent = is_file($marker) ? file_get_contents($marker) : null;
				if ($markerContent === 'completed') {
					break;
				}
				usleep(25000);
			} while (microtime(true) < $deadline);
			$this->assertSame('completed', $markerContent,
				'Detached child must be able to write output after the request ends');
		} finally {
			@unlink($marker);
		}
	}

}
