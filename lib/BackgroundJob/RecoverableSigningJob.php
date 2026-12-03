<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\BackgroundJob;

use OCA\Libresign\Exception\SigningDeferredException;
use OCA\Libresign\Service\SigningAttemptGuard;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Unlike QueuedJob, retain the job until the coordinator returns.
 * A crash leaves it reserved for Nextcloud's normal recovery window.
 */
abstract class RecoverableSigningJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private IJobList $jobList,
		private SigningAttemptGuard $attemptGuard,
	) {
		parent::__construct($time);
		// A deferred job must not continuously poll a contended signing lock.
		$this->setInterval(30);
	}

	protected function executeSigning(array $argument, callable $sign, callable $discardCredentials): void {
		// Nextcloud may use one service object for several job IDs. Preserve our
		// reservation ID before any other IJobList call changes that object.
		$jobId = $this->getId();
		try {
			$executed = $this->attemptGuard->execute($argument, $jobId, $sign);
		} catch (SigningDeferredException) {
			// Keep this job and its credentials for the next scheduled attempt.
			return;
		}
		if (!$executed) {
			$discardCredentials();
		}
		// Remove only after a controlled return, never before signing starts.
		$this->jobList->removeById($jobId);
	}
}
