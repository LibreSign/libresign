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
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;

/** Finds the signatures that are waiting for an account, and for nobody before it. */
class PendingSignatureFinder {
	public function __construct(
		private IDBConnection $db,
		private AccountResolver $accountResolver,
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
			->orderBy('f.created_at', \SortDirection::Descending)
			->addOrderBy('f.id', \SortDirection::Descending)
			->addOrderBy('sr.id', \SortDirection::Ascending)
			->setMaxResults($limit);

		$result = $qb->executeQuery();
		$pending = [];
		while ($row = $result->fetchAssociative()) {
			$uuid = (string)$row['sign_request_uuid'];
			unset($row['sign_request_uuid']);
			$pending[] = new PendingSignature(File::fromRow($row), $uuid);
		}
		$result->closeCursor();
		return $pending;
	}

	private function isRequestedTo(IQueryBuilder $qb, IUser $user): string {
		$method = $this->db->getQueryBuilder();
		$identities = [$method->expr()->andX(
			$method->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_ACCOUNT)),
			$method->expr()->in('im.identifier_value', $qb->createNamedParameter($this->getAccountIdentifiers($user), IQueryBuilder::PARAM_STR_ARRAY)),
		)];
		$email = $user->getEMailAddress();
		if ($email !== null && $email !== '') {
			$identities[] = $method->expr()->andX(
				$method->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_EMAIL)),
				$method->expr()->eq('im.identifier_value', $qb->createNamedParameter($email)),
			);
		}
		$method->select('im.id')
			->from('libresign_identify_method', 'im')
			->where($method->expr()->eq('im.sign_request_id', 'sr.id'))
			->andWhere($method->expr()->orX(...$identities));
		return 'EXISTS (' . $method->getSQL() . ')';
	}

	/**
	 * The account method also accepts an email, in any case. Who it belongs to is
	 * decided as in the signing page, for each spelling in use.
	 *
	 * @return non-empty-list<string>
	 */
	private function getAccountIdentifiers(IUser $user): array {
		$identifiers = [$user->getUID()];
		$emails = array_filter([$user->getEMailAddress(), $user->getSystemEMailAddress()]);
		if ($emails === []) {
			return $identifiers;
		}
		$qb = $this->db->getQueryBuilder();
		$result = $qb->selectDistinct('identifier_value')
			->from('libresign_identify_method')
			->where($qb->expr()->eq('identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_ACCOUNT)))
			->andWhere($qb->expr()->in($qb->func()->lower('identifier_value'), $qb->createNamedParameter(array_map(mb_strtolower(...), $emails), IQueryBuilder::PARAM_STR_ARRAY)))
			->executeQuery();
		while ($row = $result->fetchAssociative()) {
			$spelling = (string)$row['identifier_value'];
			if ($this->accountResolver->resolve($spelling, $user)?->getUID() === $user->getUID()) {
				$identifiers[] = $spelling;
			}
		}
		$result->closeCursor();
		return $identifiers;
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
