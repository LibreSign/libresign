<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\BackgroundJob\SignFileJob;
use OCA\Libresign\BackgroundJob\SignSingleFileJob;
use OCA\Libresign\Service\QueuedSigningJobs;
use OCP\BackgroundJob\IJobList;
use OCP\Server;

/** @group DB */
final class QueuedSigningJobsTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const int FILE_ID = 987001;

	/** @var list<array{class: class-string, argument: array<string, int>}> */
	private array $added = [];

	#[\Override]
	public function tearDown(): void {
		$jobList = Server::get(IJobList::class);
		foreach ($this->added as $job) {
			$jobList->remove($job['class'], $job['argument']);
		}
		parent::tearDown();
	}

	public function testItListsTheJobsOfBothSigningClassesForTheFileOnly(): void {
		$this->add(SignFileJob::class, ['fileId' => self::FILE_ID, 'signRequestId' => 1]);
		$this->add(SignSingleFileJob::class, ['fileId' => self::FILE_ID, 'signRequestId' => 2]);
		$this->add(SignFileJob::class, ['fileId' => self::FILE_ID + 1, 'signRequestId' => 3]);

		$signRequestIds = array_column(Server::get(QueuedSigningJobs::class)->forFile(self::FILE_ID), 'signRequestId');
		sort($signRequestIds);

		$this->assertSame([1, 2], $signRequestIds);
	}

	/** @param class-string $class @param array<string, int> $argument */
	private function add(string $class, array $argument): void {
		Server::get(IJobList::class)->add($class, $argument);
		$this->added[] = ['class' => $class, 'argument' => $argument];
	}
}
