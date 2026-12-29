<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Exception\ExternalIntegrationConflictException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Exception\ExternalSigningStorageLimitException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ICrypto;

final class SessionStore {
	use TTransactional;
	private const string TABLE = 'libresign_ext_sign_session';
	private const string PRIVATE_TABLE = 'libresign_ext_sign_private';
	private const string AUDIT_TABLE = 'libresign_ext_sign_audit';
	private const string ATTEMPT_TABLE = 'libresign_ext_sign_attempt';
	private const string ARTIFACT_REMOVED = 'publication_artifact_removed';
	private const string ARTIFACT_KEPT = 'publication_artifact_kept';
	public const int MAX_LIFETIME_SECONDS = 3600;
	private const int STATEMENT_OVERHEAD_BYTES = 1024;
	private const array METADATA_COLUMNS = [
		'id', 'public_id', 'attempt_key', 'signer_slot', 'actor_id', 'sign_request_id', 'active_request_id',
		'signing_profile', 'integration_id', 'integration_revision', 'credential_id', 'certificate_sha256',
		'document_revision', 'document_sha256', 'payload_version', 'status', 'revision', 'expires_at',
		'created_at', 'updated_at', 'publication_artifact',
	];

	public function __construct(
		private IDBConnection $db,
		private ICrypto $crypto,
		private ExperimentalFeaturesService $features,
		private ExternalIntegrationStore $integrations,
		private DatabasePacketLimit $packetLimit,
	) {
	}

	/**
	 * @param array<string, string> $connection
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
		string $visibleSignature = '',
		array $connection = [],
		string $footer = '',
	): array {
		$this->assertFeatureEnabled();
		if ($attemptId === '' || strlen($attemptId) > 128 || $signRequestId < 1 || $actorId === '' || strlen($actorId) > 255
			|| $credentialId === '' || strlen($credentialId) > 255
			|| $documentRevision === '' || strlen($documentRevision) > 128
			|| !in_array($profile, ['pdf-basic', 'pades-baseline-b'], true)
			|| $expiresAt->getTimestamp() <= time()
			|| $expiresAt->getTimestamp() > time() + self::MAX_LIFETIME_SECONDS) {
			throw new \InvalidArgumentException('Invalid external signing session context');
		}
		$documentHash = hash('sha256', $pdfBytes);
		if ($footer === '' && !hash_equals($documentHash, $prepared->preparationInputSha256)) {
			throw new \DomainException('Prepared payload does not match authoritative document');
		}
		$certificateHash = $this->certificateFingerprint($certificatePem);
		$encrypted = $this->protect(PreparedStateCodec::encode($prepared, $certificatePem, $visibleSignature, $connection, $footer));
		$this->assertFitsDatabasePacket(strlen($encrypted) + strlen($actorId) + strlen($credentialId) + strlen($documentRevision));
		$id = bin2hex(random_bytes(16));
		$attemptKey = hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId . ':' . $attemptId);
		$slot = self::signerSlot($signRequestId, $actorId);
		$now = $this->now();
		try {
			$this->atomic(function () use ($integration, $id, $attemptKey, $slot, $actorId, $signRequestId, $credentialId, $certificateHash, $documentRevision, $documentHash, $encrypted, $expiresAt, $now, $profile): void {
				$this->lockIntegration($integration->id, $integration->revision);
				$this->assertIntegration($integration->id, $integration->revision);
				$this->releaseInactiveSlot($slot, $actorId, $attemptKey);
				$this->releaseInactiveRequestHolder($signRequestId, $actorId);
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
					'payload_version' => $qb->createNamedParameter(PreparedStateCodec::FORMAT, IQueryBuilder::PARAM_INT),
					'prepared_enc' => $qb->createNamedParameter($encrypted),
					'status' => $qb->createNamedParameter(SessionState::PREPARING->value),
					'revision' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
					'expires_at' => $qb->createNamedParameter(\DateTime::createFromImmutable($expiresAt->setTimezone(new \DateTimeZone('UTC'))), IQueryBuilder::PARAM_DATETIME_MUTABLE),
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
		} catch (\OCP\DB\Exception $exception) {
			if ($exception->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $exception;
			}
			$existing = $this->findBySlot($slot, $actorId);
			if ($existing !== null) {
				if (!hash_equals((string)$existing['attempt_key'], $attemptKey)) {
					throw new \DomainException('Another signing attempt already occupies this SignRequest', 0, $exception);
				}
				if ($existing['integration_id'] !== $integration->id || (int)$existing['integration_revision'] !== $integration->revision
					|| $existing['credential_id'] !== $credentialId || $existing['signing_profile'] !== $profile) {
					throw new \DomainException('Idempotent signing attempt context changed', 0, $exception);
				}
				$this->assertContext($existing, $documentRevision, $pdfBytes, $certificatePem);
				return $this->metadata($existing);
			}
			if ($this->findBySignRequestId($signRequestId) !== null) {
				throw new \DomainException('Another signing actor already occupies this SignRequest', 0, $exception);
			}
			$qb = $this->db->getQueryBuilder();
			if ($qb->select('id')->from(self::TABLE)
				->where($qb->expr()->eq('attempt_key', $qb->createNamedParameter($attemptKey)))
				->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
				->executeQuery()->fetchOne() !== false) {
				throw new \DomainException('Inactive signing attempt requires a new attempt identifier', 0, $exception);
			}
			throw $exception;
		}
		return $this->get($id, $actorId);
	}

	private function assertFitsDatabasePacket(int $valueBytes): void {
		$limit = $this->packetLimit->bytes();
		$required = $valueBytes + self::STATEMENT_OVERHEAD_BYTES;
		if ($limit !== null && $required > $limit) {
			throw new ExternalSigningStorageLimitException($required, $limit);
		}
	}

	/** @param array<string, mixed> $row */
	private function isInactiveUnsubmitted(array $row): bool {
		if (!in_array($row['status'], ['preparing', 'interaction_required', 'authorization_pending', 'ready_to_sign', 'expired', 'rejected', 'failed'], true)) {
			return false;
		}
		if (!in_array($row['status'], ['expired', 'rejected', 'failed'], true)
			&& $this->expiryTimestamp($row) > time()) {
			$integration = $this->integrations->find((string)$row['integration_id']);
			if ($integration instanceof ExternalIntegrationRecord && $integration->enabled
				&& $integration->revision === (int)$row['integration_revision']) {
				return false;
			}
		}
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
		$this->releaseInactive($row, $actorId);
	}

