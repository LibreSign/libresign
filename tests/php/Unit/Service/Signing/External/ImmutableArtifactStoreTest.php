<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\ImmutableArtifactStore;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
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
			self::assertStringStartsWith('.libresign-csc-', $name);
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

}
