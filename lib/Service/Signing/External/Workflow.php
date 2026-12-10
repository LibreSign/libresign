<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningOutcomeUncertainException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscIntegration;
use OCA\Libresign\Service\Signing\SyntheticCscSigningOperation;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;

/**
 * Provider-neutral execution surface for the explicitly pinned synthetic
 * CSC v1 laboratory. Production CSC personal signing is not exposed here.
 *
 * All actor/request/revision/certificate/PDF data originates from trusted
 * LibreSign storage or its pinned laboratory factory, never from a client.
 * A fresh authorization check precedes remote discovery, start, continuation
 * or status lookup. A session ID is not an access token.
 */
final class Workflow {
	public function __construct(
		private Authorization $authorization,
		private LaboratoryFactory $laboratories,
		private CredentialSelection $selection,
		private SessionStore $sessions,
		private SyntheticCscSigningOperation $crypto,
		private Publication $publisher,
		private DocumentSource $documents,
		private IntegrationScopeAccess $scopeAccess,
	) {
	}

	/**
	 * Discover allowed synthetic signing methods for one authorized signer;
	 * never enumerate every remote credential merely from a guest URL.
	 *
	 * @return array<string, mixed>
	 */
	public function availability(
		string $signRequestUuid,
		string $method,
		string $identity,
		#[\SensitiveParameter] string $token,
		string $integrationId = '',
	): array {
		$actor = $this->authorization->authorize($signRequestUuid, $method, $identity, $token, statusOnly: true);
		$session = $this->sessions->findForSignRequest($actor->signRequest->getId(), $actor->actorId);
		if ($session !== null) {
			$record = $this->laboratories->recordForRecovery((string)$session['integrationId']);
			if (!$this->canUseIntegration($record, $actor, $method, $identity, recoveryOnly: true)) {
				$session = null;
			}
		}
		if ($actor->signRequest->hasCompletedSigning()) {
			return [
				'integrations' => [], 'integration' => null, 'credentials' => [],
				'syntheticOnly' => true, 'personalSignerAuthorization' => false, 'session' => $session,
			];
		}
		if ($integrationId === '') {
			return [
				'integrations' => $this->laboratories->listEligible(fn (ExternalIntegrationRecord $record): bool => $this->canUseIntegration($record, $actor, $method, $identity)),
				'integration' => null,
				'credentials' => [],
				'syntheticOnly' => true,
				'personalSignerAuthorization' => false,
				'session' => $session,
			];
		}
		$lab = $this->laboratories->resolve($integrationId);
		$this->assertCanUseIntegration($lab['record'], $actor, $method, $identity);
		$selection = $this->selection->discoverSynthetic($signRequestUuid, $method, $identity,
			$token, $integrationId, $lab['laboratory']);
		$selection['integrations'] = [$selection['integration']];
		$selection['session'] = $session;
		return $selection;
	}

	/**
	 * Prepare an eligible pinned credential and persist the exact server-owned
	 * source revision; never accept prepared state or X.509 bytes from a UI.
	 *
	 * @return array<string, int|string>
	 */
	public function start(
		string $signRequestUuid,
		string $method,
		string $identity,
		#[\SensitiveParameter] string $token,
		string $integrationId,
		string $credentialId,
		string $attemptId,
		string $profile,
	): array {
		$actor = $this->authorization->authorize($signRequestUuid, $method, $identity, $token);
		$lab = $this->laboratories->resolve($integrationId);
		$this->assertCanUseIntegration($lab['record'], $actor, $method, $identity);
		$source = $this->documents->forPreparation($actor->file);
		$selection = $this->selection->discoverSynthetic($signRequestUuid, $method, $identity,
			$token, $integrationId, $lab['laboratory']);
		$chosen = CredentialSelection::requireEligibleCredential(
			$selection['credentials'], $credentialId, $profile,
		);
		$certificate = $this->certificate($lab['laboratory'], $credentialId,
			(string)$chosen['certificateSha256']);
		$context = ContextFactory::create($source->pdf, (string)$actor->signRequest->getDisplayName(),
			$profile, $certificate->certificate->certificatePem);
		// The signing helper and the persisted session both independently
		// check certificate, integration revision and exact PDF input.
		return $this->crypto->prepare($lab['laboratory'], $lab['record'], $credentialId, $context,
			$actor->actorId, $actor->signRequest->getId(), $attemptId, $source->revision,
			new \DateTimeImmutable('+15 minutes'));
	}

