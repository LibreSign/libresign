<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Exception\PublicationArtifactNotRecordedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ICrypto;

/**
 * Durable, server-authoritative signing state, not a public API or a provider.
 *
 * #9603 MUST authenticate the actor, authorize the SignRequest and obtain the
 * latest revision and PDF bytes from trusted storage before every operation.
 * A session ID is a lookup identifier, NEVER a bearer authorization token.
 * #9603 also owns publication; this service only reserves it exactly once.
 *
 * SIGNING_PENDING is persisted BEFORE calling the private-key operation.
 * A crash in that window is indeterminate: it must never be replayed. There is
 * deliberately no method to return SIGNING_PENDING/UNCERTAIN to READY_TO_SIGN.
 */
final class SessionStore {
	use TTransactional;
	private const TABLE = 'libresign_ext_sign_session';
	private const PRIVATE_TABLE = 'libresign_ext_sign_private';
	private const AUDIT_TABLE = 'libresign_ext_sign_audit';
	private const ATTEMPT_TABLE = 'libresign_ext_sign_attempt';
	// Fail closed instead of accidentally overflowing MySQL TEXT or exhausting memory.

	public function __construct(
		private IDBConnection $db,
		private ICrypto $crypto,
		private ExperimentalFeaturesService $features,
		private ExternalIntegrationStore $integrations,
	) {
	}

