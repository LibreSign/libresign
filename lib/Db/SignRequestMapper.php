<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Helper\Pagination;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;

/**
 * @package OCA\Libresign\DB
 * @template-extends CachedQBMapper<SignRequest>
 */
class SignRequestMapper extends CachedQBMapper {
	use TTransactional;

	public function __construct(
		IDBConnection $db,
		protected IL10N $l10n,
		protected FileMapper $fileMapper,
		private IURLGenerator $urlGenerator,
		ICacheFactory $cacheFactory,
	) {
		parent::__construct($db, $cacheFactory, 'libresign_sign_request');
	}

	#[\Override]
	public function update(Entity $entity): SignRequest {
		$entityId = $entity->getId();
		if ($entityId !== null) {
			$cached = $this->cacheGet('id:' . $entityId);
			if ($cached instanceof SignRequest) {
				$uuid = $cached->getUuid();
				if ($uuid !== '') {
					$this->cacheRemove('uuid:' . $uuid);
				}
			}
		}
		/** @var SignRequest */
		return parent::update($entity);
	}

	#[\Override]
	protected function cacheEntity(Entity $entity): void {
		parent::cacheEntity($entity);
		if ($entity instanceof SignRequest) {
			$uuid = $entity->getUuid();
			if ($uuid !== '') {
				$this->cacheSet('uuid:' . $uuid, $entity->getId());
			}
		}
	}

