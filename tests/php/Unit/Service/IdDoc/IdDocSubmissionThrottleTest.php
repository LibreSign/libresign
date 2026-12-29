<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionThrottle;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class IdDocSubmissionThrottleTest extends TestCase {
	public function testReturnsFalseWithoutQueryingDatabaseWhenExternalSignRequestIsUnpersisted(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('getQueryBuilder');
		$clock = $this->createStub(ITimeFactory::class);
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$unpersisted = new SignRequest();
		$this->assertFalse($throttle->shouldSuppress($unpersisted, null));

		$nonPositive = new SignRequest();
		$nonPositive->setId(0);
		$this->assertFalse($throttle->shouldSuppress($nonPositive, ''));
	}

	public function testCA03SuppressesWhenAcceptedSubmissionExistsInUtcWindowForAccountSigner(): void {
		$captured = [];
		$lastDeliveryRow = ['id' => 50, 'file_id' => 300, 'updated_at' => '2026-11-11 12:15:00'];
		$db = $this->mockDatabaseWithResults([$lastDeliveryRow, false, false, false], $captured);
		$clock = $this->clockAt('2026-11-11 09:30:00', 'America/Sao_Paulo');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(99);

		$this->assertTrue($throttle->shouldSuppress($request, 'maria'));
		$this->assertCount(4, $captured);
		$firstQuery = $captured[0];
		$this->assertSame(['libresign_notification_delivery', 'd'], $firstQuery['from']);
		$this->assertSame([['d', 'libresign_identify_method', 'im']], $firstQuery['joins']);
		$this->assertSame([['d.updated_at', 'DESC'], ['d.id', 'DESC']], $firstQuery['orders']);
		$this->assertContains([IdDocEvent::Submitted->value, IQueryBuilder::PARAM_STR], $firstQuery['params']);
		$this->assertContains([NotificationDeliveryState::ACCEPTED->value, IQueryBuilder::PARAM_STR], $firstQuery['params']);
		$this->assertContains([IdentifyMethodService::IDENTIFY_ACCOUNT, IQueryBuilder::PARAM_STR], $firstQuery['params']);
		$this->assertContains(['maria', IQueryBuilder::PARAM_STR], $firstQuery['params']);
		$this->assertContains(['2026-11-11 11:30:00 UTC', IQueryBuilder::PARAM_DATETIME_MUTABLE], $firstQuery['params']);
	}

	public function testCA05ScopesExternalSignerQueryBySignRequestIdWithoutAccountJoin(): void {
		$captured = [];
		$lastDeliveryRow = ['id' => 50, 'file_id' => 300, 'updated_at' => '2026-11-11 12:15:00'];
		$db = $this->mockDatabaseWithResults([$lastDeliveryRow, false, false, false], $captured);
		$clock = $this->clockAt('2026-11-11 12:30:00', 'UTC');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(42);

		$this->assertTrue($throttle->shouldSuppress($request, null));
		$firstQuery = $captured[0];
		$this->assertSame([], $firstQuery['joins']);
		$this->assertContains([42, IQueryBuilder::PARAM_INT], $firstQuery['params']);
	}

	public function testCA06DoesNotSuppressWhenNoAcceptedSubmissionExistsInWindow(): void {
		$captured = [];
		$db = $this->mockDatabaseWithResults([false], $captured);
		$clock = $this->clockAt('2026-11-11 12:30:00', 'UTC');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(42);

		$this->assertFalse($throttle->shouldSuppress($request, null));
		$this->assertCount(1, $captured);
	}

	public function testCA04DoesNotSuppressWhenReviewNotificationWasCreatedAfterLastDeliveryId(): void {
		$captured = [];
		$lastDeliveryRow = ['id' => 50, 'file_id' => 300, 'updated_at' => '2026-11-11 12:15:00'];
		$db = $this->mockDatabaseWithResults([$lastDeliveryRow, ['id' => 77]], $captured);
		$clock = $this->clockAt('2026-11-11 12:30:00', 'UTC');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(99);

		$this->assertFalse($throttle->shouldSuppress($request, 'maria'));
		$this->assertCount(2, $captured);
		$reviewDeliveryQuery = $captured[1];
		$this->assertSame(['libresign_notification_delivery', 'd'], $reviewDeliveryQuery['from']);
		$this->assertSame([['d', 'libresign_identify_method', 'im']], $reviewDeliveryQuery['joins']);
		$this->assertContains([['id_doc_rejected', IdDocEvent::Approved->value], IQueryBuilder::PARAM_STR_ARRAY], $reviewDeliveryQuery['params']);
		$this->assertContains(['2026-11-11 12:15:00 UTC', IQueryBuilder::PARAM_DATETIME_MUTABLE], $reviewDeliveryQuery['params']);
		$this->assertContains([50, IQueryBuilder::PARAM_INT], $reviewDeliveryQuery['params']);
		$this->assertContains(['maria', IQueryBuilder::PARAM_STR], $reviewDeliveryQuery['params']);
	}

	public function testCA04DoesNotSuppressWhenRejectedDocumentExistsInIdDocsDisambiguatingSameSecondByFileId(): void {
		$captured = [];
		$lastDeliveryRow = ['id' => 50, 'file_id' => 300, 'updated_at' => '2026-11-11 12:15:00'];
		$db = $this->mockDatabaseWithResults([$lastDeliveryRow, false, ['id' => 15]], $captured);
		$clock = $this->clockAt('2026-11-11 12:30:00', 'UTC');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(99);

		$this->assertFalse($throttle->shouldSuppress($request, 'maria'));
		$this->assertCount(3, $captured);
		$rejectedQuery = $captured[2];
		$this->assertSame(['libresign_id_docs', 'id'], $rejectedQuery['from']);
		$this->assertContains(['2026-11-11 12:15:00 UTC', IQueryBuilder::PARAM_DATETIME_MUTABLE], $rejectedQuery['params']);
		$this->assertContains([300, IQueryBuilder::PARAM_INT], $rejectedQuery['params']);
		$this->assertContains(['maria', IQueryBuilder::PARAM_STR], $rejectedQuery['params']);
	}

	public function testCA04DoesNotSuppressWhenApprovedDocumentExistsInIdDocsDisambiguatingSameSecondByFileId(): void {
		$captured = [];
		$lastDeliveryRow = ['id' => 50, 'file_id' => 300, 'updated_at' => '2026-11-11 12:15:00'];
		$db = $this->mockDatabaseWithResults([$lastDeliveryRow, false, false, ['id' => 18]], $captured);
		$clock = $this->clockAt('2026-11-11 12:30:00', 'UTC');
		$throttle = new IdDocSubmissionThrottle($db, $clock);

		$request = new SignRequest();
		$request->setId(42);

		$this->assertFalse($throttle->shouldSuppress($request, null));
		$this->assertCount(4, $captured);
		$approvedQuery = $captured[3];
		$this->assertSame(['libresign_id_docs', 'id'], $approvedQuery['from']);
		$this->assertSame([
			['id', 'libresign_file', 'f'],
			['id', 'libresign_sign_request', 'sr'],
		], $approvedQuery['joins']);
		$this->assertContains([FileStatus::SIGNED->value, IQueryBuilder::PARAM_INT], $approvedQuery['params']);
		$this->assertContains(['2026-11-11 12:15:00 UTC', IQueryBuilder::PARAM_DATETIME_MUTABLE], $approvedQuery['params']);
		$this->assertContains([300, IQueryBuilder::PARAM_INT], $approvedQuery['params']);
		$this->assertContains([42, IQueryBuilder::PARAM_INT], $approvedQuery['params']);
	}

	private function clockAt(string $time, string $timezone): ITimeFactory {
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getDateTime')->willReturn(new \DateTime($time, new \DateTimeZone($timezone)));
		return $clock;
	}

	/**
	 * @param list<array<string, int|string>|false> $queryResults
	 * @param list<array{from: array{string, ?string}, joins: list<array{string, string, string}>, orders: list<array{string, ?string}>, params: list<array{mixed, int|string}>}> $captured
	 */
	private function mockDatabaseWithResults(array $queryResults, array &$captured): IDBConnection {
		$builders = [];
		foreach ($queryResults as $index => $returnValue) {
			$captured[$index] = ['from' => ['', null], 'joins' => [], 'orders' => [], 'params' => []];
			$builders[] = $this->buildQueryBuilderMock($returnValue, $captured[$index]);
		}

		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(count($builders)))
			->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls(...$builders);
		return $db;
	}

	/**
	 * @param array<string, int|string>|false $queryResult
	 * @param array{from: array{string, ?string}, joins: list<array{string, string, string}>, orders: list<array{string, ?string}>, params: list<array{mixed, int|string}>} $record
	 */
	private function buildQueryBuilderMock(array|false $queryResult, array &$record): IQueryBuilder {
		$result = $this->createMock(IResult::class);
		$result->expects($this->once())->method('fetchAssociative')->willReturn($queryResult);
		$result->expects($this->once())->method('closeCursor');

		$composite = $this->createStub(ICompositeExpression::class);
		$expr = $this->createStub(IExpressionBuilder::class);
		foreach (['eq', 'gt', 'gte', 'in', 'isNull', 'isNotNull'] as $op) {
			$expr->method($op)->willReturn($op);
		}
		$expr->method('orX')->willReturn($composite);
		$expr->method('andX')->willReturn($composite);

		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'where', 'andWhere', 'setMaxResults'] as $fluent) {
			$qb->method($fluent)->willReturnSelf();
		}
		$orderRecorder = static function (string $sort, ?string $order = null) use ($qb, &$record): IQueryBuilder {
			$record['orders'][] = [$sort, $order];
			return $qb;
		};
		$qb->method('orderBy')->willReturnCallback($orderRecorder);
		$qb->method('addOrderBy')->willReturnCallback($orderRecorder);
		$qb->method('from')->willReturnCallback(static function (string $table, ?string $alias = null) use ($qb, &$record): IQueryBuilder {
			$record['from'] = [$table, $alias];
			return $qb;
		});
		$joinRecorder = static function (string $fromAlias, string $join, string $alias) use ($qb, &$record): IQueryBuilder {
			$record['joins'][] = [$fromAlias, $join, $alias];
			return $qb;
		};
		$qb->method('innerJoin')->willReturnCallback($joinRecorder);
		$qb->method('join')->willReturnCallback($joinRecorder);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(
			static function (mixed $value, int|string $type = IQueryBuilder::PARAM_STR) use (&$record): string {
				if ($value instanceof \DateTimeInterface) {
					$value = $value->format('Y-m-d H:i:s e');
				}
				$record['params'][] = [$value, $type];
				return ':param';
			}
		);
		$qb->expects($this->once())->method('executeQuery')->willReturn($result);
		return $qb;
	}
}
