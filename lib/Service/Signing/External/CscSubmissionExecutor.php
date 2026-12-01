<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningOutcomeUncertainException;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

/** Invoke a reserved CSC operation once and persist its outcome before publication. */
final class CscSubmissionExecutor {
	public function __construct(
		private SessionStore $sessions,
	) {
	}

	public function execute(string $sessionId, string $actorId, int $expectedRevision,
		string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes,
		CscIntegration $laboratory, ExternalSigningPayload $payload, RemoteCertificate $certificate): void {
		// Keep the receipt within the execution that acquired it. Reinvoking
		// this method must acquire a new durable claim, never replay a receipt.
		$reservation = $this->sessions->claimSigning($sessionId, $actorId, $expectedRevision,
			$documentRevision, $currentPdfBytes, $certificate->certificate->certificatePem);
		try {
			$signature = $laboratory->sign($payload, $certificate);
		} catch (RemoteSigningOutcomeUnknownException $e) {
			$this->recordFailure($reservation, SubmissionFailure::UNCERTAIN, $e);
		} catch (SignerException $e) {
			// In the pinned CSC implementation, signHash transport, HTTP,
			// response decoding and signature verification failures use
			// RemoteSigningOutcomeUnknownException. Other SignerExceptions
			// occur before the private-key request.
			$this->recordFailure($reservation, SubmissionFailure::NOT_SUBMITTED, $e);
		} catch (\Throwable $e) {
			// An unexpected implementation failure is not proof of non-submission.
			$this->recordFailure($reservation, SubmissionFailure::UNCERTAIN, $e);
		}
		try {
			$this->sessions->recordReservedSignature($reservation, $signature->bytes);
		} catch (\Throwable $e) {
			// The provider did sign. Failure to persist its result must not
			// be treated as evidence that the private-key call can be replayed.
			throw new ExternalSigningOutcomeUncertainException('CSC result could not be durably recorded', 0, $e);
		}
	}

	private function recordFailure(SubmissionReservation $reservation, SubmissionFailure $failure, \Throwable $cause): never {
		try {
			$this->sessions->recordReservedFailure($reservation, $failure);
		} catch (\Throwable $settlementFailure) {
			// If settlement cannot be confirmed, do not promise a fresh attempt.
			throw new ExternalSigningOutcomeUncertainException('CSC submission outcome requires reconciliation', 0, $settlementFailure);
		}
		if ($failure === SubmissionFailure::NOT_SUBMITTED) {
			throw new ExternalSigningNotSubmittedException('CSC signing was rejected before submission', 0, $cause);
		}
		throw new ExternalSigningOutcomeUncertainException('CSC submission outcome is uncertain and requires reconciliation', 0, $cause);
	}
}
