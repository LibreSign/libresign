<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Exception\ExternalSigningSourceDocumentChangedException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
use OCA\Libresign\Service\Signature\Exception\ExternalSigningException;
use OCA\Libresign\Service\Signature\ExternalPdfSigningService;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteSignatureProviderInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

final class SigningOperation {
	public function __construct(
		private ExternalPdfSigningService $pdfSigning,
		private SessionStore $sessions,
		private SubmissionExecutor $submissions,
		private DocumentTimestamper $timestamper,
	) {
	}

	/**
	 * @param array<string, string> $connection
	 * @return array<string, int|string>
	 */
	public function prepare(
		RemoteCertificate $certificate,
		ExternalIntegrationRecord $integration,
		SigningContextDto $trustedContext,
		string $actorId,
		int $signRequestId,
		string $attemptId,
		string $documentRevision,
		#[\SensitiveParameter] string $sourcePdf,
		\DateTimeImmutable $expiresAt,
		string $visibleSignature = '',
		array $connection = [],
		string $footerPolicy = '',
	): array {
		$this->assertExpectedCertificate($trustedContext, $certificate);
		$this->timestamper->assertReadyFor($trustedContext->pdf->content);
		$prepared = $this->pdfSigning->prepare($trustedContext);

		return $this->sessions->create(
			$actorId, $signRequestId, $attemptId, $integration,
			$certificate->identifier, $certificate->certificate->certificatePem,
			$documentRevision, $sourcePdf, $prepared, $expiresAt,
			$trustedContext->options->signatureProfile->value, $visibleSignature, $connection, $footerPolicy,
		);
	}

	public function sign(
		RemoteSignatureProviderInterface $provider,
		RemoteCertificate $certificate,
		ExternalIntegrationRecord $integration,
		string $sessionId,
		int $signRequestId,
		string $actorId,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
	): void {
		$session = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actorId);
		$this->assertSessionIntegration($session, $integration);
		$certificatePem = $certificate->certificate->certificatePem;
		$prepared = $this->sessions->resume($sessionId, $actorId, $documentRevision, $currentPdfBytes, $certificatePem);

		if ($session['status'] === SessionState::PREPARING->value) {
			$session = $this->sessions->advance($sessionId, $actorId, (int)$session['revision'],
				SessionState::READY_TO_SIGN, $documentRevision, $currentPdfBytes, $certificatePem);
		}
		if ($session['status'] !== SessionState::READY_TO_SIGN->value) {
			throw new ExternalSigningRevisionConflictException('Signing session is not available for a new signing submission');
		}

		$this->timestamper->assertReadyFor($this->pdfSigning->preparationInput($prepared, $currentPdfBytes));
		$this->submissions->execute($sessionId, $actorId, (int)$session['revision'],
			$documentRevision, $currentPdfBytes, $provider, $prepared->upstream->payload, $certificate);
	}

	/** @return array{session: array<string, int|string>, pdf: string} */
	public function completeAndReserve(
		string $sessionId,
		int $signRequestId,
		string $actorId,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): array {
		$metadata = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actorId);
		if ($metadata['status'] !== SessionState::SIGNATURE_RECEIVED->value) {
			throw new \DomainException('Publication already reserved or signing result unavailable');
		}
		if ($metadata['documentRevision'] !== $documentRevision
			|| !hash_equals((string)$metadata['documentSha256'], hash('sha256', $currentPdfBytes))) {
			$this->sessions->failReceivedSignatureAndReleaseSigner($sessionId, $actorId, (int)$metadata['revision']);
			throw new ExternalSigningSourceDocumentChangedException('Source document changed after signing');
		}
		$prepared = $this->sessions->preparedForCompletion($sessionId, $actorId,
			$documentRevision, $currentPdfBytes, $expectedCertificatePem);
		$signature = $this->sessions->readSignature($sessionId, $actorId);
		try {
			$validatedPdf = $this->pdfSigning->complete($prepared, $signature,
				$this->pdfSigning->preparationInput($prepared, $currentPdfBytes), $expectedCertificatePem);
		} catch (ExternalSigningException|SignerException $exception) {
			$this->sessions->failReceivedSignature($sessionId, $actorId, (int)$metadata['revision']);
			throw new ExternalSigningPublicationClosedException('Returned signature failed validation', 0, $exception);
		}
		try {
			$documentTimestamp = $this->timestamper->request($validatedPdf);
		} catch (ExternalSigningTimestampUnsupportedException $exception) {
			$this->sessions->failReceivedSignatureAndReleaseSigner($sessionId, $actorId, (int)$metadata['revision'], timestampUnsupported: true);
			throw new ExternalSigningPublicationClosedException('The signed document cannot receive the required timestamp', 0, $exception);
		}
		$session = $this->sessions->reservePublication($sessionId, $actorId, (int)$metadata['revision'],
			$documentRevision, $currentPdfBytes, $expectedCertificatePem, $documentTimestamp);
		return ['session' => $session, 'pdf' => $documentTimestamp === null
			? $validatedPdf
			: $this->timestamper->append($validatedPdf, $documentTimestamp)];
	}

	/** @param array<string, int|string> $session */
	private function assertSessionIntegration(array $session, ExternalIntegrationRecord $integration): void {
		if ($session['integrationId'] !== $integration->id
			|| (int)$session['integrationRevision'] !== $integration->revision) {
			throw new \DomainException('Signing session integration context changed');
		}
	}

	private function assertExpectedCertificate(SigningContextDto $context, RemoteCertificate $certificate): void {
		$selected = openssl_x509_fingerprint($certificate->certificate->certificatePem, 'sha256');
		$prepared = openssl_x509_fingerprint($context->certificate->certificatePem, 'sha256');
		if (!is_string($selected) || !is_string($prepared) || !hash_equals($selected, $prepared)) {
			throw new \DomainException('Signing certificate does not match the prepared signer');
		}
	}
}