	/**
	 * @return bool true when is the first notification
	 */
	public function incrementNotificationCounter(SignRequest $signRequest, string $method): bool {
		return $this->atomic(function () use ($signRequest, $method): bool {
			// Bypass entity caches: mail, activity and in-app notification
			// listeners share this JSON log. Lock the latest DB row so two
			// writers cannot replace each other's entries.
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequest->getId(), IQueryBuilder::PARAM_INT)));
			if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
				$qb->forUpdate();
			}
			/** @var SignRequest $fromDatabase */
			$fromDatabase = $this->findEntity($qb);
			$metadata = $fromDatabase->getMetadata() ?? [];
			// First in THIS channel, not first across unrelated channels.
			// The shared legacy history and its reminder dates are preserved.
			$isFirstNotification = true;
			foreach ($metadata['notify'] ?? [] as $notification) {
				if (($notification['method'] ?? null) === $method) {
					$isFirstNotification = false;
					break;
				}
			}

			$entry = ['method' => $method, 'date' => time()];
			if ($fromDatabase->getDescription() !== null && $fromDatabase->getDescription() !== '') {
				$entry['description'] = $fromDatabase->getDescription();
			}
			$metadata['notify'][] = $entry;
			$fromDatabase->setMetadata($metadata);
			$this->update($fromDatabase);
			return $isFirstNotification;
		}, $this->db);
	}

	/**
	 * Read-modify-write of the metadata JSON under a row lock, bypassing the
	 * entity caches, so concurrent writers cannot replace each other's keys.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $mutator
	 */
	public function mutateMetadata(SignRequest $signRequest, callable $mutator): SignRequest {
		return $this->atomic(function () use ($signRequest, $mutator): SignRequest {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequest->getId(), IQueryBuilder::PARAM_INT)));
			if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
				$qb->forUpdate();
			}
			/** @var SignRequest $fromDatabase */
			$fromDatabase = $this->findEntity($qb);
			$fromDatabase->setMetadata($mutator($fromDatabase->getMetadata() ?? []));
			return $this->update($fromDatabase);
		}, $this->db);
	}

	/**
	 * Delete only while the signing evidence is still absent in the database.
	 *
	 * An earlier read is not sufficient: a concurrent signer may have completed
	 * the request after the service checked its status.
	 */
	public function deleteIfUnsigned(SignRequest $signRequest): bool {
		$id = $signRequest->getId();
		if ($id === null) {
			throw new \InvalidArgumentException('Sign request must be persisted before removal');
		}

		$qb = $this->db->getQueryBuilder();
		$deleted = $qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(SignRequestStatus::SIGNED->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('signed'))
			->andWhere($qb->expr()->isNull('signed_hash'))
			->executeStatement();

		if ($deleted === 1) {
			$this->invalidateCachedEntity($signRequest);
			if ($signRequest->getUuid() !== '') {
				$this->cacheRemove('uuid:' . $signRequest->getUuid());
			}
		}

		return $deleted === 1;
	}

	/**
	 * Get sign request by UUID
	 *
	 * @throws DoesNotExistException
	 */
	public function getByUuid(string $uuid): SignRequest {
		if ($uuid !== '') {
			$cachedId = $this->cacheGet('uuid:' . $uuid);
			if (is_int($cachedId) || (is_string($cachedId) && ctype_digit($cachedId))) {
				return $this->getById((int)$cachedId);
			}
		}
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('uuid', $qb->createNamedParameter($uuid))
			);
		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getByUuidUncached(string $uuid): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('uuid', $qb->createNamedParameter($uuid))
			);

		/** @var SignRequest */
		return $this->findEntity($qb);
	}

	public function getByEmailAndFileId(string $email, int $fileId): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('email', $qb->createNamedParameter($email))
			)
			->andWhere(
				$qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT))
			);
		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	public function getByIdentifyMethodAndFileId(IIdentifyMethod $identifyMethod, int $fileId): SignRequest {
		$qb = $this->db->getQueryBuilder();
		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_identify_method', 'im', 'sr.id = im.sign_request_id')
			->where($qb->expr()->eq('im.identifier_key', $qb->createNamedParameter($identifyMethod->getEntity()->getIdentifierKey())))
			->andWhere($qb->expr()->eq('im.identifier_value', $qb->createNamedParameter($identifyMethod->getEntity()->getIdentifierValue())))
			->andWhere($qb->expr()->eq('sr.file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	/**
	 * Read and lock every signing request for a file until the current database
	 * transaction ends. Do not use cached entities for integrity decisions.
	 *
	 * @return list<SignRequest>
	 */
	public function getByFileIdForUpdate(int $fileId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', \SortDirection::Ascending);
		// SQLite serializes writers and does not support SELECT FOR UPDATE.
		if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
			$qb->forUpdate();
		}

		/** @var list<SignRequest> */
		return $this->findEntities($qb);
	}

	/** Lock the parent request before checking and inserting its active identification documents. */
	public function lockForIdDocUpload(int $signRequestId): void {
		$qb = $this->db->getQueryBuilder();
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$qb->update($this->getTableName())
				->set('id', 'id')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
			$this->getByIdUncached($signRequestId);
			return;
		}
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		$this->findEntity($qb);
	}

	/**
	 * Get all signers by fileId
	 *
	 * @return SignRequest[]
	 */
	public function getByFileId(int $fileId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT))
			);
		/** @var SignRequest[] $signers */
		$signers = $this->findEntities($qb);
		foreach ($signers as $signRequest) {
			$this->cacheEntity($signRequest);
		}
		return $signers;
	}

	/**
	 * @throws DoesNotExistException
	 */
	/** Read the persisted receipt, bypassing the per-request/distributed entity cache. */
	public function getByIdUncached(int $signRequestId): SignRequest {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)));
		/** @var SignRequest */
		return $this->findEntity($qb);
	}

	public function getById(int $signRequestId): SignRequest {
		$cached = $this->cacheGet('id:' . $signRequestId);
		if ($cached instanceof SignRequest) {
			return $cached;
		}
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT))
			);

		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	/**
	 * Get sign requests of child files from an envelope for the same signer
	 *
	 * @return SignRequest[]
	 */
	public function getByEnvelopeChildrenAndIdentifyMethod(int $parentFileId, int $signRequestId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from('libresign_file', 'f')
			->innerJoin('f', $this->getTableName(), 'sr', $qb->expr()->eq('sr.file_id', 'f.id'))
			->innerJoin('sr', 'libresign_identify_method', 'im', $qb->expr()->eq('im.sign_request_id', 'sr.id'))
			->innerJoin('im', 'libresign_identify_method', 'im2',
				$qb->expr()->andX(
					$qb->expr()->eq('im2.sign_request_id', $qb->createNamedParameter($signRequestId, IQueryBuilder::PARAM_INT)),
					$qb->expr()->eq('im2.identifier_key', 'im.identifier_key'),
					$qb->expr()->eq('im2.identifier_value', 'im.identifier_value')
				)
			)
			->where(
				$qb->expr()->eq('f.parent_file_id', $qb->createNamedParameter($parentFileId, IQueryBuilder::PARAM_INT))
			);

		/** @var SignRequest[] $signRequests */
		$signRequests = $this->findEntities($qb);
		foreach ($signRequests as $signRequest) {
			$this->cacheEntity($signRequest);
		}
		return $signRequests;
	}

	/**
	 * Resolve only the envelope children with the same full identification as
	 * the selected parent signer. A shared email alone does not identify the
	 * same participant when their account or other factors differ.
	 *
	 * @return list<SignRequest>
	 */
	public function getEnvelopeChildrenForRemoval(int $parentFileId, int $signRequestId): array {
		$candidates = $this->getByEnvelopeChildrenAndIdentifyMethod($parentFileId, $signRequestId);
		if ($candidates === []) {
			return [];
		}

		$ids = array_merge([$signRequestId], array_map(
			static fn (SignRequest $signer): int => $signer->getId(),
			$candidates,
		));
		$qb = $this->db->getQueryBuilder();
		$qb->select('sign_request_id', 'identifier_key', 'identifier_value')
			->from('libresign_identify_method')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		$identities = [];
		$result = $qb->executeQuery();
		try {
			while ($method = $result->fetchAssociative()) {
				$id = (int)$method['sign_request_id'];
				$factor = $method['identifier_key'] . chr(0) . $method['identifier_value'];
				$identities[$id][$factor] = true;
			}
		} finally {
			$result->closeCursor();
		}

		$parentIdentity = $identities[$signRequestId] ?? [];
		if ($parentIdentity === []) {
			return [];
		}

		return array_values(array_filter($candidates,
			static function (SignRequest $child) use ($parentIdentity, $identities): bool {
				$childIdentity = $identities[$child->getId()] ?? [];
				return count($parentIdentity) === count($childIdentity)
					&& array_diff_key($parentIdentity, $childIdentity) === [];
			},
		));
	}

	/**
	 * @return \Generator<IdentifyMethod>
	 */
	public function findRemindersCandidates(): \Generator {
		$qb = $this->db->getQueryBuilder();
		$qb->select(
			'sr.id AS sr_id',
			'sr.file_id AS sr_file_id',
			'sr.uuid AS sr_uuid',
			'sr.display_name AS sr_display_name',
			'sr.description AS sr_description',
			'sr.metadata AS sr_metadata',
			'sr.signed_hash AS sr_signed_hash',
			'sr.created_at AS sr_created_at',
			'sr.signed AS sr_signed',

			'im.id AS im_id',
			'im.mandatory AS im_mandatory',
			'im.code AS im_code',
			'im.identifier_key AS im_identifier_key',
			'im.identifier_value AS im_identifier_value',
			'im.attempts AS im_attempts',
			'im.identified_at_date AS im_identified_at_date',
			'im.last_attempt_date AS im_last_attempt_date',
			'im.sign_request_id AS im_sign_request_id',
			'im.metadata AS im_metadata',
		)
			->from('libresign_sign_request', 'sr')
			->join('sr', 'libresign_identify_method', 'im', 'sr.id = im.sign_request_id')
			->join('sr', 'libresign_file', 'f', 'sr.file_id = f.id')
			->where($qb->expr()->isNull('sr.signed'))
			// Only people who can sign now: not observers, people who rejected,
			// or signers whose signing order has not been reached yet.
			->andWhere($qb->expr()->eq('sr.status', $qb->createNamedParameter(SignRequestStatus::ABLE_TO_SIGN->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('im.identifier_value', $qb->createNamedParameter('deleted_users')))
			->andWhere($qb->expr()->in('f.status', $qb->createNamedParameter([
				FileStatus::ABLE_TO_SIGN->value,
				FileStatus::PARTIAL_SIGNED->value
			], IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('sr.id', \SortDirection::Ascending);

		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetchAssociative()) {
				/** @var array<string, mixed> $row */
				$signRequest = new SignRequest();
				$identifyMethod = new IdentifyMethod();
				foreach ($row as $key => $value) {
					$prop = $identifyMethod->columnToProperty(substr($key, 3));
					if (str_starts_with($key, 'sr_')) {
						$signRequest->{'set' . lcfirst($prop)}($value);
					} else {
						$identifyMethod->{'set' . lcfirst($prop)}($value);
					}
				}
				$signRequest->resetUpdatedFields();
				$identifyMethod->resetUpdatedFields();
				$this->cacheEntity($signRequest);
				yield $identifyMethod;
			}
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Get all signers by multiple fileId
	 * Includes signers from both the files themselves and their children files (for envelopes)
	 *
	 * @return SignRequest[]
	 */
	public function getByMultipleFileId(array $fileId) {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_file', 'f', $qb->expr()->eq('sr.file_id', 'f.id'))
			->where(
				$qb->expr()->orX(
					$qb->expr()->in('f.id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT_ARRAY)),
					$qb->expr()->in('f.parent_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT_ARRAY))
				)
			)
			->orderBy('sr.id', \SortDirection::Ascending);

		/** @var SignRequest[] $signers */
		$signers = $this->findEntities($qb);
		foreach ($signers as $signRequest) {
			$this->cacheEntity($signRequest);
		}
		return $signers;
	}

	/**
	 * Get all signers by fileId
	 *
	 * @return SignRequest[]
	 */
	public function getByNodeId(int $nodeId) {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_file', 'f', 'sr.file_id = f.id')
			->where(
				$qb->expr()->eq('f.node_id', $qb->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT))
			);

		/** @var SignRequest[] $signers */
		$signers = $this->findEntities($qb);
		foreach ($signers as $signRequest) {
			$this->cacheEntity($signRequest);
		}
		return $signers;
	}

	/**
	 * Get all signers by File Uuid
	 *
	 * @return SignRequest[]
	 */
	public function getByFileUuid(string $uuid) {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_file', 'f', 'sr.file_id = f.id')
			->where(
				$qb->expr()->eq('f.uuid', $qb->createNamedParameter($uuid))
			);

		/** @var SignRequest[] $signers */
		$signers = $this->findEntities($qb);
		foreach ($signers as $signRequest) {
			$this->cacheEntity($signRequest);
		}
		return $signers;
	}

	public function getBySignerUuidAndUserId(string $uuid): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->where(
				$qb->expr()->eq('sr.uuid', $qb->createNamedParameter($uuid))
			);

		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	public function getByFileIdAndUserId(int $file_id): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_file', 'f', 'sr.file_id = f.id')
			->where(
				$qb->expr()->eq('f.node_id', $qb->createNamedParameter($file_id, IQueryBuilder::PARAM_INT))
			);

		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	public function getByFileIdAndEmail(int $file_id, string $email): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->join('sr', 'libresign_file', 'f', 'sr.file_id = f.id')
			->where(
				$qb->expr()->eq('f.node_id', $qb->createNamedParameter($file_id, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->eq('sr.email', $qb->createNamedParameter($email))
			);

		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	public function getByFileIdAndSignRequestId(int $fileId, int $signRequestId): SignRequest {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sr.*')
			->from($this->getTableName(), 'sr')
			->where(
				$qb->expr()->eq('sr.file_id', $qb->createNamedParameter($fileId))
			)
			->andWhere(
				$qb->expr()->eq('sr.id', $qb->createNamedParameter($signRequestId))
			);

		/** @var SignRequest $signRequest */
		$signRequest = $this->findEntity($qb);
		$this->cacheEntity($signRequest);
		return $signRequest;
	}

	/**
	 * @return array{data: list<File>, pagination: Pagination}
	 */
	public function getFilesAssociatedFilesWithMe(
		IUser $user,
		array $filter,
		?int $page = null,
		?int $length = null,
		?array $sort = [],
	): array {
		$filter['email'] = $user->getEMailAddress();
		$filter['length'] = $length;
		$filter['page'] = $page;
		$pagination = $this->getFilesAssociatedFilesWithMeStmt($user->getUID(), $filter, $sort);
		$pagination->setMaxPerPage($length);
		$pagination->setCurrentPage($page);
		$currentPageResults = $pagination->getCurrentPageResults();

		$data = [];
		foreach ($currentPageResults as $row) {
			$file = new File();
			$data[] = $file->fromRow($row);
		}
		return [
			'data' => $data,
			'pagination' => $pagination,
		];
	}

	public function getFilesToSearchProvider(IUser $user, string $fileName, int $limit, int $offset): array {
		$filter = [
			'fileName' => $fileName,
		];

		$sort = [
			'sortBy' => 'created_at',
			'sortDirection' => 'desc',
		];

		$qb = $this->getFilesAssociatedFilesWithMeQueryBuilder($user->getUID(), $filter, false, $sort);
		$qb->setFirstResult($offset);
		$qb->setMaxResults($limit);

		$result = $qb->executeQuery();
		$files = [];

		while ($row = $result->fetchAssociative()) {
			try {
				$file = File::fromRow($row);

				$files[] = $file;
			} catch (\Exception) {
				continue;
			}
		}

		$result->closeCursor();

		return $files;
	}

	/**
	 * @param array<SignRequest> $signRequests
	 * @return FileElement[][]
	 */
	public function getVisibleElementsFromSigners(array $signRequests): array {
		$signRequestIds = array_map(fn (SignRequest $signRequest): int => $signRequest->getId(), $signRequests);
		if ($signRequestIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();

		$qb->select('fe.*')
			->from('libresign_file_element', 'fe')
			->where(
				$qb->expr()->in('fe.sign_request_id', $qb->createParameter('signRequestIds'))
			);

		$return = [];
		foreach (array_chunk($signRequestIds, 1000) as $signRequestIdsChunk) {
			$qb->setParameter('signRequestIds', $signRequestIdsChunk, IQueryBuilder::PARAM_INT_ARRAY);
			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetchAssociative()) {
				$return[$row['sign_request_id']][] = (new FileElement())->fromRow($row);
			}
		}
		return $return;
	}

	/**
	 * @param array<SignRequest> $signRequests
	 * @return array<array-key, array<array-key, \OCP\AppFramework\Db\Entity&\OCA\Libresign\Db\IdentifyMethod>>
	 */
	public function getIdentifyMethodsFromSigners(array $signRequests): array {
		$signRequestIds = array_map(fn (SignRequest $signRequest): int => $signRequest->getId(), $signRequests);
		if ($signRequestIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('im.*')
			->from('libresign_identify_method', 'im')
			->where(
				$qb->expr()->in('im.sign_request_id', $qb->createParameter('signRequestIds'))
			)
			->orderBy('im.mandatory', \SortDirection::Descending)
			->addOrderBy('im.identified_at_date', \SortDirection::Ascending);

		$return = [];
		foreach (array_chunk($signRequestIds, 1000) as $signRequestIdsChunk) {
			$qb->setParameter('signRequestIds', $signRequestIdsChunk, IQueryBuilder::PARAM_INT_ARRAY);
			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetchAssociative()) {
				$identifyMethod = new IdentifyMethod();
				$return[$row['sign_request_id']][$row['identifier_key']] = $identifyMethod->fromRow($row);
			}
		}
		return $return;
	}

	public function getMyLibresignFile(string $userId, ?array $filter = []): File {
		$qb = $this->getFilesAssociatedFilesWithMeQueryBuilder(
			userId: $userId,
			filter: $filter,
		);
		$cursor = $qb->executeQuery();
		$row = $cursor->fetchAssociative();
		if (!$row) {
			throw new DoesNotExistException('LibreSign file not found');
		}

		$file = new File();
		return $file->fromRow($row);
	}

	private function getFilesAssociatedFilesWithMeQueryBuilder(
		string $userId,
		array $filter = [],
		bool $count = false,
		array $sort = [],
	): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->from('libresign_file', 'f')
			->leftJoin('f', 'libresign_sign_request', 'sr', 'sr.file_id = f.id')
			->leftJoin('f', 'libresign_identify_method', 'im', $qb->expr()->eq('sr.id', 'im.sign_request_id'))
			->leftJoin('f', 'libresign_id_docs', 'id', 'id.file_id = f.id');
		if ($count) {
			// The joins above multiply rows per document (one per signer
			// and identify method), so count distinct documents, not rows.
			$qb->select($qb->createFunction('COUNT(DISTINCT f.id)'))
				->setFirstResult(0)
				->setMaxResults(null);
		} else {
			$qb->select(
				'f.id',
				'f.node_id',
				'f.signed_node_id',
				'f.user_id',
				'f.uuid',
				'f.name',
				'f.status',
				'f.metadata',
				'f.created_at',
				'f.signature_flow',
				'f.docmdp_level',
				'f.node_type',
				'f.parent_file_id'
			)
				->groupBy(
					'f.id',
					'f.node_id',
					'f.signed_node_id',
					'f.user_id',
					'f.uuid',
					'f.name',
					'f.status',
					'f.created_at',
					'f.signature_flow',
					'f.docmdp_level',
					'f.node_type',
					'f.parent_file_id'
				);
			// metadata is a json column, the right way is to use f.metadata::text
			// when the database is PostgreSQL. The problem is that the command
			// addGroupBy add quotes over all text send as argument. With
			// PostgreSQL json columns don't have problem if not added to group by.
			if ($qb->getConnection()->getDatabaseProvider() !== IDBConnection::PLATFORM_POSTGRES) {
				$qb->addGroupBy('f.metadata');
			}
			if (isset($filter['length']) && isset($filter['page'])) {
				$qb->setFirstResult($filter['length'] * ($filter['page'] - 1));
				$qb->setMaxResults($filter['length']);
			}
		}

		$or = [
			$qb->expr()->eq('f.user_id', $qb->createNamedParameter($userId)),
			$qb->expr()->andX(
				$qb->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_ACCOUNT)),
				$qb->expr()->eq('im.identifier_value', $qb->createNamedParameter($userId)),
				$qb->expr()->neq('f.status', $qb->createNamedParameter(FileStatus::DRAFT->value)),
				$qb->expr()->neq('sr.status', $qb->createNamedParameter(SignRequestStatus::DRAFT->value)),
			)
		];
		$qb->where($qb->expr()->orX(...$or))
			->andWhere($qb->expr()->isNull('id.id'));

		if ($filter !== []) {
			if (isset($filter['email']) && filter_var($filter['email'], FILTER_VALIDATE_EMAIL)) {
				$or[] = $qb->expr()->andX(
					$qb->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_EMAIL)),
					$qb->expr()->eq('im.identifier_value', $qb->createNamedParameter($filter['email']))
				);
			}
			if (!empty($filter['signer_uuid']) && !empty($filter['parentFileId'])) {
				$qb->leftJoin('f', 'libresign_file', 'parent', $qb->expr()->eq('f.parent_file_id', 'parent.id'));
				$qb->innerJoin('parent', 'libresign_sign_request', 'psr', $qb->expr()->eq('psr.file_id', 'parent.id'))
					->andWhere($qb->expr()->eq('psr.uuid', $qb->createNamedParameter($filter['signer_uuid'])));
			} elseif (!empty($filter['signer_uuid'])) {
				$qb->andWhere(
					$qb->expr()->eq('sr.uuid', $qb->createNamedParameter($filter['signer_uuid']))
				);
			}
			if (!empty($filter['nodeIds'])) {
				$qb->andWhere(
					$qb->expr()->orX(
						$qb->expr()->in('f.node_id', $qb->createNamedParameter($filter['nodeIds'], IQueryBuilder::PARAM_INT_ARRAY)),
						$qb->expr()->in('f.signed_node_id', $qb->createNamedParameter($filter['nodeIds'], IQueryBuilder::PARAM_INT_ARRAY))
					)
				);
			}
			if (!empty($filter['fileIds'])) {
				$qb->andWhere(
					$qb->expr()->in('f.id', $qb->createNamedParameter($filter['fileIds'], IQueryBuilder::PARAM_INT_ARRAY))
				);
			}
			if (!empty($filter['status'])) {
				$qb->andWhere(
					$qb->expr()->in('f.status', $qb->createNamedParameter($filter['status'], IQueryBuilder::PARAM_INT_ARRAY))
				);
			}
			if (!empty($filter['start'])) {
				$start = (new \DateTime('@' . $filter['start'], new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
				$qb->andWhere(
					$qb->expr()->gte('f.created_at', $qb->createNamedParameter($start, IQueryBuilder::PARAM_STR))
				);
			}
			if (!empty($filter['end'])) {
				$end = (new \DateTime('@' . $filter['end'], new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
				$qb->andWhere(
					$qb->expr()->lte('f.created_at', $qb->createNamedParameter($end, IQueryBuilder::PARAM_STR))
				);
			}
			if (!empty($filter['fileName'])) {
				$qb->andWhere(
					$qb->expr()->like('f.name', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($filter['fileName']) . '%'))
				);
			}
			if (!empty($filter['parentFileId'])) {
				$qb->andWhere(
					$qb->expr()->eq('f.parent_file_id', $qb->createNamedParameter($filter['parentFileId'], IQueryBuilder::PARAM_INT))
				);
			} else {
				$qb->andWhere($qb->expr()->isNull('f.parent_file_id'));
			}
		}

		if (!empty($sort['sortBy']) && !empty($sort['sortDirection'])) {
			$direction = $sort['sortDirection'] == 'asc' ? 'asc' : 'desc';
			$withTieBreaker = true;
			switch ($sort['sortBy']) {
				case 'name':
					$qb->orderBy(
						$qb->func()->lower('f.' . $sort['sortBy']),
						$direction
					);
					break;
				case 'status':
				case 'created_at':
					$qb->orderBy(
						'f.' . $sort['sortBy'],
						$direction
					);
					break;
				case 'signers':
					if ($count) {
						$withTieBreaker = false;
					} else {
						$qb->addOrderBy($qb->createFunction('COUNT(DISTINCT sr.id)'), $direction);
					}
					break;
				default:
					// Unsupported sort field: no primary ordering to tie-break.
					$withTieBreaker = false;
					break;
			}
			if ($withTieBreaker) {
				// Documents can share the same sort value, so use the unique
				// document id as a secondary criterion to keep the order (and
				// therefore offset-based pagination) deterministic.
				$qb->addOrderBy('f.id', $direction);
			}
		}

		return $qb;
	}

	private function getFilesAssociatedFilesWithMeStmt(
		string $userId,
		?array $filter = [],
		?array $sort = [],
	): Pagination {
		$qb = $this->getFilesAssociatedFilesWithMeQueryBuilder($userId, $filter, false, $sort);

		$countQb = $this->getFilesAssociatedFilesWithMeQueryBuilder(
			userId: $userId,
			filter: $filter,
			count: true,
		);
		return new Pagination($qb, $this->urlGenerator, $countQb);
	}

	public function getTextOfSignerStatus(int $status): string {
		return SignRequestStatus::from($status)->getLabel($this->l10n);
	}
}
