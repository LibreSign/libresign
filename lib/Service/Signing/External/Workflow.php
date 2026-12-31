<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningOutcomeUncertainException;
use OCA\Libresign\Exception\ExternalSigningProviderUnavailableException;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Exception\ExternalSigningTimestampNotReadyException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProvider;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;

final class Workflow {
	private const string SESSION_LIFETIME = '+15 minutes';
	private const array NOTHING_TO_CONTINUE = [
		SessionState::SIGNING_PENDING,
		SessionState::UNCERTAIN,
		SessionState::REJECTED,
		SessionState::EXPIRED,
		SessionState::FAILED,
		SessionState::COMPLETED,
	];

	public function __construct(
		private Authorization $authorization,
		private IntegrationAccess $integrationAccess,
		private CredentialSelection $selection,
		private RemoteSigningProviders $providers,
		private SessionStore $sessions,
		private SigningOperation $operation,
		private Publication $publication,
		private DocumentSource $documents,
		private ContextFactory $contexts,
		private VisibleSignature $visibleSignature,
		private SourceFooter $sourceFooter,
		private SignerConnection $connection,
	) {
	}

	/**
	 * @return array{integrations: list<array{id: string, name: string, driverId: string, personalAuthorization: bool}>, credentials: list<array{id: string, certificateSha256: string, subject: string, keyType: 'rsa'|'ec', validTo: string}>}
	 */
	public function availability(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $integrationId = '',
	): array {
		$actor = $this->authorization->authorizeToInspect($signRequestUuid, $signatureMethod, $identifyValue, $signingToken, allowCompleted: true);
		if ($actor->signRequest->hasCompletedSigning() || $actor->file->hasParent() || $actor->file->isEnvelope()) {
			return ['integrations' => [], 'credentials' => []];
		}
		if ($integrationId === '') {
			return [
				'integrations' => $this->selection->listIntegrations($signRequestUuid, $signatureMethod, $identifyValue, $signingToken),
				'credentials' => [],
			];
		}
		return [
			'integrations' => [],
			'credentials' => $this->selection->discover($signRequestUuid, $signatureMethod, $identifyValue,
				$signingToken, $integrationId, $this->providerForIntegration()),
		];
	}

