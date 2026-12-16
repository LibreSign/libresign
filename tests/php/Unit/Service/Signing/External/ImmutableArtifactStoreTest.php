<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signing\External\ImmutableArtifactStore;
use OCA\Libresign\Service\Signing\External\PublicationArtifact;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\ExternalIntegrationSecrets;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImmutableArtifactStoreTest extends TestCase {
	private const SESSION = '0123456789abcdef0123456789abcdef';

	public function testExistingMatchingArtifactIsReusedWithoutOverwrite(): void {
		$folder = $this->createMock(Folder::class);
		$existing = $this->createMock(File::class);
		$existing->method('getContent')->willReturn('signed bytes');
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturn($existing);
		$folder->expects($this->never())->method('newFile');
		$source = $this->createMock(File::class);
		$source->method('getName')->willReturn('source.pdf');
		$source->method('getParent')->willReturn($folder);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->never())->method('getUser');
		$created = (new ImmutableArtifactStore($userSession, $this->createMock(ILockingProvider::class)))->ensure(
			$source, self::SESSION, 23, 42, 'signed bytes', hash('sha256', 'signed bytes'), null, static function (): void {
			},
		);
		self::assertSame($existing, $created);
	}

	public function testLongUnicodeSourceNameIsTruncatedOnACharacterBoundary(): void {
		$folder = $this->createMock(Folder::class);
		$existing = $this->createMock(File::class);
		$existing->method('getContent')->willReturn('signed bytes');
		$expected = str_repeat("\u{20ac}", 26) . '_signed_23_42_0123456789ab.pdf';
		$folder->expects($this->once())->method('nodeExists')->with($expected)->willReturn(true);
		$folder->expects($this->once())->method('get')->with($expected)->willReturn($existing);
		$source = $this->createMock(File::class);
		$source->method('getName')->willReturn(str_repeat("\u{20ac}", 27) . '.pdf');
		$source->method('getParent')->willReturn($folder);
		self::assertSame($existing, (new ImmutableArtifactStore($this->createMock(IUserSession::class), $this->createMock(ILockingProvider::class)))->ensure(
			$source, self::SESSION, 23, 42, 'signed bytes', hash('sha256', 'signed bytes'), null, static function (): void {
			},
		));
	}

	public function testExistingDifferentArtifactIsNeverOverwritten(): void {
		$folder = $this->createMock(Folder::class);
		$existing = $this->createMock(File::class);
		$bytes = 'different bytes';
		$existing->method('getContent')->willReturnCallback(static function () use (&$bytes): string {
			return $bytes;
		});
		$existing->method('putContent')->willReturnCallback(static function ($content) use (&$bytes): void {
			$bytes = $content;
		});
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturn($existing);
		$source = $this->createMock(File::class);
		$source->method('getName')->willReturn('source.pdf');
		$source->method('getParent')->willReturn($folder);
		try {
			(new ImmutableArtifactStore($this->createMock(IUserSession::class), $this->createMock(ILockingProvider::class)))->ensure(
				$source, self::SESSION, 23, 42, 'signed bytes', hash('sha256', 'signed bytes'), null, static function (): void {
				},
			);
			self::fail('Existing artifact must not be overwritten');
		} catch (\DomainException $e) {
			self::assertStringContainsString('does not match', $e->getMessage());
		}
		self::assertSame('different bytes', $bytes);
	}
	public function testRecoveryOfLegacyStagingNodeDoesNotMoveOntoAnotherFile(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(31);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$source = $this->createMock(File::class);
		$source->method('getName')->willReturn('source.pdf');
		$source->method('getParent')->willReturn($folder);
		$source->method('getOwner')->willReturn($owner);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($owner);
		$hash = hash('sha256', 'signed bytes');
		$journal = new PublicationArtifact(72, 31, 'owner', '.libresign-csc-' . str_repeat('a', 32) . '.pdf',
			'source_signed_23_42_0123456789ab.pdf', $hash);
		$staged = $this->createMock(File::class);
		$staged->method('getId')->willReturn(72);
		$staged->method('getParent')->willReturn($folder);
		$staged->method('getOwner')->willReturn($owner);
		$staged->method('getName')->willReturn($journal->stagingName);
		$staged->method('hash')->with('sha256')->willReturn($hash);
		$staged->expects($this->never())->method('move');
		$folder->method('getFirstNodeById')->with(72)->willReturn($staged);
		$folder->method('nodeExists')->willReturn(true);
		$folder->expects($this->never())->method('newFile');
		$folder->expects($this->never())->method('get');
		self::assertSame($staged, (new ImmutableArtifactStore($session, $this->createMock(ILockingProvider::class)))->ensure(
			$source, self::SESSION, 23, 42, 'signed bytes', $hash, $journal, static function (): void {
				self::fail('Recovery must not replace the journal');
			},
		));
	}

	public function testIncompleteWriteIsRemovedWithoutTouchingFinalName(): void {
		$folder = $this->createMock(Folder::class);
		$source = $this->createMock(File::class);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$source->method('getOwner')->willReturn($owner);
		$source->method('getName')->willReturn('source.pdf');
		$source->method('getParent')->willReturn($folder);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($owner);
		$stage = null;
		$partial = $this->createMock(File::class);
		$partial->expects($this->once())->method('delete');
		$folder->method('nodeExists')->willReturnCallback(static function (string $name) use (&$stage): bool {
			return $name === $stage;
		});
		$folder->method('get')->willReturnCallback(static function (string $name) use (&$stage, $partial): File {
			self::assertSame($stage, $name);
			return $partial;
		});
		$folder->method('newFile')->willReturnCallback(static function (string $name) use (&$stage): never {
			self::assertMatchesRegularExpression('/^source_signed_23_42_[a-f0-9]{32}\.pdf$/D', $name);
			$stage = $name;
			throw new \RuntimeException('Interrupted write');
		});
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock')->with(self::isType('string'), ILockingProvider::LOCK_EXCLUSIVE);
		$locking->expects($this->once())->method('releaseLock')->with(self::isType('string'), ILockingProvider::LOCK_EXCLUSIVE);
		$this->expectExceptionMessage('Interrupted write');
		(new ImmutableArtifactStore($session, $locking))->ensure(
			$source, self::SESSION, 23, 42, 'signed bytes', hash('sha256', 'signed bytes'), null, static function (): void {
			},
		);
	}

	/** @return array<string, array{string, bool}> */
	public static function journalFailures(): array {
		return [
			'initial journal read failed' => ['read', true],
			'transaction did not begin' => ['begin', true],
			'journal write rolled back' => ['audit', true],
			'journal rollback failed' => ['rollback', false],
			'commit outcome unknown' => ['commit', false],
			'read after successful commit failed' => ['read-after-commit', false],
		];
	}

	#[DataProvider('journalFailures')]
	public function testStagingCleanupDependsOnDurableJournalOutcome(string $phase, bool $shouldDelete): void {
		$failure = new \RuntimeException('Database failure: ' . $phase);
		$sessions = $this->sessionsWithJournalFailure($phase, $failure);
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(31);
		$source = $this->createMock(File::class);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$source->method('getOwner')->willReturn($owner);
		$source->method('getName')->willReturn('source.pdf');
		$source->method('getParent')->willReturn($folder);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($owner);

		$stagingName = null;
		$staged = $this->createMock(File::class);
		$staged->method('getId')->willReturn(72);
		$staged->method('getOwner')->willReturn($owner);
		$staged->method('getParent')->willReturn($folder);
		$staged->method('getContent')->willReturn('signed bytes');
		$staged->method('hash')->with('sha256')->willReturn(hash('sha256', 'signed bytes'));
		$staged->method('getName')->willReturnCallback(static function () use (&$stagingName): string {
			return (string)$stagingName;
		});
		$staged->expects($shouldDelete ? $this->once() : $this->never())->method('delete');
		$staged->expects($this->never())->method('move');
		$folder->method('nodeExists')->willReturnCallback(static function (string $name) use (&$stagingName): bool {
			return $name === $stagingName;
		});
		$folder->method('get')->willReturnCallback(static function (string $name) use (&$stagingName, $staged): File {
			self::assertSame($stagingName, $name);
			return $staged;
		});
		$folder->method('getFirstNodeById')->with(72)->willReturn($staged);
		$folder->expects($this->once())->method('newFile')->willReturnCallback(
			static function (string $name, string $content) use (&$stagingName, $staged): File {
				self::assertMatchesRegularExpression('/^source_signed_23_42_[a-f0-9]{32}\.pdf$/D', $name);
				self::assertSame('signed bytes', $content);
				$stagingName = $name;
				return $staged;
			},
		);
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('releaseLock');
		try {
			(new ImmutableArtifactStore($userSession, $locking))->ensure(
				$source, self::SESSION, 23, 42, 'signed bytes', hash('sha256', 'signed bytes'), null,
				static function (PublicationArtifact $artifact) use ($sessions): void {
					$sessions->recordPublicationArtifact(self::SESSION, 'sign-request:42', 7, $artifact);
				},
			);
			self::fail('Journal recording must propagate the database error');
		} catch (\RuntimeException $e) {
			self::assertSame($failure, $e);
		}
	}

	private function sessionsWithJournalFailure(string $phase, \RuntimeException $failure): SessionStore {
		$db = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		foreach (['select', 'from', 'where', 'andWhere', 'update', 'set', 'insert', 'values'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$expression = $this->createMock(IExpressionBuilder::class);
		$expression->method('eq')->willReturn('condition');
		$qb->method('expr')->willReturn($expression);
		$qb->method('createNamedParameter')->willReturn(':parameter');
		$qb->method('createFunction')->willReturn('revision + 1');
		$result = $this->createMock(IResult::class);
		$result->method('fetchAssociative')->willReturn([
			'public_id' => self::SESSION,
			'actor_id' => 'sign-request:42',
			'revision' => 7,
			'status' => 'completing',
			'publication_artifact' => null,
		]);
		$reads = 0;
		$qb->method('executeQuery')->willReturnCallback(
			static function () use ($phase, $failure, $result, &$reads): IResult {
				$reads++;
				if ($phase === 'read' || ($phase === 'read-after-commit' && $reads > 1)) {
					throw $failure;
				}
				return $result;
			},
		);
		$db->method('beginTransaction')->willReturnCallback(static function () use ($phase, $failure): void {
			if ($phase === 'begin') {
				throw $failure;
			}
		});
		$writes = 0;
		$qb->method('executeStatement')->willReturnCallback(
			static function () use ($phase, $failure, &$writes): int {
				$writes++;
				if ($writes === 3 && in_array($phase, ['audit', 'rollback'], true)) {
					throw $phase === 'audit' ? $failure : new \RuntimeException('Audit failed before rollback');
				}
				return 1;
			},
		);
		$db->method('commit')->willReturnCallback(static function () use ($phase, $failure): void {
			if ($phase === 'commit') {
				throw $failure;
			}
		});
		$db->method('rollBack')->willReturnCallback(static function () use ($phase, $failure): void {
			if ($phase === 'rollback') {
				throw $failure;
			}
		});
		$crypto = $this->createMock(ICrypto::class);
		return new SessionStore($db, $crypto, $this->createMock(ExperimentalFeaturesService::class),
			new ExternalIntegrationStore($db, new ExternalIntegrationSecrets($crypto)));
	}

}
