<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;

/** Finds the signatures that are waiting for an account, and for nobody before it. */
class PendingSignatureFinder {
	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
	) {
	}

	/**
	 * Newest documents first.
	 *
	 * @return list<PendingSignature>
	 */
	public function findForUser(IUser $user, int $limit): array {
		if ($limit < 1) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')
			->selectAlias('sr.uuid', 'sign_request_uuid')
			->from('libresign_sign_request', 'sr')
			->innerJoin('sr', 'libresign_file', 'f', $qb->expr()->eq('f.id', 'sr.file_id'))
			->leftJoin('f', 'libresign_id_docs', 'id', $qb->expr()->eq('id.file_id', 'f.id'))
			->where($qb->expr()->isNull('id.id'))
			->andWhere($qb->expr()->isNull('f.parent_file_id'))
			->andWhere($qb->expr()->in('f.status', $qb->createNamedParameter(
				[FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value],
				IQueryBuilder::PARAM_INT_ARRAY,
			)))
			->andWhere($qb->expr()->isNull('sr.signed'))
			->andWhere($qb->expr()->eq('sr.status', $qb->createNamedParameter(SignRequestStatus::ABLE_TO_SIGN->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('sr.participant_role', $qb->createNamedParameter(ParticipantRole::SIGNER->value)))
			->andWhere($this->isRequestedTo($qb, $user))
			->andWhere($qb->expr()->orX(
				$qb->expr()->neq('f.signature_flow', $qb->createNamedParameter(SignatureFlow::NUMERIC_ORDERED_NUMERIC, IQueryBuilder::PARAM_INT)),
				$this->hasNoEarlierSignerWaiting($qb),
			))
			->orderBy('f.created_at', 'DESC')
			->addOrderBy('f.id', 'DESC')
			->addOrderBy('sr.id', 'ASC')
			->setMaxResults($limit);

		$result = $qb->executeQuery();
		$pending = [];
		while ($row = $result->fetch()) {
			$uuid = (string)$row['sign_request_uuid'];
			unset($row['sign_request_uuid']);
			$pending[] = new PendingSignature(File::fromRow($row), $uuid);
		}
		$result->closeCursor();
		return $pending;
	}

	private function isRequestedTo(IQueryBuilder $qb, IUser $user): string {
		$identities = [$this->isIdentifiedBy($qb, IdentifyMethodService::IDENTIFY_ACCOUNT, $user->getUID())];
		$email = $user->getEMailAddress();
		if ($email !== null && $email !== '') {
			$identities[] = $this->isIdentifiedBy($qb, IdentifyMethodService::IDENTIFY_EMAIL, $email);
			if ($this->isAccountOfEmail($user, $email)) {
				$identities[] = $qb->expr()->andX(
					$qb->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_ACCOUNT)),
					$qb->expr()->eq($qb->func()->lower('im.identifier_value'), $qb->createNamedParameter(strtolower($email))),
				);
			}
		}
		$method = $this->db->getQueryBuilder();
		$method->select('im.id')
			->from('libresign_identify_method', 'im')
			->where($method->expr()->eq('im.sign_request_id', 'sr.id'))
			->andWhere($method->expr()->orX(...$identities));
		return 'EXISTS (' . $method->getSQL() . ')';
	}

	/** The account method also accepts an email, when it points to a single account. A user ID comes first. */
	private function isAccountOfEmail(IUser $user, string $email): bool {
		$accountById = $this->userManager->get($email);
		$accounts = $accountById instanceof IUser ? [$accountById] : $this->userManager->getByEmail($email);
		return count($accounts) === 1 && $accounts[0]->getUID() === $user->getUID();
	}

	private function isIdentifiedBy(IQueryBuilder $qb, string $key, string $value): mixed {
		return $qb->expr()->andX(
			$qb->expr()->eq('im.identifier_key', $qb->createNamedParameter($key)),
			$qb->expr()->eq('im.identifier_value', $qb->createNamedParameter($value)),
		);
	}

	/** A rejected signer will never sign, so it does not block the next ones. */
	private function hasNoEarlierSignerWaiting(IQueryBuilder $qb): string {
		$earlier = $this->db->getQueryBuilder();
		$earlier->select('earlier.id')
			->from('libresign_sign_request', 'earlier')
			->where($earlier->expr()->eq('earlier.file_id', 'sr.file_id'))
			->andWhere($earlier->expr()->lt('earlier.signing_order', 'sr.signing_order'))
			->andWhere($earlier->expr()->eq('earlier.participant_role', $qb->createNamedParameter(ParticipantRole::SIGNER->value)))
			->andWhere($earlier->expr()->notIn('earlier.status', $qb->createNamedParameter(
				[SignRequestStatus::SIGNED->value, SignRequestStatus::REJECTED->value],
				IQueryBuilder::PARAM_INT_ARRAY,
			)));
		return 'NOT EXISTS (' . $earlier->getSQL() . ')';
	}
}