	/**
	 * @param array<array-key, mixed> $elements
	 * @return array<string, int|string>
	 */
	public function start(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $integrationId,
		string $credentialId,
		string $attemptId,
		array $elements = [],
		string $placement = '',
	): array {
		$actor = $this->authorization->authorize($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		$integration = $this->integrationAccess->requireUsable($actor, $integrationId);
		$source = $this->documents->forPreparation($actor->file);
		$visibleElement = $this->visibleSignature->select($actor, $elements, $placement);
		$footer = $this->sourceFooter->prepare($source, $actor->file);
		$offered = $this->selection->discover($signRequestUuid, $signatureMethod, $identifyValue,
			$signingToken, $integrationId, $this->providerForIntegration());
		$chosen = array_values(array_filter($offered, static fn (array $credential): bool => hash_equals($credential['id'], $credentialId)));
		if (count($chosen) !== 1) {
			throw new \InvalidArgumentException('Remote signing credential was not offered to this signer');
		}
		$certificate = $this->selection->requireCredentialForSigning($signRequestUuid, $signatureMethod, $identifyValue,
			$signingToken, $integrationId, $this->providerForIntegration(), $credentialId, $chosen[0]['certificateSha256']);
		$connection = $this->connection->collect();
		$signRequest = clone $actor->signRequest;
		$signRequest->setMetadata(SignerConnection::apply($signRequest->getMetadata() ?? [], $connection));
		$actor = new AuthorizedRequest($actor->file, $signRequest, $actor->actorId);
		$context = $this->contexts->create($footer['pdf'], $actor, $certificate->certificate, $visibleElement);
		return $this->operation->prepare($certificate, $integration, $context, $actor->actorId,
			$actor->signRequest->getId(), $attemptId, $source->revision, $source->pdf, new \DateTimeImmutable(self::SESSION_LIFETIME),
			$this->visibleSignature->describe($visibleElement, $elements), $connection, $footer['description']);
	}

	/** @return array{session: array<string, int|string>, publication: array{status: string, sessionId: string, signedNodeId: int, signedHash: string}|null} */
	public function continue(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $sessionId,
	): array {
		$actor = $this->authorization->authorizeToInspect($signRequestUuid, $signatureMethod, $identifyValue, $signingToken, allowCompleted: true);
		$signRequestId = $actor->signRequest->getId();
		$session = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId);
		$unsubmitted = in_array($session['status'], [SessionState::PREPARING->value, SessionState::READY_TO_SIGN->value], true);
		$integration = $unsubmitted
			? $this->integrationAccess->requireUsable($actor, (string)$session['integrationId'])
			: $this->integrationAccess->requireRecoverable((string)$session['integrationId']);
		if ($unsubmitted) {
			$session = $this->sessions->reconcileStatus($sessionId, $signRequestId, $actor->actorId);
		}
		if ($this->hasNothingToContinue($session)) {
			return ['session' => $session, 'publication' => null];
		}
		$source = $this->documents->get($actor->file);
		if ($unsubmitted) {
			try {
				$preparationChanged = !$this->visibleSignature->isCurrent($actor,
					$this->sessions->preparedVisibleSignature($sessionId, $signRequestId, $actor->actorId))
					|| !hash_equals($this->sessions->preparedFooter($sessionId, $signRequestId, $actor->actorId), $this->sourceFooter->describe($source, $actor->file));
				if ($preparationChanged || $session['documentRevision'] !== $source->revision
					|| !hash_equals((string)$session['documentSha256'], hash('sha256', $source->pdf))) {
					$this->authorization->authorize($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
					return [
						'session' => $this->sessions->discardOutdatedPreparation($sessionId, $signRequestId, $actor->actorId, $source->revision, $source->pdf, $preparationChanged),
						'publication' => null,
					];
				}
			} catch (\DomainException $exception) {
				// Another continuation or the expiration may have moved the session after it was read.
				$session = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId);
				if (in_array($session['status'], [SessionState::PREPARING->value, SessionState::READY_TO_SIGN->value], true)) {
					throw $exception;
				}
				if ($this->hasNothingToContinue($session)) {
					return ['session' => $session, 'publication' => null];
				}
				$unsubmitted = false;
			}
		}
		if ($unsubmitted) {
			if ($integration->revision !== (int)$session['integrationRevision']) {
				throw new \DomainException('External signing integration changed during signing');
			}
			try {
				try {
					$certificate = $this->selection->requireCredentialForSigning($signRequestUuid, $signatureMethod, $identifyValue,
						$signingToken, $integration->id, $this->providerForIntegration(), (string)$session['credentialId'],
						(string)$session['certificateSha256']);
				} catch (SignerException|ExternalSigningRequestNotSentException $failure) {
					throw new ExternalSigningProviderUnavailableException('The signing service did not provide the credential', 0, $failure);
				}
				$this->operation->sign($this->providers->forIntegration($integration), $certificate, $integration, $sessionId,
					$signRequestId, $actor->actorId, $source->revision, $source->pdf);
			} catch (ExternalSigningRevisionConflictException|ExternalSigningOutcomeUncertainException|ExternalSigningNotSubmittedException|ExternalSigningProviderUnavailableException|ExternalSigningTimestampNotReadyException|ExternalSigningTimestampUnsupportedException $exception) {
				$current = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId);
				if ($this->hasNothingToContinue($current)) {
					return ['session' => $current, 'publication' => null];
				}
				if (!in_array($current['status'], [SessionState::SIGNATURE_RECEIVED->value, SessionState::COMPLETING->value], true)) {
					throw $exception;
				}
			}
			$session = $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId);
		}
		if (!in_array($session['status'], [SessionState::SIGNATURE_RECEIVED->value, SessionState::COMPLETING->value], true)) {
			throw new \DomainException('External signing session has no continuation operation');
		}
		$publisher = $this->authorization->authorize($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		$certificatePem = $this->sessions->certificateForCompletion($sessionId, $signRequestId, $actor->actorId);
		if ($session['status'] === SessionState::SIGNATURE_RECEIVED->value) {
			try {
				$this->operation->completeAndReserve($sessionId, $signRequestId, $actor->actorId,
					$source->revision, $source->pdf, $certificatePem);
			} catch (ExternalSigningPublicationClosedException) {
				return ['session' => $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId), 'publication' => null];
			}
		}
		try {
			$published = $this->publication->publish($publisher->file, $publisher->signRequest, $publisher->actorId, $sessionId, $certificatePem);
		} catch (ExternalSigningPublicationClosedException) {
			return ['session' => $this->sessions->getForSignRequest($sessionId, $signRequestId, $actor->actorId), 'publication' => null];
		}
		$completed = $published['session'];
		unset($published['session']);
		return ['session' => $completed, 'publication' => $published];
	}

	/** @return array<string, int|string>|null */
	public function status(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		string $sessionId = '',
		string $attemptId = '',
	): ?array {
		$actor = $this->authorization->authorizeToInspect($signRequestUuid, $signatureMethod, $identifyValue, $signingToken, allowCompleted: true);
		$signRequestId = $actor->signRequest->getId();
		$explicit = $sessionId !== '' || $attemptId !== '';
		$session = $explicit
			? $this->sessions->findForStatus($signRequestId, $actor->actorId, $sessionId, $attemptId)
			: $this->sessions->findForSignRequest($signRequestId, $actor->actorId);
		if ($session === null) {
			return null;
		}
		$this->integrationAccess->requireRecoverable((string)$session['integrationId']);
		return $explicit ? $this->sessions->reconcileStatus((string)$session['id'], $signRequestId, $actor->actorId) : $session;
	}

	/** @param array<string, int|string> $session */
	private function hasNothingToContinue(array $session): bool {
		return in_array(SessionState::from((string)$session['status']), self::NOTHING_TO_CONTINUE, true);
	}

	/** @return \Closure(ExternalIntegrationRecord): RemoteSigningProvider */
	private function providerForIntegration(): \Closure {
		return $this->providers->forIntegration(...);
	}
}
