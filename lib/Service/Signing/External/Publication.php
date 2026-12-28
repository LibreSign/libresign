<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\ExternalSigningPublicationRolledBackException;
use OCA\Libresign\Exception\ExternalSigningSourceDocumentChangedException;
use Psr\Log\LoggerInterface;

final class Publication {
	public function __construct(
		private PublicationPreparation $preparer,
		private PublicationTransaction $committer,
		private PublicationNotifications $events,
		private PublicationArtifactCleanup $cleanup,
		private SessionStore $sessions,
		private PublicationLock $lock,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{status:string,sessionId:string,signedNodeId:int,signedHash:string,session:array<string,int|string>} */
	public function publish(
		FileEntity $file,
		SignRequest $signRequest,
		string $actorId,
		string $sessionId,
		#[\SensitiveParameter] string $expectedCertificatePem,
	): array {
		try {
			[$context, $committed] = $this->lock->run($sessionId, function () use ($file, $signRequest, $actorId, $sessionId, $expectedCertificatePem): array {
				$context = $this->preparer->prepare($file, $signRequest, $actorId, $sessionId, $expectedCertificatePem);
				return [$context, $this->committer->commit($context)];
			});
		} catch (ExternalSigningPublicationClosedException $exception) {
			$this->close($sessionId, $actorId, $exception instanceof ExternalSigningSourceDocumentChangedException);
			throw $exception;
		} catch (ExternalSigningPublicationRolledBackException $exception) {
			$this->removeArtifact($sessionId);
			throw $exception->getPrevious() ?? $exception;
		}
		$this->events->dispatch(
			$committed['file'], $signRequest, $context->output,
			$committed['previousStatus'], $committed['activated'],
		);
		return [
			'status' => 'completed',
			'sessionId' => $sessionId,
			'signedNodeId' => $context->output->getId(),
			'signedHash' => $context->signedHash,
			'session' => $committed['session'],
		];
	}

	private function close(string $sessionId, string $actorId, bool $sourceChanged): void {
		try {
			$session = $this->sessions->get($sessionId, $actorId);
			if ($session['status'] === SessionState::COMPLETING->value) {
				$this->sessions->failPublication($sessionId, $actorId, (int)$session['revision']);
			}
		} catch (\Throwable $exception) {
			$this->logger->warning('A publication that can no longer finish could not be closed', [
				'sessionId' => $sessionId, 'exceptionClass' => $exception::class,
			]);
			return;
		}
		$this->removeArtifact($sessionId);
		if ($sourceChanged) {
			$this->releaseSigner($sessionId, $actorId);
		}
	}

	private function releaseSigner(string $sessionId, string $actorId): void {
		try {
			$this->sessions->releaseAfterSourceChange($sessionId, $actorId);
		} catch (\Throwable $exception) {
			$this->logger->warning('The signer of a publication closed by a changed document could not be released', [
				'sessionId' => $sessionId, 'exceptionClass' => $exception::class,
			]);
		}
	}

	private function removeArtifact(string $sessionId): void {
		try {
			$this->cleanup->discard($sessionId);
		} catch (\Throwable $exception) {
			$this->logger->warning('Publication artifact could not be removed', [
				'sessionId' => $sessionId, 'exceptionClass' => $exception::class,
			]);
		}
	}
}
