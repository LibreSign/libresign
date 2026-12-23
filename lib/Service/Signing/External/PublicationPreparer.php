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
use OCA\Libresign\Exception\ExternalSigningSourceDocumentChangedException;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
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
		private DocumentTimestamper $timestamper,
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
		$journal = $this->sessions->publicationArtifact($sessionId, $actorId);
		if ($journal instanceof SignedFileUpdate && $this->updatesSignedFile($current, $document)) {
			$previous = $journal->previousContent($document->pdf);
			if ($previous !== null) {
				return $this->writtenUpdate($current, $signRequest, $actorId, $sessionId, $session,
					$document, $previous, $journal, $expectedCertificatePem);
			}
		}
		$restored = $journal instanceof SignedFileUpdate && $this->updatesSignedFile($current, $document)
			&& hash_equals($journal->previousSha256, hash('sha256', $document->pdf));
		$sessionRevision = $restored ? (string)$session['documentRevision'] : $document->revision;
		if ($sessionRevision !== $session['documentRevision']
			|| !hash_equals((string)$session['documentSha256'], hash('sha256', $document->pdf))) {
			throw new ExternalSigningSourceDocumentChangedException('Source document changed after signing');
		}
		$prepared = $this->sessions->preparedForCompletion($sessionId, $actorId,
			$sessionRevision, $document->pdf, $expectedCertificatePem);
		$signature = $this->sessions->readSignature($sessionId, $actorId);
		$documentTimestamp = $this->sessions->documentTimestamp($sessionId, $actorId);
		try {
			$signedPdf = $this->pdfSigning->complete($prepared, $signature,
				$this->pdfSigning->preparationInput($prepared, $document->pdf), $expectedCertificatePem);
			if ($documentTimestamp !== null) {
				$signedPdf = $this->timestamper->append($signedPdf, $documentTimestamp);
			}
		} catch (ExternalSigningException|SignerException $exception) {
			throw new ExternalSigningPublicationClosedException('Returned signature failed validation', 0, $exception);
		}
		$this->assertUnchanged($document);
		$integration = $this->integrations->findRetainedReference((string)$session['integrationId']);
		if ($integration === null) {
			throw new \DomainException('External signing integration reference is unavailable');
		}

		$revision = (int)$session['revision'];
		if ($this->updatesSignedFile($current, $document)) {
			$update = $this->recordUpdate($sessionId, $actorId, $revision, $journal, $document, $signedPdf);
			$source = new DocumentRevision($document->node, $document->pdf, $sessionRevision);
			return new PublicationContext($current, $signRequest, $actorId, $sessionId, $update['revision'], $source,
				$document->node, hash('sha256', $signedPdf), $expectedCertificatePem, $integration->driverId,
				$update['journal'], $signedPdf);
		}
		if ($journal instanceof SignedFileUpdate) {
			throw new ExternalSigningPublicationClosedException('Recorded publication does not belong to this document');
		}
		$output = $this->artifacts->ensure($document->node, $fileId, $requestId, $signedPdf, $journal,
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

	private function updatesSignedFile(FileEntity $file, DocumentRevision $document): bool {
		return $file->getSignedNodeId() !== null && $document->node->getId() === $file->getSignedNodeId();
	}

	/** @return array{journal: SignedFileUpdate, revision: int} */
	private function recordUpdate(
		string $sessionId,
		string $actorId,
		int $revision,
		PublicationArtifact|SignedFileUpdate|null $journal,
		DocumentRevision $document,
		#[\SensitiveParameter] string $signedPdf,
	): array {
		$update = new SignedFileUpdate($document->node->getId(), $document->node->getOwner()?->getUID() ?? '',
			strlen($document->pdf), hash('sha256', $document->pdf), hash('sha256', $signedPdf));
		if ($journal === null) {
			$revision = (int)$this->sessions->recordPublicationArtifact($sessionId, $actorId, $revision, $update)['revision'];
			return ['journal' => $update, 'revision' => $revision];
		}
		if ($journal != $update) {
			throw new ExternalSigningPublicationClosedException('Recorded publication does not belong to this document');
		}
		return ['journal' => $update, 'revision' => $revision];
	}

	/** @param array<string, int|string> $session */
	private function writtenUpdate(
		FileEntity $file,
		SignRequest $signRequest,
		string $actorId,
		string $sessionId,
		array $session,
		DocumentRevision $written,
		#[\SensitiveParameter] string $previous,
		SignedFileUpdate $journal,
		#[\SensitiveParameter] string $expectedCertificatePem,
	): PublicationContext {
		$integration = $this->integrations->findRetainedReference((string)$session['integrationId']);
		if ($integration === null) {
			throw new \DomainException('External signing integration reference is unavailable');
		}
		$document = new DocumentRevision($written->node, $previous, (string)$session['documentRevision']);
		return new PublicationContext($file, $signRequest, $actorId, $sessionId, (int)$session['revision'], $document,
			$written->node, $journal->sha256, $expectedCertificatePem, $integration->driverId, $journal);
	}

	private function assertUnchanged(DocumentRevision $document): void {
		try {
			$document->assertUnchanged();
		} catch (\DomainException $exception) {
			throw new ExternalSigningSourceDocumentChangedException($exception->getMessage(), 0, $exception);
		}
	}
}
