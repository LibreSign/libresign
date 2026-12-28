<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use Psr\Log\LoggerInterface;

final class SessionRetention {
	private const int BATCH_SIZE = 500;
	private const array UNRESOLVED_SUBMISSIONS = ['signing_pending', 'uncertain', 'signature_received', 'completing'];

	public function __construct(
		private SessionStore $sessions,
		private PublicationArtifactCleanup $artifacts,
		private LoggerInterface $logger,
		private int $batchSize = self::BATCH_SIZE,
	) {
	}

	public function run(): void {
		$after = 0;
		do {
			$preparations = $this->sessions->expiredPreparations($this->batchSize, $after);
			foreach ($preparations as $preparation) {
				$after = $preparation['position'];
				try {
					$this->sessions->closeExpiredPreparation($preparation['id'], $preparation['actorId']);
				} catch (\Throwable $exception) {
					$this->logger->warning('Expired external signing preparation could not be closed yet', [
						'session' => $preparation['id'],
						'exceptionClass' => $exception::class,
					]);
				}
			}
		} while (count($preparations) === $this->batchSize);
		$after = 0;
		do {
			$sessions = $this->sessions->sessionsOfDeletedSignRequests($this->batchSize, $after);
			foreach ($sessions as $session) {
				$after = $session['position'];
				$this->forgetIfClosed($session);
			}
		} while (count($sessions) === $this->batchSize);
	}

	/** @param array{position:int,id:string,status:string,revision:int,expired:bool} $session */
	private function forgetIfClosed(array $session): void {
		if (in_array($session['status'], self::UNRESOLVED_SUBMISSIONS, true) && !$session['expired']) {
			return;
		}
		try {
			$this->forget($session);
		} catch (\Throwable $exception) {
			$this->logger->warning('External signing session of a deleted request could not be removed yet', [
				'session' => $session['id'],
				'exceptionClass' => $exception::class,
			]);
		}
	}

	/** @param array{position:int,id:string,status:string,revision:int,expired:bool} $session */
	private function forget(array $session): void {
		if (in_array($session['status'], self::UNRESOLVED_SUBMISSIONS, true)) {
			$this->logger->warning('Purging an expired external signing submission that was never resolved; the provider may have signed', [
				'session' => $session['id'],
				'status' => $session['status'],
				'revision' => $session['revision'],
			]);
			// Close the session first: a publication still running for the deleted request can then
			// neither record nor keep a signed PDF that the cleanup below would no longer find.
			$this->sessions->abandonForOperator($session['id'], $session['revision']);
		}
		$this->artifacts->discard($session['id']);
		$this->sessions->purge($session['id']);
	}
}
