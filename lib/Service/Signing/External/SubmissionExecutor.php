<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningOutcomeUncertainException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteSignatureProviderInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\DB\Exception as DatabaseException;

final class SubmissionExecutor {
	public function __construct(
		private SessionStore $sessions,
	) {
	}

	public function execute(string $sessionId, string $actorId, int $expectedRevision,
		string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes,
		RemoteSignatureProviderInterface $provider, ExternalSigningPayload $payload, RemoteCertificate $certificate): void {
		$reservation = $this->sessions->claimSigning($sessionId, $actorId, $expectedRevision,
			$documentRevision, $currentPdfBytes, $certificate->certificate->certificatePem);
		try {
			$signature = $provider->sign($payload, $certificate);
		} catch (RemoteSigningOutcomeUnknownException $e) {
			$this->recordFailure($reservation, SubmissionFailure::UNCERTAIN, $e);
		} catch (SignerException $e) {
			$this->recordFailure($reservation, SubmissionFailure::NOT_SUBMITTED, $e);
		} catch (\Throwable $e) {
			$this->recordFailure($reservation, SubmissionFailure::UNCERTAIN, $e);
		}
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->sessions->recordReservedSignature($reservation, $signature->bytes);
				return;
			} catch (DatabaseException $e) {
				if ($attempt < 3) {
					usleep(50_000 * $attempt);
					continue;
				}
				throw new ExternalSigningOutcomeUncertainException('External signing result could not be durably recorded', 0, $e);
			} catch (\Throwable $e) {
				throw new ExternalSigningOutcomeUncertainException('External signing result could not be durably recorded', 0, $e);
			}
		}
	}

	private function recordFailure(SubmissionReservation $reservation, SubmissionFailure $failure, \Throwable $cause): never {
		try {
			$this->sessions->recordReservedFailure($reservation, $failure);
		} catch (\Throwable $settlementFailure) {
			throw new ExternalSigningOutcomeUncertainException('External signing submission outcome requires reconciliation', 0, $settlementFailure);
		}
		if ($failure === SubmissionFailure::NOT_SUBMITTED) {
			throw new ExternalSigningNotSubmittedException('External signing was rejected before submission', 0, $cause);
		}
		throw new ExternalSigningOutcomeUncertainException('External signing submission outcome is uncertain and requires reconciliation', 0, $cause);
	}
}