	private function releaseInactiveRequestHolder(int $signRequestId, string $actorId): void {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select(...self::METADATA_COLUMNS)->from(self::TABLE)
			->where($qb->expr()->eq('active_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->executeQuery()->fetchAssociative();
		if ($row === false || $row['actor_id'] === $actorId || !$this->isInactiveUnsubmitted($row)) {
			return;
		}
		$this->releaseInactive($row, $actorId);
	}

	/** @param array<string, mixed> $row */
	private function releaseInactive(array $row, string $releasingActorId): void {
		$closedState = in_array($row['status'], ['expired', 'rejected', 'failed'], true) ? null : SessionState::EXPIRED;
		$this->assertRevisionAndBump($row, (int)$row['revision'], (string)$row['actor_id'], $closedState);
		$id = (string)$row['public_id'];
		$this->releaseUnusedPreparation($id);
		$this->audit($id, $releasingActorId, 'inactive_slot_released');
	}

	private function releaseUnusedPreparation(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('active_request_id', $qb->createNamedParameter(null))
			->set('signer_slot', $qb->createNamedParameter(hash('sha256', 'released:' . $id)))
			->set('prepared_enc', $qb->createNamedParameter(''))
			->set('signature_enc', $qb->createNamedParameter(null))
			->set('timestamp_enc', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::PRIVATE_TABLE)->set('secrets_enc', $qb->createNamedParameter(''))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeStatement();
	}

	/** @return array{items:list<array{id:string,signRequestId:int,integrationId:string,revision:int,status:string}>,nextCursor:?int} */
	public function listForOperator(?string $integrationId, int $after): array {
		if ($after < 0 || ($integrationId !== null && preg_match('/^[a-f0-9]{32}$/D', $integrationId) !== 1)) {
			throw new \InvalidArgumentException('Invalid integration ID or pagination cursor');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.id', 's.public_id', 's.sign_request_id', 's.integration_id', 's.revision', 's.status')
			->from(self::TABLE, 's')
			->leftJoin('s', self::ATTEMPT_TABLE, 'a', $qb->expr()->eq('a.session_id', 's.public_id'))
			->where($qb->expr()->gt('s.id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->in('s.status', $qb->createNamedParameter(
					['signing_pending', 'uncertain', 'signature_received', 'completing'], IQueryBuilder::PARAM_STR_ARRAY,
				)),
				$qb->expr()->andX(
					$qb->expr()->eq('s.status', $qb->createNamedParameter(SessionState::FAILED->value)),
					$qb->expr()->isNotNull('s.active_request_id'),
					$qb->expr()->isNotNull('a.id'),
				),
			))
			->orderBy('s.id', 'ASC')->setMaxResults(101);
		if ($integrationId !== null) {
			$qb->andWhere($qb->expr()->eq('s.integration_id', $qb->createNamedParameter($integrationId)));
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

	/** @return array{id:string,signRequestId:int,integrationId:string,revision:int,status:string,operationId:?string,attemptStatus:?string,artifact:PublicationArtifact|SignedFileUpdate|null,artifactRemoved:bool,artifactKept:bool} */
	public function inspectForOperator(string $id): array {
		$row = $this->loadForOperator($id);
		$qb = $this->db->getQueryBuilder();
		$attempt = $qb->select('operation_id', 'status')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchAssociative();
		return [
			'id' => $id,
			'signRequestId' => (int)$row['sign_request_id'],
			'integrationId' => (string)$row['integration_id'],
			'revision' => (int)$row['revision'],
			'status' => (string)$row['status'],
			'operationId' => $attempt === false ? null : (string)$attempt['operation_id'],
			'attemptStatus' => $attempt === false ? null : (string)$attempt['status'],
			'artifact' => $this->storedArtifact($row),
			'artifactRemoved' => $this->artifactEventRecorded($id, self::ARTIFACT_REMOVED),
			'artifactKept' => $this->artifactEventRecorded($id, self::ARTIFACT_KEPT),
		];
	}

	public function publicationArtifact(string $id, string $actorId): PublicationArtifact|SignedFileUpdate|null {
		return $this->storedArtifact($this->load($id, $actorId));
	}

	/** @return array<string, int|string> */
	public function recordPublicationArtifact(string $id, string $actorId, int $expectedRevision, PublicationArtifact|SignedFileUpdate $artifact): array {
		$this->assertFeatureEnabled();
		$row = $this->load($id, $actorId);
		if ($row['status'] !== SessionState::COMPLETING->value || $this->storedArtifact($row) !== null) {
			throw new ExternalSigningRevisionConflictException('Publication artifact already recorded or publication not reserved');
		}
		$this->atomic(function () use ($row, $id, $actorId, $expectedRevision, $artifact): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId);
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::TABLE)
				->set('publication_artifact', $qb->createNamedParameter(json_encode($artifact, JSON_THROW_ON_ERROR)))
				->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
				->andWhere($qb->expr()->isNull('publication_artifact'))
				->executeStatement();
			$this->audit($id, $actorId, 'publication_artifact_recorded');
		}, $this->db);
		return $this->get($id, $actorId);
	}