	/**
	 * The caller has already authenticated/authorized $actorId against the
	 * SignRequest; $pdfBytes and $documentRevision come from trusted storage.
	 * An enabled integration and a public certificate known in advance are
	 * mandatory. The payload and opaque state are never taken from a client.
	 *
	 * @return array<string, int|string>
	 */
	public function create(
		string $actorId,
		int $signRequestId,
		string $attemptId,
		ExternalIntegrationRecord $integration,
		string $credentialId,
		string $certificatePem,
		string $documentRevision,
		#[\SensitiveParameter] string $pdfBytes,
		PreparedExternalOperation $prepared,
		\DateTimeImmutable $expiresAt,
		string $profile = 'pdf-basic',
	): array {
		$this->assertFeatureEnabled();
		if ($attemptId === '' || strlen($attemptId) > 128 || $signRequestId < 1 || $actorId === '' || strlen($actorId) > 255
			|| $credentialId === '' || strlen($credentialId) > 255
			|| $documentRevision === '' || strlen($documentRevision) > 128
			|| !in_array($profile, ['pdf-basic', 'pades-baseline-b'], true)
			|| $expiresAt->getTimestamp() <= time()) {
			throw new \InvalidArgumentException('Invalid external signing session context');
		}
		$documentHash = hash('sha256', $pdfBytes);
		if (!hash_equals($documentHash, $prepared->preparationInputSha256)) {
			throw new \DomainException('Prepared payload does not match authoritative document');
		}
		$certificateHash = $this->certificateFingerprint($certificatePem);
		$encrypted = $this->protect(PreparedStateCodec::encode($prepared, $certificatePem));
		if (strlen($encrypted) > PreparedStateCodec::MAX_STORED_BYTES) {
			throw new ExternalSigningPreparationTooLargeException('Encrypted signing preparation exceeds safe storage limit');
		}
		$id = bin2hex(random_bytes(16));
		$attemptKey = hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId . ':' . $attemptId);
		$slot = self::signerSlot($signRequestId, $actorId);
		$now = $this->now();
		try {
			$this->atomic(function () use ($integration, $id, $attemptKey, $slot, $actorId, $signRequestId, $credentialId, $certificateHash, $documentRevision, $documentHash, $encrypted, $expiresAt, $now, $profile): void {
				$this->integrations->lockIntegrationRow($integration->id, $integration->revision);
				$this->assertIntegration($integration->id, $integration->revision);
				$this->releaseInactiveSlot($slot, $actorId, $attemptKey);
				$qb = $this->db->getQueryBuilder();
				$qb->insert(self::TABLE)->values([
					'public_id' => $qb->createNamedParameter($id),
					'attempt_key' => $qb->createNamedParameter($attemptKey),
					'signer_slot' => $qb->createNamedParameter($slot),
					'actor_id' => $qb->createNamedParameter($actorId),
					'sign_request_id' => $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT),
					'active_request_id' => $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT),
					'signing_profile' => $qb->createNamedParameter($profile),
					'integration_id' => $qb->createNamedParameter($integration->id),
					'integration_revision' => $qb->createNamedParameter($integration->revision, IQueryBuilder::PARAM_INT),
					'credential_id' => $qb->createNamedParameter($credentialId),
					'certificate_sha256' => $qb->createNamedParameter($certificateHash),
					'document_revision' => $qb->createNamedParameter($documentRevision),
					'document_sha256' => $qb->createNamedParameter($documentHash),
					'payload_version' => $qb->createNamedParameter(PreparedStateCodec::RECOVERY_FORMAT, IQueryBuilder::PARAM_INT),
					'prepared_enc' => $qb->createNamedParameter($encrypted),
					'status' => $qb->createNamedParameter(SessionState::PREPARING->value),
					'revision' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
					'expires_at' => $qb->createNamedParameter(\DateTime::createFromImmutable($expiresAt), IQueryBuilder::PARAM_DATETIME_MUTABLE),
					'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE),
					'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE),
				])->executeStatement();
				$qb = $this->db->getQueryBuilder();
				$qb->insert(self::PRIVATE_TABLE)->values([
					'session_id' => $qb->createNamedParameter($id),
					'secrets_enc' => $qb->createNamedParameter(''),
				])->executeStatement();
				$this->audit($id, $actorId, 'created');
			}, $this->db);
		} catch (\OCP\DB\Exception $e) {
			// Only uniqueness conflicts permit idempotent recovery.
			if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$existing = $this->findBySlot($slot, $actorId);
			if ($existing !== null) {
				if (!hash_equals((string)$existing['attempt_key'], $attemptKey)) {
					throw new \DomainException('Another signing attempt already occupies this SignRequest');
				}
				if ($existing['integration_id'] !== $integration->id || (int)$existing['integration_revision'] !== $integration->revision
					|| $existing['credential_id'] !== $credentialId || $existing['signing_profile'] !== $profile) {
					throw new \DomainException('Idempotent signing attempt context changed');
				}
				$this->assertContext($existing, $documentRevision, $pdfBytes, $certificatePem);
				return $this->metadata($existing);
			}
			// A unique SignRequest constraint also rejects a second actor
			// (for example after switching from guest to Nextcloud login).
			// Do not reveal the existing actor/session identity to the caller.
			if ($this->findBySignRequestId($signRequestId) !== null) {
				throw new \DomainException('Another signing actor already occupies this SignRequest', 0, $e);
			}
			$qb = $this->db->getQueryBuilder();
			if ($qb->select('id')->from(self::TABLE)
				->where($qb->expr()->eq('attempt_key', $qb->createNamedParameter($attemptKey)))
				->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
				->executeQuery()->fetchOne() !== false) {
				throw new \DomainException('Inactive signing attempt requires a new attempt identifier', 0, $e);
			}
			throw $e;
		}
		return $this->get($id, $actorId);
	}

	/** @param array<string, mixed> $row */
	private function isInactiveUnsubmitted(array $row): bool {
		if (!in_array($row['status'], ['preparing', 'interaction_required', 'authorization_pending', 'ready_to_sign', 'expired'], true)) {
			return false;
		}
		if ($row['status'] !== SessionState::EXPIRED->value
			&& (new \DateTimeImmutable((string)$row['expires_at']))->getTimestamp() > time()) {
			$integration = $this->integrations->find((string)$row['integration_id']);
			if ($integration !== null && $integration->enabled
				&& $integration->revision === (int)$row['integration_revision']) {
				return false;
			}
		}
		// A stale or expired preparation is replaceable only when no durable
		// submission exists. The conditional revision update below also
		// prevents releasing a slot concurrently claimed by another worker.
		$qb = $this->db->getQueryBuilder();
		return $qb->select('session_id')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter((string)$row['public_id'])))
			->executeQuery()->fetchOne() === false;
	}

	private function releaseInactiveSlot(string $slot, string $actorId, string $attemptKey): void {
		$row = $this->findBySlot($slot, $actorId);
		if ($row === null || !$this->isInactiveUnsubmitted($row)) {
			return;
		}
		if (hash_equals((string)$row['attempt_key'], $attemptKey)) {
			throw new \DomainException('Inactive signing attempt requires a new attempt identifier');
		}
		$this->retireUnsubmittedPreparation($row, $actorId);
	}

	/** @param array<string, mixed> $row */
	private function retireUnsubmittedPreparation(array $row, string $actorId): void {
		$this->assertRevisionAndBump($row, (int)$row['revision'], $actorId, SessionState::EXPIRED);
		$id = (string)$row['public_id'];
		$this->releaseUnusedPreparation($id);
		$this->audit($id, $actorId, 'inactive_slot_released');
	}

	/** Release only after a transaction proves that no private-key call occurred. */
	private function releaseUnusedPreparation(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('active_request_id', $qb->createNamedParameter(null))
			->set('signer_slot', $qb->createNamedParameter(hash('sha256', 'released:' . $id)))
			->set('prepared_enc', $qb->createNamedParameter(''))
			->set('signature_enc', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::PRIVATE_TABLE)->set('secrets_enc', $qb->createNamedParameter(''))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeStatement();
	}

	/** Internal publication journal; never part of a signer API response. */
	public function publicationArtifact(string $id, string $actorId): ?PublicationArtifact {
		$row = $this->load($id, $actorId);
		return PublicationArtifact::decode($row['publication_artifact'] === null ? null : (string)$row['publication_artifact']);
	}

	/**
	 * Persist the freshly staged node identity before the filesystem move. Bump
	 * the revision so a competing terminal transition cannot commit this artifact.
	 *
	 * @throws PublicationArtifactNotRecordedException Only when no journal
	 *                                                 write was attempted or the transaction was successfully rolled back
	 *                                                 before attempting commit. Any other exception leaves the outcome unknown.
	 * @return array<string, int|string>
	 */
	public function recordPublicationArtifact(string $id, string $actorId, int $expectedRevision, PublicationArtifact $artifact): array {
		$enteredTransaction = false;
		try {
			$row = $this->load($id, $actorId);
			if ($row['status'] !== SessionState::COMPLETING->value || $row['publication_artifact'] !== null) {
				throw new ExternalSigningRevisionConflictException('Publication artifact already recorded or session closed');
			}
			$this->atomic(function () use ($id, $row, $actorId, $expectedRevision, $artifact, &$enteredTransaction): void {
				$enteredTransaction = true;
				try {
					$this->assertRevisionAndBump($row, $expectedRevision, $actorId);
					$qb = $this->db->getQueryBuilder();
					$qb->update(self::TABLE)
						->set('publication_artifact', $qb->createNamedParameter(json_encode($artifact, JSON_THROW_ON_ERROR)))
						->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
						->executeStatement();
					$this->audit($id, $actorId, 'publication_artifact_recorded');
				} catch (\Throwable $e) {
					// TTransactional rethrows this marker only after rollback.
					// A rollback failure replaces it with the database error.
					throw new PublicationArtifactNotRecordedException($e);
				}
			}, $this->db);
		} catch (\Throwable $e) {
			if (!$enteredTransaction) {
				// Initial read, precondition or transaction start failed.
				throw new PublicationArtifactNotRecordedException($e);
			}
			// A commit or rollback error is not proof that the journal is absent.
			throw $e;
		}
		// A read failure after committing must also retain the recorded node.
		return $this->get($id, $actorId);
	}

	/**
	 * Bounded, operator-only listing of submissions needing reconciliation.
	 *
	 * @return array{items:list<array{id:string,signRequestId:int,integrationId:string,revision:int,status:string}>,nextCursor:?int}
	 */
	public function listForOperator(?string $integrationId, int $after): array {
		if ($after < 0 || ($integrationId !== null && preg_match('/^[a-f0-9]{32}$/D', $integrationId) !== 1)) {
			throw new \InvalidArgumentException('Invalid integration ID or pagination cursor');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'public_id', 'sign_request_id', 'integration_id', 'revision', 'status')
			->from(self::TABLE)
			->where($qb->expr()->gt('id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(
				['signing_pending', 'uncertain', 'signature_received', 'completing'], IQueryBuilder::PARAM_STR_ARRAY,
			)))
			->orderBy('id', 'ASC')->setMaxResults(101);
		if ($integrationId !== null) {
			$qb->andWhere($qb->expr()->eq('integration_id', $qb->createNamedParameter($integrationId)));
		}
		$rows = $qb->executeQuery()->fetchAllAssociative();
		$items = [];
		$nextCursor = null;
		foreach ($rows as $row) {
			if (count($items) === 100) {
				break;
			}
			$items[] = [
				'id' => (string)$row['public_id'],
				'signRequestId' => (int)$row['sign_request_id'],
				'integrationId' => (string)$row['integration_id'],
				'revision' => (int)$row['revision'],
				'status' => (string)$row['status'],
			];
			$nextCursor = (int)$row['id'];
		}
		return ['items' => $items, 'nextCursor' => count($rows) > 100 ? $nextCursor : null];
	}

	/**
	 * Operator-only inspection, deliberately available with the feature off.
	 * Never expose preparation, signature, continuation secrets or actor identity.
	 *
	 * @return array{id:string,signRequestId:int,integrationId:string,revision:int,status:string,operationId:?string,attemptStatus:?string,artifact:?PublicationArtifact,artifactRemoved:bool}
	 */
	public function inspectForOperator(string $id): array {
		$row = $this->loadForOperator($id);
		$qb = $this->db->getQueryBuilder();
		$attempt = $qb->select('operation_id', 'status')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchAssociative();
		$qb = $this->db->getQueryBuilder();
		$removed = $qb->select('event')->from(self::AUDIT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter('operator_artifact_removed')))
			->setMaxResults(1)->executeQuery()->fetchOne() !== false;
		return [
			'id' => $id,
			'signRequestId' => (int)$row['sign_request_id'],
			'integrationId' => (string)$row['integration_id'],
			'revision' => (int)$row['revision'],
			'status' => (string)$row['status'],
			'operationId' => $attempt === false ? null : (string)$attempt['operation_id'],
			'attemptStatus' => $attempt === false ? null : (string)$attempt['status'],
			'artifact' => PublicationArtifact::decode($row['publication_artifact'] === null ? null : (string)$row['publication_artifact']),
			'artifactRemoved' => $removed,
		];
	}

	/**
	 * Close an irrecoverable attempt without asserting that the provider did
	 * not sign. Only the operator reconciliation command may call this.
	 * Keep the submission ledger, exclusive SignRequest slot and encrypted
	 * cryptographic evidence; discard continuation authorization material.
	 * The caller must hold the session side-effect lock.
	 */
	public function abandonForOperator(string $id, int $expectedRevision): void {
		$row = $this->loadForOperator($id);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		if ($row['status'] === SessionState::FAILED->value) {
			// Allow a subsequent artifact cleanup after a crash or storage error.
			return;
		}
		if (!in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)) {
			throw new \DomainException('Only an unresolved submitted signing session can be abandoned');
		}
		if ($row['status'] === SessionState::SIGNING_PENDING->value
			&& (new \DateTimeImmutable((string)$row['expires_at']))->getTimestamp() > time()) {
			throw new \DomainException('A pending submission must reach its expiry before operator abandonment');
		}
		$this->atomic(function () use ($row, $id, $expectedRevision): void {
			$this->assertRevisionAndBump($row, $expectedRevision, (string)$row['actor_id'], SessionState::FAILED);
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::PRIVATE_TABLE)
				->set('secrets_enc', $qb->createNamedParameter(''))
				->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
				->executeStatement();
			$this->audit($id, 'system:occ', 'operator_abandoned');
		}, $this->db);
	}

	/** Record confirmed removal without erasing the historical artifact identity. */
	public function auditOperatorArtifactRemoval(string $id): void {
		$row = $this->loadForOperator($id);
		if ($row['status'] !== SessionState::FAILED->value || $row['publication_artifact'] === null) {
			throw new \DomainException('No abandoned CSC publication artifact');
		}
		$this->audit($id, 'system:occ', 'operator_artifact_removed');
	}

	/** @return array<string, mixed> */
	private function loadForOperator(string $id): array {
		if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		return $row;
	}

	/**
	 * Internal conflict lookup only, never exposed as an API: a foreign
	 * actor must not discover another signer's credential or session ID.
	 *
	 * @return array<string, mixed>|null
	 */
	private function findBySignRequestId(int $signRequestId): ?array {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('id')->from(self::TABLE)
			->where($qb->expr()->eq('active_request_id',
				$qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1)->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	/**
	 * A stable, per-actor SignRequest slot permits safe session recovery on a
	 * subsequent request or PHP worker without client-supplied prepared state.
	 */
	private static function signerSlot(int $signRequestId, string $actorId): string {
		return hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId);
	}

	/** @return array<string, mixed>|null */
	private function findBySlot(string $slot, string $actorId): ?array {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('signer_slot', $qb->createNamedParameter($slot)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
			->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	/**
	 * Public metadata read. Does not return protected payload/signature/SAD.
	 *
	 * @return array<string, int|string>
	 */
	public function get(string $id, string $actorId): array {
		$row = $this->load($id, $actorId);
		return $this->metadata($row);
	}

	/**
	 * Find the sole durable session for the server-authorized signer and
	 * SignRequest, including terminal or uncertain states. No secret material
	 * or trusted prepared state is returned. An API caller MUST first resolve
	 * the current authenticated or invited signer, authorize the SignRequest,
	 * then supply the server-derived actor ID. This method is NOT an access
	 * policy or permission to submit another private-key operation.
	 *
	 * @return array<string, int|string>|null
	 */
	public function findForSignRequest(int $signRequestId, string $actorId): ?array {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		$row = $this->findBySlot(self::signerSlot($signRequestId, $actorId), $actorId);
		return $row === null || $this->isInactiveUnsubmitted($row) ? null : $this->metadata($row);
	}

	/**
	 * Lookup for explicit status recovery. Prefer the current slot, otherwise
	 * resolve the original preparation key or session ID within this actor
	 * and request. A missing result is never proof of non-submission.
	 *
	 * @return array<string, int|string>|null
	 */
	public function findForStatus(int $signRequestId, string $actorId, string $sessionId, string $attemptId): ?array {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		if (($sessionId !== '' && preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1)
			|| strlen($attemptId) > 128 || ($sessionId !== '' && $attemptId !== '')) {
			throw new \InvalidArgumentException('Invalid signing status reference');
		}
		$current = $this->findBySlot(self::signerSlot($signRequestId, $actorId), $actorId);
		if ($current !== null) {
			return $this->metadata($current);
		}
		// Never disclose a different actor's session or make an old terminal
		// result look like proof that a competing active attempt is absent.
		if ($this->findBySignRequestId($signRequestId) !== null) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('sign_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)));
		if ($sessionId !== '') {
			$qb->andWhere($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)));
		} elseif ($attemptId !== '') {
			$key = hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId . ':' . $attemptId);
			$qb->andWhere($qb->expr()->eq('attempt_key', $qb->createNamedParameter($key)));
		} else {
			return null;
		}
		$row = $qb->executeQuery()->fetchAssociative();
		return $row === false ? null : $this->metadata($row);
	}

	/**
	 * Once the workflow has rechecked the retained integration scope, retire
	 * a stale preparation atomically. A racing claim wins or loses the CAS;
	 * the client never receives an expired result for a submitted signature.
	 *
	 * @return array<string, int|string>
	 */
	public function reconcileStatus(string $id, int $signRequestId, string $actorId): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['sign_request_id'] !== $signRequestId) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		if ($row['active_request_id'] !== null && $this->isInactiveUnsubmitted($row)) {
			$this->atomic(function () use ($row, $actorId): void {
				$this->retireUnsubmittedPreparation($row, $actorId);
			}, $this->db);
			return $this->get($id, $actorId);
		}
		return $this->metadata($row);
	}

	/**
	 * Read one session only if it belongs to the expected server-authorized
	 * actor AND SignRequest. A session ID is never a bearer access token.
	 *
	 * @return array<string, int|string>
	 */
	public function getForSignRequest(string $sessionId, int $signRequestId, string $actorId): array {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		$row = $this->load($sessionId, $actorId);
		if ((int)$row['sign_request_id'] !== $signRequestId) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		return $this->metadata($row);
	}

	private function validateSignerContext(int $signRequestId, string $actorId): void {
		if ($signRequestId < 1 || $actorId === '' || strlen($actorId) > 255) {
			throw new \InvalidArgumentException('Invalid signing session context');
		}
	}

	/**
	 * Revalidate the *current* trusted document and certificate before
	 * accessing the prepared operation, not only at session creation.
	 */
	public function resume(
		string $id,
		string $actorId,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): PreparedExternalOperation {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if (in_array($row['status'], [
			SessionState::SIGNING_PENDING->value,
			SessionState::UNCERTAIN->value,
			SessionState::COMPLETING->value,
			SessionState::COMPLETED->value,
			SessionState::REJECTED->value,
			SessionState::EXPIRED->value,
			SessionState::FAILED->value,
		], true)) {
			throw new ExternalSigningRevisionConflictException('Signing session is terminal');
		}
		return $this->restorePrepared((string)$row['prepared_enc']);
	}

	/** Only for #9603 PDF completion, never for a new remote key submission. */
	public function preparedForCompletion(
		string $id, string $actorId, string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes, string $expectedCertificatePem,
	): PreparedExternalOperation {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if (!in_array($row['status'], [SessionState::SIGNATURE_RECEIVED->value, SessionState::COMPLETING->value], true)) {
			throw new \DomainException('Completion preparation unavailable');
		}
		return $this->restorePrepared((string)$row['prepared_enc']);
	}

	/**
	 * Compare-and-swap transition. The expected revision is mandatory.
	 * Every request, including duplicate callbacks, competes at DB level.
	 *
	 * @return array<string, int|string>
	 */
	public function advance(
		string $id,
		string $actorId,
		int $expectedRevision,
		SessionState $next,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		$previous = SessionState::from((string)$row['status']);
		if (!$previous->allows($next)) {
			throw new \DomainException('Invalid external signing session transition');
		}
		// A submitted operation can only be resolved by explicit, authenticated
		// reconciliation; a network timeout is never proof of failure.
		if (in_array($previous, [SessionState::SIGNING_PENDING, SessionState::UNCERTAIN], true)
			&& in_array($next, [SessionState::FAILED, SessionState::REJECTED], true)) {
			throw new \DomainException('Submitted operation requires explicit reconciliation');
		}
		// Transitions with protected side effects have dedicated atomic APIs.
		if (in_array($next, [SessionState::SIGNING_PENDING, SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING, SessionState::COMPLETED], true)) {
			throw new \DomainException('Use the protected signing result or completion API');
		}
		return $this->cas($row, $actorId, $expectedRevision, $next);
	}

	/**
	 * Durable write-ahead reservation BEFORE invoking any external private key.
	 * An ambiguous crash window never creates another reservation or retry.
	 */
	public function claimSigning(
		string $id, string $actorId, int $expectedRevision,
		string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): SubmissionReservation {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if ($row['status'] !== SessionState::READY_TO_SIGN->value) {
			throw new \DomainException('Cryptographic operation already reserved or not authorized');
		}
		$operationId = bin2hex(random_bytes(16));
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $id, $operationId): void {
			$this->integrations->lockIntegrationRow((string)$row['integration_id'], (int)$row['integration_revision']);
			$this->assertIntegration((string)$row['integration_id'], (int)$row['integration_revision']);
			// Take the session write lock before sampling expiry. The guarded
			// update cannot then wait past the deadline on another session writer.
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::TABLE)
				->set('revision', $qb->createFunction('revision'))
				->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
				->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
				->executeStatement();
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, SessionState::SIGNING_PENDING, requireUnexpired: true);
			$qb = $this->db->getQueryBuilder();
			$qb->insert(self::ATTEMPT_TABLE)->values([
				'session_id' => $qb->createNamedParameter($id),
				'operation_id' => $qb->createNamedParameter($operationId),
				'status' => $qb->createNamedParameter('reserved'),
				'created_at' => $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE),
				'updated_at' => $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE),
			])->executeStatement();
			$this->audit($id, $actorId, 'signing_reserved');
		}, $this->db);
		// All receipt fields originate from the committed reservation. Do not
		// introduce a post-commit read that could fail before the provider call.
		return new SubmissionReservation($id, $actorId, $expectedRevision + 1, $operationId);
	}

	/**
	 * Reserve one publication transition; #9603 owns actual PDF publication.
	 * A crash after this reservation requires reconciliation, not a new write.
	 * @return array<string, int|string>
	 */
	public function reservePublication(
		string $id, string $actorId, int $expectedRevision,
		string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if ($row['status'] !== SessionState::SIGNATURE_RECEIVED->value) {
			throw new \DomainException('Publication cannot be reserved again');
		}
		return $this->cas($row, $actorId, $expectedRevision, SessionState::COMPLETING);
	}

	/**
	 * Finish recording the result of an operation that was already reserved
	 * and authorized. This is not an entry point for signing or publication.
	 * The receipt must match the pending session AND its durable attempt.
	 * A feature toggle must not discard a valid in-flight provider response.
	 */
	public function recordReservedSignature(SubmissionReservation $reservation, #[\SensitiveParameter] string $signature): void {
		$encrypted = $this->encryptSignature($signature);
		$this->atomic(function () use ($reservation, $encrypted, $signature): void {
			$row = $this->load($reservation->sessionId, $reservation->actorId);
			$state = SessionState::from((string)$row['status']);
			$revision = (int)$row['revision'];
			if (in_array($state, [SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING], true)
				&& $revision > $reservation->revision) {
				// A previous commit may have succeeded without its acknowledgement.
				// Accept only the original receipt and exactly the stored signature.
				$qb = $this->db->getQueryBuilder();
				$operation = $qb->select('operation_id')->from(self::ATTEMPT_TABLE)
					->where($qb->expr()->eq('session_id', $qb->createNamedParameter($reservation->sessionId)))
					->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('received')))
					->executeQuery()->fetchOne();
				if (!is_string($operation) || !hash_equals($operation, $reservation->operationId)
					|| !hash_equals($this->decodeStoredSignature($row), $signature)) {
					throw new ExternalSigningRevisionConflictException('Stored signing result does not match the reservation');
				}
				return;
			}
			if ($state === SessionState::SIGNING_PENDING && $revision === $reservation->revision) {
				$attemptStatus = 'reserved';
			} elseif ($state === SessionState::UNCERTAIN && $revision > $reservation->revision) {
				$attemptStatus = 'uncertain';
			} else {
				throw new ExternalSigningRevisionConflictException('Signing reservation is no longer pending');
			}
			$this->assertRevisionAndBump($row, $revision, $reservation->actorId, SessionState::SIGNATURE_RECEIVED, $encrypted);
			$this->settleReservedAttempt($reservation, $attemptStatus, 'received');
			$this->audit($reservation->sessionId, $reservation->actorId, 'signature_received');
		}, $this->db);
	}

	/**
	 * Settle the exact committed reservation with the adapter's failure
	 * classification. An ambiguous or interrupted attempt remains exclusive.
	 * The adapter must prove a definite failure before the private-key call
	 * to classify it as NOT_SUBMITTED.
	 */
	public function recordReservedFailure(SubmissionReservation $reservation, SubmissionFailure $failure): void {
		$this->atomic(function () use ($reservation, $failure): void {
			$row = $this->load($reservation->sessionId, $reservation->actorId);
			if ($row['status'] !== SessionState::SIGNING_PENDING->value) {
				throw new ExternalSigningRevisionConflictException('Signing reservation is no longer pending');
			}
			$next = $failure === SubmissionFailure::NOT_SUBMITTED ? SessionState::REJECTED : SessionState::UNCERTAIN;
			$this->assertRevisionAndBump($row, $reservation->revision, $reservation->actorId, $next);
			$this->settleReservedAttempt($reservation, 'reserved', $failure->value);
			if ($failure === SubmissionFailure::NOT_SUBMITTED) {
				$this->releaseUnusedPreparation($reservation->sessionId);
			}
			$this->audit($reservation->sessionId, $reservation->actorId, $failure->value);
		}, $this->db);
	}

	/** Match the operation identity inside the same transaction as the state transition. */
	private function settleReservedAttempt(SubmissionReservation $reservation, string $expected, string $next): void {
		$qb = $this->db->getQueryBuilder();
		$changed = $qb->update(self::ATTEMPT_TABLE)
			->set('status', $qb->createNamedParameter($next))
			->set('updated_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($reservation->sessionId)))
			->andWhere($qb->expr()->eq('operation_id', $qb->createNamedParameter($reservation->operationId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($expected)))
			->executeStatement();
		if ($changed !== 1) {
			throw new ExternalSigningRevisionConflictException('Signing reservation does not match the durable operation');
		}
	}

	private function encryptSignature(#[\SensitiveParameter] string $signature): string {
		if ($signature === '' || strlen($signature) > 65536) {
			throw new \InvalidArgumentException('Invalid external signature length');
		}
		return $this->protect(base64_encode($signature));
	}

	/**
	 * Atomically store an authenticated provider result. The consuming
	 * workflow MUST validate provider authenticity and the raw signature
	 * against the expected certificate before accepting or publishing it.
	 * A late authentic response may resolve an UNCERTAIN outcome.
	 *
	 * @return array<string, int|string>
	 */
	public function receiveSignature(
		string $id,
		string $actorId,
		int $expectedRevision,
		#[\SensitiveParameter] string $signature,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		$state = SessionState::from((string)$row['status']);
		if (!in_array($state, [SessionState::SIGNING_PENDING, SessionState::UNCERTAIN], true)) {
			throw new \DomainException('No pending external signature');
		}
		$encrypted = $this->encryptSignature($signature);
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $id, $encrypted): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, SessionState::SIGNATURE_RECEIVED, $encrypted);
			$this->updateAttempt($id, 'received');
			$this->audit($id, $actorId, 'signature_received');
		}, $this->db);
		return $this->get($id, $actorId);
	}

	/**
	 * Complete the publication reservation exactly once. The caller MUST first
	 * publish a validated PDF through an idempotent, revision-checked workflow
	 * transaction. A repeated call returns the completed metadata, but never
	 * grants a second publication reservation.
	 *
	 * @return array<string, int|string>
	 */
	public function markCompleted(
		string $id,
		string $actorId,
		int $expectedRevision,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ($row['status'] === SessionState::COMPLETED->value) {
			return $this->metadata($row);
		}
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if ($row['status'] !== SessionState::COMPLETING->value) {
			throw new \DomainException('Publication has not been reserved');
		}
		return $this->cas($row, $actorId, $expectedRevision, SessionState::COMPLETED);
	}

	/**
	 * Restore the preparation's pinned public certificate for an already
	 * received signature. No CSC discovery or second signHash is permitted.
	 *
	 * Legacy version-1 sessions have no snapshot; callers may use the
	 * original remote certificate lookup for those sessions only.
	 */
	public function certificateForCompletion(string $id, int $signRequestId, string $actorId): ?string {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ((int)$row['sign_request_id'] !== $signRequestId
			|| !in_array($row['status'], [
				SessionState::SIGNATURE_RECEIVED->value,
				SessionState::COMPLETING->value,
			], true)) {
			throw new \DomainException('No received external signature available for recovery');
		}
		$this->assertIntegration((string)$row['integration_id'], (int)$row['integration_revision'], recoveryOnly: true,
			selfContained: (int)$row['payload_version'] === PreparedStateCodec::RECOVERY_FORMAT);
		try {
			$pem = PreparedStateCodec::recoveryCertificate($this->unprotect((string)$row['prepared_enc']));
			if ($pem === null && (int)$row['payload_version'] === PreparedStateCodec::RECOVERY_FORMAT) {
				throw new \UnexpectedValueException('Pinned recovery certificate is missing');
			}
			if ($pem !== null && !hash_equals(
				(string)$row['certificate_sha256'], $this->certificateFingerprint($pem),
			)) {
				throw new \UnexpectedValueException('Stored certificate fingerprint changed');
			}
			return $pem;
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Signing certificate recovery data is invalid');
		}
	}

	/** A signature is accessible only to the original server-authorized actor. */
	public function readSignature(string $id, string $actorId): string {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if (!in_array($row['status'], [
			SessionState::SIGNATURE_RECEIVED->value,
			SessionState::COMPLETING->value,
		], true)) {
			throw new \DomainException('No authenticated external signature available');
		}
		return $this->decodeStoredSignature($row);
	}

	/** @param array<string, mixed> $row */
	private function decodeStoredSignature(array $row): string {
		if (!is_string($row['signature_enc']) || $row['signature_enc'] === '') {
			throw new \DomainException('No authenticated external signature available');
		}
		$signature = base64_decode($this->unprotect($row['signature_enc']), true);
		if (!is_string($signature) || $signature === '') {
			throw new \UnexpectedValueException('Malformed stored external signature');
		}
		return $signature;
	}

	/**
	 * Protected provider continuation data: no plaintext stored on the
	 * session row, and no public session read can access the secret table.
	 *
	 * @param array<string, string> $secrets
	 * @return array<string, int|string>
	 */
	public function saveContinuation(
		string $id,
		string $actorId,
		int $expectedRevision,
		#[\SensitiveParameter] array $secrets,
	): array {
		$this->assertFeatureEnabled();
		$json = ContinuationCodec::encode($secrets);
		$row = $this->load($id, $actorId);
		if (in_array($row['status'], ['completed', 'rejected', 'expired', 'failed'], true)
			|| (new \DateTimeImmutable((string)$row['expires_at']))->getTimestamp() <= time()) {
			throw new \DomainException('Expired or terminal signing session cannot change');
		}
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $id, $json): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId);
			$qb = $this->db->getQueryBuilder();
			$updated = $qb->update(self::PRIVATE_TABLE)
				->set('secrets_enc', $qb->createNamedParameter($this->protect($json)))
				->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
				->executeStatement();
			if ($updated !== 1) {
				throw new \RuntimeException('Private session storage unavailable');
			}
			$this->audit($id, $actorId, 'continuation_updated');
		}, $this->db);
		return $this->get($id, $actorId);
	}

	/** @return array<string, string> */
	public function readContinuation(string $id, string $actorId): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if (in_array($row['status'], ['completed', 'rejected', 'expired', 'failed'], true)) {
			throw new \DomainException('Terminal session continuation is unavailable');
		}
		$qb = $this->db->getQueryBuilder();
		$cipher = $qb->select('secrets_enc')->from(self::PRIVATE_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchOne();
		if (!is_string($cipher)) {
			throw new \UnexpectedValueException('Private session record missing');
		}
		if ($cipher === '') {
			return [];
		}
		return ContinuationCodec::decode($this->unprotect($cipher));
	}

	/**
	 * Termination/expiry removes token material, not audit history.
	 * The prepared state is no longer returned to a terminal caller.
	 *
	 * This does not retry an operation and is safe if two cleaners compete.
	 */
	public function expire(string $id, string $actorId, int $expectedRevision): array {
		$row = $this->load($id, $actorId);
		if (time() < (new \DateTimeImmutable((string)$row['expires_at']))->getTimestamp()) {
			throw new \DomainException('Session has not expired');
		}
		$state = SessionState::from((string)$row['status']);
		// Once a private-key submission or document publication starts,
		// expiry is not proof that the side effect did not happen.
		// Neither state may be reopened or silently retried.
		if (in_array($state, [SessionState::UNCERTAIN, SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING], true)) {
			return $this->metadata($row);
		}
		$next = $state === SessionState::SIGNING_PENDING
			? SessionState::UNCERTAIN
			: SessionState::EXPIRED;
		if (!$state->allows($next)) {
			throw new \DomainException('Cannot expire terminal session');
		}
		return $this->cas($row, $actorId, $expectedRevision, $next);
	}

	/**
	 * Conditional DB update linearizes concurrent requests; no SELECT-then-
	 * UPDATE race and no new cryptographic call on an expired signing claim.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, int|string>
	 */
	private function cas(
		array $row,
		string $actorId,
		int $expectedRevision,
		SessionState $next,
		?string $encryptedSignature = null,
	): array {
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $next, $encryptedSignature): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, $next, $encryptedSignature);
			if (in_array($next, [
				SessionState::COMPLETED,
				SessionState::REJECTED,
				SessionState::EXPIRED,
				SessionState::FAILED,
			], true)) {
				$purge = $this->db->getQueryBuilder();
				$purge->update(self::TABLE)
					->set('prepared_enc', $purge->createNamedParameter(''))
					->set('signature_enc', $purge->createNamedParameter(null))
					->where($purge->expr()->eq('public_id', $purge->createNamedParameter((string)$row['public_id'])))
					->executeStatement();
				$qb = $this->db->getQueryBuilder();
				$qb->update(self::PRIVATE_TABLE)->set('secrets_enc', $qb->createNamedParameter(''))
					->where($qb->expr()->eq('session_id', $qb->createNamedParameter((string)$row['public_id'])))
					->executeStatement();
			}
			if ($next === SessionState::UNCERTAIN) {
				$this->updateAttempt((string)$row['public_id'], 'uncertain');
			}
			$this->audit((string)$row['public_id'], $actorId, $next->value);
		}, $this->db);
		return $this->get((string)$row['public_id'], $actorId);
	}

	private function updateAttempt(string $sessionId, string $status): void {
		$qb = $this->db->getQueryBuilder();
		$changed = $qb->update(self::ATTEMPT_TABLE)
			->set('status', $qb->createNamedParameter($status))
			->set('updated_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
			->executeStatement();
		if ($changed !== 1) {
			throw new \RuntimeException('Durable signing attempt missing');
		}
	}

	/** @param array<string, mixed> $row */
	private function assertRevisionAndBump(
		array $row,
		int $expectedRevision,
		string $actorId,
		?SessionState $next = null,
		?string $encryptedSignature = null,
		bool $requireUnexpired = false,
	): void {
		if ($expectedRevision < 1 || (int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('revision', $qb->createFunction('revision + 1'))
			->set('updated_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE));
		if ($next !== null) {
			$qb->set('status', $qb->createNamedParameter($next->value));
		}
		if ($encryptedSignature !== null) {
			$qb->set('signature_enc', $qb->createNamedParameter($encryptedSignature));
		}
		if ($requireUnexpired) {
			$qb->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		}
		$changed = $qb->andWhere($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$row['public_id'])))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
			->andWhere($qb->expr()->eq('revision', $qb->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter((string)$row['status'])))
			->executeStatement();
		if ($changed !== 1) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
	}

	/** @return array<string, mixed> */
	private function load(string $id, string $actorId): array {
		if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || $actorId === '') {
			throw new \OutOfBoundsException('Signing session not found');
		}
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
			->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		return $row;
	}

	/** @param array<string, mixed> $row */
	private function assertContext(
		array $row,
		string $documentRevision,
		string $currentPdfBytes,
		string $expectedCertificatePem,
	): void {
		$this->assertIntegration((string)$row['integration_id'], (int)$row['integration_revision'],
			recoveryOnly: in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true),
			selfContained: (int)$row['payload_version'] === PreparedStateCodec::RECOVERY_FORMAT);
		if ($row['document_revision'] !== $documentRevision
			|| !hash_equals((string)$row['document_sha256'], hash('sha256', $currentPdfBytes))) {
			throw new \DomainException('Source document revision has changed');
		}
		if (!hash_equals((string)$row['certificate_sha256'], $this->certificateFingerprint($expectedCertificatePem))) {
			throw new \DomainException('External signer certificate changed');
		}
		$expires = (new \DateTimeImmutable((string)$row['expires_at']))->getTimestamp();
		if ($expires <= time() && !in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)) {
			throw new \DomainException('External signing session expired');
		}
	}

	private function assertIntegration(string $id, int $revision, bool $recoveryOnly = false, bool $selfContained = false): void {
		// A submitted version-2 preparation carries its own pinned certificate
		// and cryptographic state. It never uses the current provider settings
		// or credentials. The workflow still authorizes the signer against
		// the retained integration's immutable scope before publication.
		if ($recoveryOnly && $selfContained) {
			if ($this->integrations->findRetainedReference($id) === null) {
				throw new \DomainException('External signing integration reference is unavailable');
			}
			return;
		}
		$stored = $this->integrations->find($id);
		// Legacy preparations may still need the original provider revision.
		// Disabling stops new submissions but permits pinned recovery.
		if ($recoveryOnly && $stored !== null && !$stored->enabled && $stored->revision === $revision + 1) {
			return;
		}
		if ($stored === null || !$stored->enabled || $stored->revision !== $revision) {
			throw new \DomainException('External signing integration has changed or was disabled');
		}
	}

	private function certificateFingerprint(string $pem): string {
		$cert = @openssl_x509_read($pem);
		if ($cert === false || !openssl_x509_export($cert, $normalized)) {
			throw new \InvalidArgumentException('Expected certificate must be valid X.509');
		}
		$der = base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $normalized), true);
		if (!is_string($der)) {
			throw new \InvalidArgumentException('Invalid expected certificate');
		}
		return hash('sha256', $der);
	}

	private function restorePrepared(string $encrypted): PreparedExternalOperation {
		try {
			return PreparedStateCodec::decode($this->unprotect($encrypted));
		} catch (\Throwable) {
			// The API never exposes decryption or stored-format details.
			throw new \UnexpectedValueException('Prepared signing session cannot be restored');
		}
	}

	private function protect(#[\SensitiveParameter] string $plaintext): string {
		try {
			return $this->crypto->encrypt($plaintext);
		} catch (\Throwable) {
			throw new \RuntimeException('Unable to protect external signing state');
		}
	}

	private function unprotect(#[\SensitiveParameter] string $ciphertext): string {
		try {
			return $this->crypto->decrypt($ciphertext);
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Protected external signing state is invalid');
		}
	}

	/** @param array<string, mixed> $row @return array<string, int|string> */
	private function metadata(array $row): array {
		return [
			'id' => (string)$row['public_id'],
			'actorId' => (string)$row['actor_id'],
			'signRequestId' => (int)$row['sign_request_id'],
			'integrationId' => (string)$row['integration_id'],
			'integrationRevision' => (int)$row['integration_revision'],
			'credentialId' => (string)$row['credential_id'],
			'certificateSha256' => (string)$row['certificate_sha256'],
			'documentRevision' => (string)$row['document_revision'],
			'documentSha256' => (string)$row['document_sha256'],
			'status' => (string)$row['status'],
			'revision' => (int)$row['revision'],
			'expiresAt' => (string)$row['expires_at'],
		];
	}

	private function assertFeatureEnabled(): void {
		if (!$this->features->isEnabled()) {
			throw new \DomainException('External signing is not enabled');
		}
	}

	private function audit(string $id, string $actorId, string $event): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::AUDIT_TABLE)->values([
			'session_id' => $qb->createNamedParameter($id),
			'actor_id' => $qb->createNamedParameter($actorId),
			'event' => $qb->createNamedParameter($event),
			'created_at' => $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE),
		])->executeStatement();
	}

	private function now(): \DateTime {
		return new \DateTime('now', new \DateTimeZone('UTC'));
	}
}
