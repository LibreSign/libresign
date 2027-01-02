<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class IdDocSubmissionThrottle {
	public const COOLDOWN_SECONDS = 3600;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $clock,
	) {
	}

	public function shouldSuppress(SignRequest $signRequest, ?string $uploaderUserId): bool {
		$accountUid = ($uploaderUserId !== null && $uploaderUserId !== '') ? $uploaderUserId : null;
		$signRequestId = $signRequest->getId();
		if ($accountUid === null && ($signRequestId === null || $signRequestId <= 0)) {
			return false;
		}
		$cutoff = $this->nowUtc()->modify('-' . self::COOLDOWN_SECONDS . ' seconds');
		$lastDelivery = $this->findLastAcceptedSubmission($cutoff, $accountUid, $signRequestId);
		return $lastDelivery !== null && !$this->hasReviewDecisionSince($lastDelivery, $accountUid, $signRequestId);
	}

	private function nowUtc(): \DateTime {
		return \DateTime::createFromInterface($this->clock->getDateTime())->setTimezone(new \DateTimeZone('UTC'));
	}

	/** @return array{id: int, fileId: int, deliveredAt: \DateTime}|null */
	private function findLastAcceptedSubmission(\DateTime $cutoff, ?string $accountUid, ?int $signRequestId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('d.id', 'd.file_id', 'd.updated_at')->from('libresign_notification_delivery', 'd')
			->where($qb->expr()->eq('d.event_type', $qb->createNamedParameter(IdDocEvent::Submitted->value)))
			->andWhere($qb->expr()->eq('d.state', $qb->createNamedParameter(NotificationDeliveryState::ACCEPTED->value)))
			->andWhere($qb->expr()->gt('d.updated_at', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->orderBy('d.updated_at', \SortDirection::Descending)->addOrderBy('d.id', \SortDirection::Descending)->setMaxResults(1);
		$this->scopeDeliveryQuery($qb, $accountUid, $signRequestId);
		$row = $this->fetchFirstRow($qb);
		if ($row === null || !is_string($row['updated_at'] ?? null) || $row['updated_at'] === '') {
			return null;
		}
		return [
			'id' => (int)$row['id'],
			'fileId' => (int)$row['file_id'],
			'deliveredAt' => (new \DateTime($row['updated_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC')),
		];
	}

	/** @param array{id: int, fileId: int, deliveredAt: \DateTime} $lastDelivery */
	private function hasReviewDecisionSince(array $lastDelivery, ?string $accountUid, ?int $signRequestId): bool {
		return $this->hasReviewNotificationSince($lastDelivery, $accountUid, $signRequestId)
			|| $this->hasRejectedDocumentSince($lastDelivery, $accountUid, $signRequestId)
			|| $this->hasApprovedDocumentSince($lastDelivery, $accountUid, $signRequestId);
	}

	/** @param array{id: int, fileId: int, deliveredAt: \DateTime} $lastDelivery */
	private function hasReviewNotificationSince(array $lastDelivery, ?string $accountUid, ?int $signRequestId): bool {
		$qb = $this->db->getQueryBuilder();
		$events = ['id_doc_rejected', IdDocEvent::Approved->value];
		$qb->select('d.id')->from('libresign_notification_delivery', 'd')
			->where($qb->expr()->in('d.event_type', $qb->createNamedParameter($events, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('d.created_at', $qb->createNamedParameter($lastDelivery['deliveredAt'], IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->andWhere($qb->expr()->gt('d.id', $qb->createNamedParameter($lastDelivery['id'], IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$this->scopeDeliveryQuery($qb, $accountUid, $signRequestId);
		return $this->fetchFirstRow($qb) !== null;
	}

	/** @param array{id: int, fileId: int, deliveredAt: \DateTime} $lastDelivery */
	private function hasRejectedDocumentSince(array $lastDelivery, ?string $accountUid, ?int $signRequestId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id.id')->from('libresign_id_docs', 'id')
			->where($qb->expr()->isNotNull('id.rejected_at'))
			->andWhere($this->afterDeliveryExpr($qb, 'id.rejected_at', $lastDelivery['deliveredAt'], $lastDelivery['fileId']))
			->setMaxResults(1);
		$this->scopeIdDocsQuery($qb, $accountUid, $signRequestId);
		return $this->fetchFirstRow($qb) !== null;
	}

	/** @param array{id: int, fileId: int, deliveredAt: \DateTime} $lastDelivery */
	private function hasApprovedDocumentSince(array $lastDelivery, ?string $accountUid, ?int $signRequestId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id.id')->from('libresign_id_docs', 'id')
			->innerJoin('id', 'libresign_file', 'f', $qb->expr()->eq('f.id', 'id.file_id'))
			->innerJoin('id', 'libresign_sign_request', 'sr', $qb->expr()->eq('sr.file_id', 'id.file_id'))
			->where($qb->expr()->isNull('id.rejected_at'))
			->andWhere($qb->expr()->eq('f.status', $qb->createNamedParameter(FileStatus::SIGNED->value, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('sr.signed'))
			->andWhere($this->afterDeliveryExpr($qb, 'sr.signed', $lastDelivery['deliveredAt'], $lastDelivery['fileId']))
			->setMaxResults(1);
		$this->scopeIdDocsQuery($qb, $accountUid, $signRequestId);
		return $this->fetchFirstRow($qb) !== null;
	}

	private function afterDeliveryExpr(IQueryBuilder $qb, string $column, \DateTime $since, int $lastFileId): ICompositeExpression {
		return $qb->expr()->orX(
			$qb->expr()->gt($column, $qb->createNamedParameter($since, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
			$qb->expr()->andX(
				$qb->expr()->eq($column, $qb->createNamedParameter($since, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
				$qb->expr()->gte('id.file_id', $qb->createNamedParameter($lastFileId, IQueryBuilder::PARAM_INT)),
			),
		);
	}

	private function scopeDeliveryQuery(IQueryBuilder $qb, ?string $accountUid, ?int $signRequestId): void {
		if ($accountUid !== null) {
			$qb->innerJoin('d', 'libresign_identify_method', 'im', $qb->expr()->eq('im.sign_request_id', 'd.sign_request_id'))
				->andWhere($qb->expr()->eq('im.identifier_key', $qb->createNamedParameter(IdentifyMethodService::IDENTIFY_ACCOUNT)))
				->andWhere($qb->expr()->eq('im.identifier_value', $qb->createNamedParameter($accountUid)));
			return;
		}
		$qb->andWhere($qb->expr()->eq('d.sign_request_id', $qb->createNamedParameter((int)$signRequestId, IQueryBuilder::PARAM_INT)));
	}

	private function scopeIdDocsQuery(IQueryBuilder $qb, ?string $accountUid, ?int $signRequestId): void {
		if ($accountUid !== null) {
			$qb->andWhere($qb->expr()->eq('id.user_id', $qb->createNamedParameter($accountUid)));
			return;
		}
		$qb->andWhere($qb->expr()->eq('id.sign_request_id', $qb->createNamedParameter((int)$signRequestId, IQueryBuilder::PARAM_INT)));
	}

	/** @return array<string, mixed>|null */
	private function fetchFirstRow(IQueryBuilder $qb): ?array {
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		return is_array($row) ? $row : null;
	}
}