	/**
	 * Continue one authorized operation. A SIGNING_PENDING or UNCERTAIN
	 * submission is reported without ever calling the private key again.
	 * A COMPLETING session can only reconcile stored validated bytes and
	 * the native SignRequest publication, not reserve a new operation.
	 *
	 * @return array<string, mixed>
	 */
	public function continue(
		string $signRequestUuid,
		string $method,
		string $identity,
		#[\SensitiveParameter] string $token,
		string $sessionId,
	): array {
		$actor = $this->authorization->authorize($signRequestUuid, $method, $identity, $token, statusOnly: true);
		$session = $this->sessions->getForSignRequest($sessionId, $actor->signRequest->getId(), $actor->actorId);
		// Recheck policy scope before returning even a pending or uncertain
		// state; revocation must not leave a status-only access path open.
		$record = $this->laboratories->recordForRecovery((string)$session['integrationId']);
		$this->assertCanUseIntegration($record, $actor, $method, $identity, recoveryOnly: true);
		if (in_array($session['status'], [
			SessionState::SIGNING_PENDING->value,
			SessionState::UNCERTAIN->value,
			SessionState::REJECTED->value,
			SessionState::EXPIRED->value,
			SessionState::FAILED->value,
			SessionState::COMPLETED->value,
		], true)) {
			return ['session' => $session, 'retryAllowed' => false, 'publication' => null];
		}
		if ($actor->signRequest->hasCompletedSigning()) {
			throw new \DomainException('Signing request already completed');
		}
		$source = $this->documents->get($actor->file);
		if (in_array($session['status'], [SessionState::PREPARING->value, SessionState::READY_TO_SIGN->value], true)) {
			$lab = $this->laboratories->resolve($record->id);
			if ($lab['record']->revision !== (int)$session['integrationRevision']) {
				throw new \DomainException('External signing integration changed during signing');
			}
			try {
				$this->crypto->sign($lab['laboratory'], $lab['record'], $sessionId,
					$actor->signRequest->getId(), $actor->actorId, $source->revision, $source->pdf);
			} catch (ExternalSigningRevisionConflictException|ExternalSigningOutcomeUncertainException|ExternalSigningNotSubmittedException $e) {
				$fresh = $this->sessions->getForSignRequest($sessionId,
					$actor->signRequest->getId(), $actor->actorId);
				if (in_array($fresh['status'], [
					'signing_pending', 'uncertain', 'signature_received', 'completing', 'completed',
					'rejected', 'expired', 'failed',
				], true)) {
					return ['session' => $fresh, 'retryAllowed' => false, 'publication' => null];
				}
				throw $e;
			}
			$session = $this->sessions->getForSignRequest($sessionId, $actor->signRequest->getId(), $actor->actorId);
		}
		if (!in_array($session['status'], [SessionState::SIGNATURE_RECEIVED->value, SessionState::COMPLETING->value], true)) {
			throw new \DomainException('External signing session has no continuation operation');
		}
		$signaturePem = $this->sessions->certificateForCompletion($sessionId, $actor->signRequest->getId(), $actor->actorId);
		if ($signaturePem === null) {
			// Only legacy preparations lack the pinned certificate.
			$certificate = $this->laboratories->certificateForLegacyRecovery($record->id,
				(int)$session['integrationRevision'], (string)$session['credentialId']);
			$this->assertCertificateFingerprint($certificate, (string)$session['certificateSha256']);
			$signaturePem = $certificate->certificate->certificatePem;
		}
		if ($session['status'] === SessionState::SIGNATURE_RECEIVED->value) {
			$this->crypto->completeAndReserve($sessionId, $actor->signRequest->getId(),
				$actor->actorId, $source->revision, $source->pdf, $signaturePem);
		}
		// Revalidate the current signer identity/approval immediately before
		// making the visible File/SignRequest publication transition.
		$authorizedAgain = $this->authorization->authorize($signRequestUuid, $method, $identity, $token);
		$publication = $this->publisher->publish($authorizedAgain, $sessionId, $signaturePem);
		$completed = $publication['session'];
		unset($publication['session']);
		return ['session' => $completed, 'retryAllowed' => false, 'publication' => $publication];
	}

	/** @return array<string, int|string>|null */
	public function status(
		string $signRequestUuid,
		string $method,
		string $identity,
		#[\SensitiveParameter] string $token,
		string $sessionId = '',
		string $attemptId = '',
	): ?array {
		$actor = $this->authorization->authorize($signRequestUuid, $method, $identity, $token, statusOnly: true);
		$requestId = $actor->signRequest->getId();
		$explicit = $sessionId !== '' || $attemptId !== '';
		$session = $explicit
			? $this->sessions->findForStatus($requestId, $actor->actorId, $sessionId, $attemptId)
			: $this->sessions->findForSignRequest($requestId, $actor->actorId);
		if ($session !== null) {
			$record = $this->laboratories->recordForRecovery((string)$session['integrationId']);
			$this->assertCanUseIntegration($record, $actor, $method, $identity, recoveryOnly: true);
			if ($explicit) {
				return $this->sessions->reconcileStatus((string)$session['id'], $requestId, $actor->actorId);
			}
		}
		return $session;
	}

	private function canUseIntegration(
		ExternalIntegrationRecord $record,
		AuthorizedRequest $actor,
		string $method,
		string $identity,
		bool $recoveryOnly = false,
	): bool {
		$signerUid = $method === IdentifyMethodService::IDENTIFY_ACCOUNT ? $identity : null;
		return $this->scopeAccess->canUse($record, $actor->file->getUserId(), $signerUid, $recoveryOnly);
	}

	private function assertCanUseIntegration(
		ExternalIntegrationRecord $record,
		AuthorizedRequest $actor,
		string $method,
		string $identity,
		bool $recoveryOnly = false,
	): void {
		if (!$this->canUseIntegration($record, $actor, $method, $identity, $recoveryOnly)) {
			throw new \DomainException('External signing integration is not permitted for this policy scope');
		}
	}

	private function certificate(CscIntegration $lab, string $credentialId, string $fingerprint): RemoteCertificate {
		$matches = $lab->certificates($credentialId);
		if (count($matches) !== 1 || !hash_equals($credentialId, $matches[0]->identifier)) {
			throw new \DomainException('CSC signing credential is not available for this request');
		}
		$this->assertCertificateFingerprint($matches[0], $fingerprint);
		return $matches[0];
	}

	private function assertCertificateFingerprint(RemoteCertificate $certificate, string $fingerprint): void {
		$actual = @openssl_x509_fingerprint($certificate->certificate->certificatePem, 'sha256');
		if (!is_string($actual) || !hash_equals($fingerprint, strtolower($actual))) {
			throw new \DomainException('CSC signing credential certificate has changed');
		}
	}
}