	public function recordArtifactRemoval(string $id): void {
		$this->recordArtifactOutcome($id, self::ARTIFACT_REMOVED);
	}

	public function recordArtifactKept(string $id): void {
		$this->recordArtifactOutcome($id, self::ARTIFACT_KEPT);
	}

	private function recordArtifactOutcome(string $id, string $event): void {
		$row = $this->loadForOperator($id);
		if ($this->storedArtifact($row) === null) {
			throw new \DomainException('No publication artifact was recorded');
		}
		$this->audit($id, 'system', $event);
	}

	/** @return array<string, int|string> */
	public function failReceivedSignature(string $id, string $actorId, int $expectedRevision): array {
		return $this->cas($this->receivedSignature($id, $actorId), $actorId, $expectedRevision, SessionState::FAILED);
	}

	/** @return array<string, int|string> */
	public function failReceivedSignatureAndReleaseSigner(string $id, string $actorId, int $expectedRevision, bool $timestampUnsupported = false): array {
		$row = $this->receivedSignature($id, $actorId);
		$this->atomic(function () use ($row, $id, $actorId, $expectedRevision, $timestampUnsupported): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, SessionState::FAILED);
			$this->releaseUnusedPreparation($id);
			$this->audit($id, $actorId, SessionState::FAILED->value);
			$this->audit($id, $actorId, $timestampUnsupported ? 'released_timestamp_unsupported' : 'released_after_source_change');
		}, $this->db);
		return $this->get($id, $actorId);
	}

	/** @return array<string, mixed> */
	private function receivedSignature(string $id, string $actorId): array {
		$row = $this->load($id, $actorId);
		if ($row['status'] !== SessionState::SIGNATURE_RECEIVED->value) {
			throw new \DomainException('Only a received signature can fail');
		}
		return $row;
	}

	/** @return array<string, int|string> */
	public function failPublication(string $id, string $actorId, int $expectedRevision): array {
		$row = $this->load($id, $actorId);
		if ($row['status'] !== SessionState::COMPLETING->value) {
			throw new \DomainException('Only a reserved publication can fail');
		}
		return $this->cas($row, $actorId, $expectedRevision, SessionState::FAILED);
	}

	/** @param array<string, mixed> $row */
	private function storedArtifact(array $row): PublicationArtifact|SignedFileUpdate|null {
		$stored = $row['publication_artifact'] ?? null;
		if (!is_string($stored) || $stored === '') {
			return null;
		}
		$data = json_decode($stored, true, 4, JSON_THROW_ON_ERROR);
		if (is_array($data) && array_key_exists('nodeId', $data)) {
			return SignedFileUpdate::fromArray($data);
		}
		return PublicationArtifact::decode($stored);
	}

	public function abandonForOperator(string $id, int $expectedRevision): void {
		$row = $this->loadForOperator($id);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		if (!in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)) {
			throw new \DomainException('Only an unresolved submitted signing session can be abandoned');
		}
		if ($this->expiryTimestamp($row) > time()) {
			throw new \DomainException('A submitted session must reach its expiry before operator abandonment');
		}
		$this->atomic(function () use ($row, $id, $expectedRevision): void {
			$this->assertRevisionAndBump($row, $expectedRevision, (string)$row['actor_id'], SessionState::FAILED);
			$this->clearProtectedState($id);
			$this->audit($id, 'system:occ', 'operator_abandoned');
		}, $this->db);
	}

	public function releaseForOperator(string $id, int $expectedRevision): void {
		$row = $this->loadForOperator($id);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
		}
		$this->releaseClosedSubmission($row, $id, 'system:occ', 'operator_released');
	}

	public function releaseAfterSourceChange(string $id, string $actorId): void {
		$row = $this->load($id, $actorId);
		if ($this->storedArtifact($row) !== null && !$this->artifactEventRecorded($id, self::ARTIFACT_REMOVED)) {
			return;
		}
		$this->releaseClosedSubmission($row, $id, $actorId, 'released_after_source_change');
	}

	/** @param array<string, mixed> $row */
	private function releaseClosedSubmission(array $row, string $id, string $auditActor, string $event): void {
		if ($row['status'] !== SessionState::FAILED->value || $row['active_request_id'] === null
			|| $this->attemptOperationId($id) === null) {
			throw new \DomainException('Only a closed submission that still holds its signer can be released');
		}
		if ($this->storedArtifact($row) !== null
			&& !$this->artifactEventRecorded($id, self::ARTIFACT_REMOVED)
			&& !$this->artifactEventRecorded($id, self::ARTIFACT_KEPT)) {
			throw new \DomainException('Remove the unpublished signed PDF before releasing the signer');
		}
		$this->atomic(function () use ($row, $id, $auditActor, $event): void {
			$this->assertRevisionAndBump($row, (int)$row['revision'], (string)$row['actor_id']);
			$this->releaseUnusedPreparation($id);
			$this->audit($id, $auditActor, $event);
		}, $this->db);
	}

	/** @return list<array{position:int,id:string,actorId:string}> */
	public function expiredPreparations(int $limit, int $after = 0): array {
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('s.id', 's.public_id', 's.actor_id')->from(self::TABLE, 's')
			->leftJoin('s', self::ATTEMPT_TABLE, 'a', $qb->expr()->eq('a.session_id', 's.public_id'))
			->where($qb->expr()->gt('s.id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('s.active_request_id'))
			->andWhere($qb->expr()->isNull('a.id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->in('s.status', $qb->createNamedParameter(['expired', 'rejected', 'failed'], IQueryBuilder::PARAM_STR_ARRAY)),
				$qb->expr()->andX(
					$qb->expr()->in('s.status', $qb->createNamedParameter(
						['preparing', 'interaction_required', 'authorization_pending', 'ready_to_sign'], IQueryBuilder::PARAM_STR_ARRAY,
					)),
					$qb->expr()->lt('s.expires_at', $qb->createNamedParameter($this->now(), IQueryBuilder::PARAM_DATETIME_MUTABLE)),
				),
			))
			->orderBy('s.id', 'ASC')->setMaxResults($limit)
			->executeQuery()->fetchAllAssociative();
		return array_map(static fn (array $row): array => [
			'position' => (int)$row['id'],
			'id' => (string)$row['public_id'],
			'actorId' => (string)$row['actor_id'],
		], $rows);
	}

	public function closeExpiredPreparation(string $id, string $actorId): void {
		$this->atomic(function () use ($id, $actorId): void {
			$this->lockSessionRow($id, $actorId);
			$row = $this->load($id, $actorId);
			if ($row['active_request_id'] !== null && $this->isInactiveUnsubmitted($row)) {
				$this->releaseInactive($row, 'system');
			}
		}, $this->db);
	}

	/** @return list<array{position:int,id:string,status:string,revision:int,expired:bool}> */
	public function sessionsOfDeletedSignRequests(int $limit, int $after = 0): array {
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('s.id', 's.public_id', 's.status', 's.revision', 's.expires_at')
			->from(self::TABLE, 's')
			->leftJoin('s', 'libresign_sign_request', 'r', $qb->expr()->eq('r.id', 's.sign_request_id'))
			->where($qb->expr()->isNull('r.id'))
			->andWhere($qb->expr()->gt('s.id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->orderBy('s.id', 'ASC')->setMaxResults($limit)
			->executeQuery()->fetchAllAssociative();
		return array_map(fn (array $row): array => [
			'position' => (int)$row['id'],
			'id' => (string)$row['public_id'],
			'status' => (string)$row['status'],
			'revision' => (int)$row['revision'],
			'expired' => $this->expiryTimestamp($row) <= time(),
		], $rows);
	}

	public function purge(string $id): void {
		$this->atomic(function () use ($id): void {
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::TABLE)
				->set('revision', $qb->createFunction('revision'))
				->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
				->executeStatement();
			$row = $this->loadForOperator($id);
			if (in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)
				&& $this->expiryTimestamp($row) > time()) {
				throw new \DomainException('A live submission cannot be purged');
			}
			foreach ([self::PRIVATE_TABLE, self::AUDIT_TABLE, self::ATTEMPT_TABLE] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)
					->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
					->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete(self::TABLE)
				->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
				->executeStatement();
		}, $this->db);
	}

	private function attemptOperationId(string $id): ?string {
		$qb = $this->db->getQueryBuilder();
		$operation = $qb->select('operation_id')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchOne();
		return is_string($operation) ? $operation : null;
	}

	private function artifactEventRecorded(string $id, string $event): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->select('id')->from(self::AUDIT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter($event)))
			->setMaxResults(1)->executeQuery()->fetchOne() !== false;
	}

	/** @return array<string, mixed> */
	private function loadForOperator(string $id): array {
		if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select(...self::METADATA_COLUMNS)->from(self::TABLE)
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new \OutOfBoundsException('Signing session not found');
		}
		return $row;
	}

	/** @return array<string, mixed>|null */
	private function findBySignRequestId(int $signRequestId): ?array {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('id')->from(self::TABLE)
			->where($qb->expr()->eq('active_request_id',
				$qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1)->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	private static function signerSlot(int $signRequestId, string $actorId): string {
		return hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId);
	}

	/** @return array<string, mixed>|null */
	private function findBySlot(string $slot, string $actorId): ?array {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select(...self::METADATA_COLUMNS)->from(self::TABLE)
			->where($qb->expr()->eq('signer_slot', $qb->createNamedParameter($slot)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
			->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}

	/** @return array<string, int|string> */
	public function get(string $id, string $actorId): array {
		$row = $this->load($id, $actorId);
		return $this->metadata($row);
	}

	/** @return array<string, int|string>|null */
	public function findForSignRequest(int $signRequestId, string $actorId): ?array {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		$row = $this->findBySlot(self::signerSlot($signRequestId, $actorId), $actorId);
		return $row === null || $this->isInactiveUnsubmitted($row) ? null : $this->metadata($row);
	}

	public function holdsSignRequest(int $signRequestId): bool {
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select(...self::METADATA_COLUMNS)->from(self::TABLE)
			->where($qb->expr()->eq('active_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->executeQuery()->fetchAssociative();
		return $row !== false
			&& SessionState::from((string)$row['status'])->holdsTheSigner()
			&& !$this->isInactiveUnsubmitted($row);
	}

	/** @return array<string, int|string>|null */
	public function findForStatus(int $signRequestId, string $actorId, string $sessionId, string $attemptId): ?array {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		if (($sessionId !== '' && preg_match('/^[a-f0-9]{32}$/D', $sessionId) !== 1)
			|| strlen($attemptId) > 128 || ($sessionId === '') === ($attemptId === '')) {
			throw new \InvalidArgumentException('Invalid signing status reference');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select(...self::METADATA_COLUMNS)->from(self::TABLE)
			->where($qb->expr()->eq('sign_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)));
		if ($sessionId !== '') {
			$qb->andWhere($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)));
		} else {
			$attemptKey = hash('sha256', $signRequestId . ':' . strlen($actorId) . ':' . $actorId . ':' . $attemptId);
			$qb->andWhere($qb->expr()->eq('attempt_key', $qb->createNamedParameter($attemptKey)));
		}
		$row = $qb->executeQuery()->fetchAssociative();
		return $row === false ? null : $this->metadata($row);
	}

	/** @return array<string, int|string> */
	public function reconcileStatus(string $id, int $signRequestId, string $actorId): array {
		$this->getForSignRequest($id, $signRequestId, $actorId);
		$this->atomic(function () use ($id, $actorId): void {
			$this->lockSessionRow($id, $actorId);
			$row = $this->load($id, $actorId);
			if ($row['active_request_id'] !== null && $this->isInactiveUnsubmitted($row)) {
				$this->releaseInactive($row, $actorId);
			}
		}, $this->db);
		return $this->get($id, $actorId);
	}

	/** @return array<string, int|string> */
	public function discardOutdatedPreparation(string $id, int $signRequestId, string $actorId, string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes, bool $preparationChanged = false): array {
		$this->getForSignRequest($id, $signRequestId, $actorId);
		$this->atomic(function () use ($id, $actorId, $documentRevision, $currentPdfBytes, $preparationChanged): void {
			$this->lockSessionRow($id, $actorId);
			$row = $this->load($id, $actorId);
			if (!in_array($row['status'], ['preparing', 'interaction_required', 'authorization_pending', 'ready_to_sign'], true)) {
				throw new ExternalSigningRevisionConflictException('Signing session was already submitted or closed');
			}
			if (!$preparationChanged && $row['document_revision'] === $documentRevision
				&& hash_equals((string)$row['document_sha256'], hash('sha256', $currentPdfBytes))) {
				throw new \DomainException('Signing preparation still matches the document');
			}
			$this->releaseInactive($row, $actorId);
		}, $this->db);
		return $this->get($id, $actorId);
	}

	/** @return array<string, int|string> */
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

	public function resume(
		string $id,
		string $actorId,
		string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem,
	): PreparedExternalOperation {
		$this->assertFeatureEnabled();
		$row = $this->loadWithProtected($id, $actorId, 'prepared_enc');
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if (in_array($row['status'], [
			SessionState::SIGNING_PENDING->value,
			SessionState::UNCERTAIN->value,
			SessionState::SIGNATURE_RECEIVED->value,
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

	public function preparedForCompletion(
		string $id, string $actorId, string $documentRevision,
		#[\SensitiveParameter] string $currentPdfBytes, string $expectedCertificatePem,
	): PreparedExternalOperation {
		$this->assertFeatureEnabled();
		$row = $this->loadWithProtected($id, $actorId, 'prepared_enc');
		$this->assertContext($row, $documentRevision, $currentPdfBytes, $expectedCertificatePem);
		if (!in_array($row['status'], [SessionState::SIGNATURE_RECEIVED->value, SessionState::COMPLETING->value], true)) {
			throw new \DomainException('Completion preparation unavailable');
		}
		return $this->restorePrepared((string)$row['prepared_enc']);
	}

	/** @return array<string, int|string> */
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
		if (in_array($previous, [SessionState::SIGNING_PENDING, SessionState::UNCERTAIN, SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING], true)
			&& in_array($next, [SessionState::FAILED, SessionState::REJECTED], true)) {
			throw new \DomainException('Submitted operation requires explicit reconciliation');
		}
		if (in_array($next, [SessionState::SIGNING_PENDING, SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING, SessionState::COMPLETED], true)) {
			throw new \DomainException('Use the protected signing result or completion API');
		}
		return $this->cas($row, $actorId, $expectedRevision, $next);
	}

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
			$this->lockIntegration((string)$row['integration_id'], (int)$row['integration_revision']);
			$this->assertIntegration((string)$row['integration_id'], (int)$row['integration_revision']);
			$this->lockSessionRow($id, $actorId);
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
		return new SubmissionReservation($id, $actorId, $expectedRevision + 1, $operationId);
	}

	/** @return array<string, int|string> */
	public function reservePublication(
		string $id, string $actorId, int $expectedRevision,
		string $documentRevision, #[\SensitiveParameter] string $currentPdfBytes,
		string $expectedCertificatePem, #[\SensitiveParameter] ?string $documentTimestamp = null,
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
		$encryptedTimestamp = $documentTimestamp === null ? null : $this->encryptTimestamp($documentTimestamp);
		return $this->cas($row, $actorId, $expectedRevision, SessionState::COMPLETING, $encryptedTimestamp);
	}

	private function encryptTimestamp(#[\SensitiveParameter] string $documentTimestamp): string {
		$compressed = gzcompress($documentTimestamp, 9);
		if ($documentTimestamp === '' || $compressed === false) {
			throw new \InvalidArgumentException('Invalid document timestamp');
		}
		$encrypted = $this->protect(base64_encode($compressed));
		$this->assertFitsDatabasePacket(strlen($encrypted));
		return $encrypted;
	}

	public function documentTimestamp(string $id, string $actorId): ?string {
		$this->assertFeatureEnabled();
		$encrypted = (string)$this->loadWithProtected($id, $actorId, 'timestamp_enc')['timestamp_enc'];
		if ($encrypted === '') {
			return null;
		}
		$documentTimestamp = @gzuncompress((string)base64_decode($this->unprotect($encrypted), true));
		if (!is_string($documentTimestamp) || $documentTimestamp === '') {
			throw new \UnexpectedValueException('Malformed stored document timestamp');
		}
		return $documentTimestamp;
	}

	public function recordReservedSignature(SubmissionReservation $reservation, #[\SensitiveParameter] string $signature): void {
		$encrypted = $this->encryptSignature($signature);
		$this->atomic(function () use ($reservation, $encrypted, $signature): void {
			$this->lockSessionRow($reservation->sessionId, $reservation->actorId);
			$row = $this->load($reservation->sessionId, $reservation->actorId);
			$state = SessionState::from((string)$row['status']);
			$revision = (int)$row['revision'];
			if ($state === SessionState::COMPLETED && $revision > $reservation->revision) {
				if (!hash_equals((string)$this->receivedOperationId($reservation->sessionId), $reservation->operationId)) {
					throw new ExternalSigningRevisionConflictException('Stored signing result does not match the reservation');
				}
				return;
			}
			if (in_array($state, [SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING], true)
				&& $revision > $reservation->revision) {
				$operation = $this->receivedOperationId($reservation->sessionId);
				if ($operation === null || !hash_equals($operation, $reservation->operationId)
					|| !hash_equals($this->decodeStoredSignature($this->protectedColumn($reservation->sessionId, 'signature_enc')), $signature)) {
					throw new ExternalSigningRevisionConflictException('Stored signing result does not match the reservation');
				}
				return;
			}
			if ($state === SessionState::SIGNING_PENDING && $revision >= $reservation->revision) {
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

	private function receivedOperationId(string $sessionId): ?string {
		$qb = $this->db->getQueryBuilder();
		$operation = $qb->select('operation_id')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('received')))
			->executeQuery()->fetchOne();
		return is_string($operation) ? $operation : null;
	}

	public function recordReservedFailure(SubmissionReservation $reservation, SubmissionFailure $failure): void {
		$this->atomic(function () use ($reservation, $failure): void {
			$this->lockSessionRow($reservation->sessionId, $reservation->actorId);
			$row = $this->load($reservation->sessionId, $reservation->actorId);
			$revision = (int)$row['revision'];
			if ($row['status'] === SessionState::UNCERTAIN->value && $revision > $reservation->revision
				&& $this->attemptStatus($reservation) === 'uncertain') {
				return;
			}
			if ($row['status'] === SessionState::REJECTED->value && $failure === SubmissionFailure::NOT_SUBMITTED
				&& $this->attemptStatus($reservation) === SubmissionFailure::NOT_SUBMITTED->value) {
				return;
			}
			if ($row['status'] !== SessionState::SIGNING_PENDING->value || $revision < $reservation->revision) {
				throw new ExternalSigningRevisionConflictException('Signing reservation is no longer pending');
			}
			$next = $failure === SubmissionFailure::NOT_SUBMITTED ? SessionState::REJECTED : SessionState::UNCERTAIN;
			$this->assertRevisionAndBump($row, $revision, $reservation->actorId, $next);
			$this->settleReservedAttempt($reservation, 'reserved', $failure->value);
			if ($failure === SubmissionFailure::NOT_SUBMITTED) {
				$this->releaseUnusedPreparation($reservation->sessionId);
			}
			$this->audit($reservation->sessionId, $reservation->actorId, $failure->value);
		}, $this->db);
	}

	private function lockSessionRow(string $id, string $actorId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('revision', $qb->createFunction('revision'))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter($actorId)))
			->executeStatement();
	}

	private function attemptStatus(SubmissionReservation $reservation): ?string {
		$qb = $this->db->getQueryBuilder();
		$status = $qb->select('status')->from(self::ATTEMPT_TABLE)
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($reservation->sessionId)))
			->andWhere($qb->expr()->eq('operation_id', $qb->createNamedParameter($reservation->operationId)))
			->executeQuery()->fetchOne();
		return is_string($status) ? $status : null;
	}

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

	/** @return array<string, int|string> */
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

	/** @return array<string, int|string> */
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

	public function preparedVisibleSignature(string $id, int $signRequestId, string $actorId): string {
		return PreparedStateCodec::visibleSignature($this->openPreparation($id, $signRequestId, $actorId));
	}

	/** @return array<string, string> */
	public function connectionForPublication(string $id, int $signRequestId, string $actorId): array {
		$this->assertFeatureEnabled();
		$row = $this->loadWithProtected($id, $actorId, 'prepared_enc');
		if ((int)$row['sign_request_id'] !== $signRequestId || $row['status'] !== SessionState::COMPLETING->value) {
			throw new \DomainException('Publication has not been reserved');
		}
		return PreparedStateCodec::connection($this->unprotect((string)$row['prepared_enc']));
	}

	public function preparedFooter(string $id, int $signRequestId, string $actorId): string {
		return PreparedStateCodec::footer($this->openPreparation($id, $signRequestId, $actorId));
	}

	/** The stored preparation is decrypted only while it can still be submitted. */
	private function openPreparation(string $id, int $signRequestId, string $actorId): string {
		$this->assertFeatureEnabled();
		$this->validateSignerContext($signRequestId, $actorId);
		$row = $this->loadWithProtected($id, $actorId, 'prepared_enc');
		if ((int)$row['sign_request_id'] !== $signRequestId
			|| !in_array($row['status'], [SessionState::PREPARING->value, SessionState::READY_TO_SIGN->value], true)) {
			throw new \DomainException('Signing preparation is no longer available');
		}
		return $this->unprotect((string)$row['prepared_enc']);
	}

	public function certificateForCompletion(string $id, int $signRequestId, string $actorId): string {
		$this->assertFeatureEnabled();
		$row = $this->loadWithProtected($id, $actorId, 'prepared_enc');
		if ((int)$row['sign_request_id'] !== $signRequestId
			|| !in_array($row['status'], [
				SessionState::SIGNATURE_RECEIVED->value,
				SessionState::COMPLETING->value,
			], true)) {
			throw new \DomainException('No received external signature available for recovery');
		}
		$this->assertIntegration((string)$row['integration_id'], (int)$row['integration_revision'], submitted: true);
		try {
			$pem = PreparedStateCodec::pinnedCertificate($this->unprotect((string)$row['prepared_enc']));
			if (!hash_equals((string)$row['certificate_sha256'], $this->certificateFingerprint($pem))) {
				throw new \UnexpectedValueException('Stored certificate fingerprint changed');
			}
			return $pem;
		} catch (\Throwable) {
			throw new \UnexpectedValueException('Signing certificate recovery data is invalid');
		}
	}

	public function readSignature(string $id, string $actorId): string {
		$this->assertFeatureEnabled();
		$row = $this->loadWithProtected($id, $actorId, 'signature_enc');
		if (!in_array($row['status'], [
			SessionState::SIGNATURE_RECEIVED->value,
			SessionState::COMPLETING->value,
		], true)) {
			throw new \DomainException('No authenticated external signature available');
		}
		return $this->decodeStoredSignature((string)$row['signature_enc']);
	}

	private function decodeStoredSignature(string $encryptedSignature): string {
		if ($encryptedSignature === '') {
			throw new \DomainException('No authenticated external signature available');
		}
		$signature = base64_decode($this->unprotect($encryptedSignature), true);
		if (!is_string($signature) || $signature === '') {
			throw new \UnexpectedValueException('Malformed stored external signature');
		}
		return $signature;
	}

	private function protectedColumn(string $id, string $column): string {
		$qb = $this->db->getQueryBuilder();
		$value = $qb->select($column)->from(self::TABLE)
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchOne();
		return is_string($value) ? $value : '';
	}

	/**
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
			|| $this->expiryTimestamp($row) <= time()) {
			throw new \DomainException('Expired or terminal signing session cannot change');
		}
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $id, $json): void {
			$this->lockSessionRow($id, $actorId);
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, requireUnexpired: true);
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
		$row = $this->loadWithContinuation($id, $actorId);
		if (in_array($row['status'], ['completed', 'rejected', 'expired', 'failed'], true)) {
			throw new \DomainException('Terminal session continuation is unavailable');
		}
		if (!in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)
			&& $this->expiryTimestamp($row) <= time()) {
			throw new \DomainException('Expired session continuation is unavailable');
		}
		if ($row['private_session_id'] === null) {
			throw new \UnexpectedValueException('Private session record missing');
		}
		$cipher = $row['secrets_enc'];
		if ($cipher === null || $cipher === '') {
			return [];
		}
		return ContinuationCodec::decode($this->unprotect($cipher));
	}

	public function expire(string $id, string $actorId, int $expectedRevision): array {
		$row = $this->load($id, $actorId);
		if (time() < $this->expiryTimestamp($row)) {
			throw new \DomainException('Session has not expired');
		}
		$state = SessionState::from((string)$row['status']);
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
	 * @param array<string, mixed> $row
	 * @return array<string, int|string>
	 */
	private function cas(
		array $row,
		string $actorId,
		int $expectedRevision,
		SessionState $next,
		?string $encryptedTimestamp = null,
	): array {
		$this->atomic(function () use ($row, $expectedRevision, $actorId, $next, $encryptedTimestamp): void {
			$this->assertRevisionAndBump($row, $expectedRevision, $actorId, $next);
			if ($encryptedTimestamp !== null) {
				$qb = $this->db->getQueryBuilder();
				$qb->update(self::TABLE)
					->set('timestamp_enc', $qb->createNamedParameter($encryptedTimestamp))
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$row['public_id'])))
					->executeStatement();
			}
			if (in_array($next, [
				SessionState::COMPLETED,
				SessionState::REJECTED,
				SessionState::EXPIRED,
				SessionState::FAILED,
			], true)) {
				$this->clearProtectedState((string)$row['public_id']);
			}
			if ($next === SessionState::UNCERTAIN) {
				$this->updateAttempt((string)$row['public_id'], 'uncertain');
			}
			$this->audit((string)$row['public_id'], $actorId, $next->value);
		}, $this->db);
		return $this->get((string)$row['public_id'], $actorId);
	}

	private function clearProtectedState(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('prepared_enc', $qb->createNamedParameter(''))
			->set('signature_enc', $qb->createNamedParameter(null))
			->set('timestamp_enc', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::PRIVATE_TABLE)
			->set('secrets_enc', $qb->createNamedParameter(''))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->executeStatement();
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
		if ($next instanceof SessionState) {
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
		return $this->loadColumns($id, $actorId, self::METADATA_COLUMNS);
	}

	/** @return array<string, mixed> */
	private function loadWithProtected(string $id, string $actorId, string $protectedColumn): array {
		$row = $this->loadColumns($id, $actorId, [...self::METADATA_COLUMNS, $protectedColumn]);
		$row[$protectedColumn] = is_string($row[$protectedColumn]) ? $row[$protectedColumn] : '';
		return $row;
	}

	/** @return array<string, mixed> */
	private function loadWithContinuation(string $id, string $actorId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(...array_map(static fn (string $column): string => 'signing_session.' . $column, self::METADATA_COLUMNS))
			->addSelect('private_data.secrets_enc')
			->selectAlias('private_data.session_id', 'private_session_id')
			->from(self::TABLE, 'signing_session')
			->leftJoin('signing_session', self::PRIVATE_TABLE, 'private_data', $qb->expr()->eq('private_data.session_id', 'signing_session.public_id'));
		return $this->fetchSession($qb, $id, $actorId, 'signing_session.');
	}

	/**
	 * @param list<string> $columns
	 * @return array<string, mixed>
	 */
	private function loadColumns(string $id, string $actorId, array $columns): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)->from(self::TABLE);
		return $this->fetchSession($qb, $id, $actorId);
	}

	/** @return array<string, mixed> */
	private function fetchSession(IQueryBuilder $qb, string $id, string $actorId, string $columnPrefix = ''): array {
		if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || $actorId === '') {
			throw new \OutOfBoundsException('Signing session not found');
		}
		$row = $qb->where($qb->expr()->eq($columnPrefix . 'public_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq($columnPrefix . 'actor_id', $qb->createNamedParameter($actorId)))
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
			submitted: in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true));
		if ($row['document_revision'] !== $documentRevision
			|| !hash_equals((string)$row['document_sha256'], hash('sha256', $currentPdfBytes))) {
			throw new \DomainException('Source document revision has changed');
		}
		if (!hash_equals((string)$row['certificate_sha256'], $this->certificateFingerprint($expectedCertificatePem))) {
			throw new \DomainException('External signer certificate changed');
		}
		$expires = $this->expiryTimestamp($row);
		if ($expires <= time() && !in_array($row['status'], ['signing_pending', 'uncertain', 'signature_received', 'completing'], true)) {
			throw new \DomainException('External signing session expired');
		}
	}

	private function lockIntegration(string $id, int $revision): void {
		try {
			$this->integrations->lockIntegrationRow($id, $revision);
		} catch (ExternalIntegrationConflictException $exception) {
			throw new \DomainException('External signing integration has changed or was disabled', 0, $exception);
		}
	}

	private function assertIntegration(string $id, int $revision, bool $submitted = false): void {
		if ($submitted) {
			if (!$this->integrations->findRetainedReference($id) instanceof ExternalIntegrationRecord) {
				throw new \DomainException('External signing integration reference is unavailable');
			}
			return;
		}
		$stored = $this->integrations->find($id);
		if (!$stored instanceof ExternalIntegrationRecord || !$stored->enabled || $stored->revision !== $revision) {
			throw new \DomainException('External signing integration has changed or was disabled');
		}
	}

	private function certificateFingerprint(string $pem): string {
		$certificate = @openssl_x509_read($pem);
		if ($certificate === false || !openssl_x509_export($certificate, $normalized)) {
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

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, int|string>
	 */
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
			'expiresAt' => (new \DateTimeImmutable((string)$row['expires_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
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

	/** @param array<string, mixed> $row */
	private function expiryTimestamp(array $row): int {
		return (new \DateTimeImmutable((string)$row['expires_at'], new \DateTimeZone('UTC')))->getTimestamp();
	}

	private function now(): \DateTime {
		return new \DateTime('now', new \DateTimeZone('UTC'));
	}
}
