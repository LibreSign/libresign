<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Service\Signature\Exception\ExternalSigningException;
use OCA\Libresign\Service\Signature\ExternalPdfSigningService;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;

final class PublicationPreparer implements PublicationPreparation {
	public function __construct(
		private SessionStore $sessions,
		private FileMapper $files,
		private DocumentSource $documents,
		private ImmutableArtifactStore $artifacts,
		private ExternalPdfSigningService $pdfSigning,
		private ExternalIntegrationStore $integrations,
		private PublicationEligibility $eligibility,
	) {
	}

	#[\Override]
	public function prepare(
		FileEntity $file,
		SignRequest $signRequest,
		string $actorId,
		string $sessionId,
		#[\SensitiveParameter] string $expectedCertificatePem,
	): PublicationContext {
		$requestId = $signRequest->getId();
		$fileId = $file->getId();
		if ($requestId === null || $requestId < 1 || $fileId === null || $fileId < 1
			|| $signRequest->getFileId() !== $fileId) {
			throw new \DomainException('Signing request context is invalid');
		}
		$session = $this->sessions->getForSignRequest($sessionId, $requestId, $actorId);
		if ($session['status'] !== SessionState::COMPLETING->value) {
			throw new \DomainException('Publication has not been reserved');
		}
		$this->files->invalidateEntityCache($file);
		$current = $this->files->getById($fileId);
		$this->eligibility->assertOpen($current);
		$document = $this->documents->get($current);
		if ($document->revision !== $session['documentRevision']
			|| !hash_equals((string)$session['documentSha256'], hash('sha256', $document->pdf))) {
			throw new ExternalSigningPublicationClosedException('Source document changed after signing');
		}
		$prepared = $this->sessions->preparedForCompletion($sessionId, $actorId,
			$document->revision, $document->pdf, $expectedCertificatePem);
		$signature = $this->sessions->readSignature($sessionId, $actorId);
		try {
			$signedPdf = $this->pdfSigning->complete($prepared, $signature, $document->pdf, $expectedCertificatePem);
		} catch (ExternalSigningException|SignerException $exception) {
			throw new ExternalSigningPublicationClosedException('Returned signature failed validation', 0, $exception);
		}
		$this->assertUnchanged($document);
		$integration = $this->integrations->findRetainedReference((string)$session['integrationId']);
		if ($integration === null) {
			throw new \DomainException('External signing integration reference is unavailable');
		}

		$revision = (int)$session['revision'];
		$output = $this->artifacts->ensure($document->node, $fileId, $requestId, $signedPdf,
			$this->sessions->publicationArtifact($sessionId, $actorId),
			function (PublicationArtifact $artifact) use ($sessionId, $actorId, &$revision): void {
				$revision = (int)$this->sessions->recordPublicationArtifact($sessionId, $actorId, $revision, $artifact)['revision'];
			},
			function () use ($sessionId, $actorId): void {
				if ($this->sessions->get($sessionId, $actorId)['status'] !== SessionState::COMPLETING->value) {
					throw new ExternalSigningPublicationClosedException('Publication was closed while its file was being created');
				}
			});
		$this->assertUnchanged($document);

		return new PublicationContext($current, $signRequest, $actorId, $sessionId, $revision, $document,
			$output, hash('sha256', $signedPdf), $expectedCertificatePem, $integration->driverId);
	}

	private function assertUnchanged(DocumentRevision $document): void {
		try {
			$document->assertUnchanged();
		} catch (\DomainException $exception) {
			throw new ExternalSigningPublicationClosedException($exception->getMessage(), 0, $exception);
		}
	}
}
