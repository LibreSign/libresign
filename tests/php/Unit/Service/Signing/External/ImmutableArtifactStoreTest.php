<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\ImmutableArtifactStore;
use OCA\Libresign\Service\Signing\External\PublicationArtifact;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

final class ImmutableArtifactStoreTest extends TestCase {
	public function testAnInterruptedWriteRemovesThePartialFileAndReleasesTheLock(): void {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(5);
		$source = $this->createMock(File::class);
		$source->method('getOwner')->willReturn($owner);
		$source->method('getName')->willReturn('contract.pdf');
		$source->method('getParent')->willReturn($folder);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($owner);
		$written = null;
		$partial = $this->createMock(File::class);
		$partial->expects($this->once())->method('delete');
		$folder->method('nodeExists')->willReturnCallback(static function (string $name) use (&$written): bool {
			return $name === $written;
		});
		$folder->method('get')->willReturnCallback(static function (string $name) use (&$written, $partial): File {
			self::assertSame($written, $name);
			return $partial;
		});
		$folder->method('newFile')->willReturnCallback(static function (string $name) use (&$written): never {
			$written = $name;
			throw new \RuntimeException('Interrupted write');
		});
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock');
		$locking->expects($this->once())->method('releaseLock');
		$recorded = null;

		try {
			(new ImmutableArtifactStore($session, $locking))->ensure($source, 23, 42, 'signed bytes', null,
				static function (PublicationArtifact $artifact) use (&$recorded): void {
					$recorded = $artifact;
				});
			self::fail('The interrupted write must propagate');
		} catch (\RuntimeException $exception) {
			self::assertSame('Interrupted write', $exception->getMessage());
		}

		self::assertInstanceOf(PublicationArtifact::class, $recorded);
		self::assertSame($recorded->name, $written);
	}

	/** @return array<string, array{int, string, string}> */
	public static function foreignJournals(): array {
		return [
			'other folder' => [6, 'owner', 'signed bytes'],
			'other owner' => [5, 'someone-else', 'signed bytes'],
			'other content' => [5, 'owner', 'other bytes'],
		];
	}

	/** @dataProvider foreignJournals */
	public function testAJournalOfAnotherDocumentNeverWritesIntoTheFolder(int $folderId, string $ownerUid, string $content): void {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('owner');
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(5);
		$folder->expects($this->never())->method('newFile');
		$source = $this->createMock(File::class);
		$source->method('getOwner')->willReturn($owner);
		$source->method('getParent')->willReturn($folder);
		$journal = new PublicationArtifact($folderId, $ownerUid, 'contract_signed_23_42_' . str_repeat('a', 32) . '.pdf', hash('sha256', $content));

		$this->expectException(\DomainException::class);
		(new ImmutableArtifactStore($this->createMock(IUserSession::class), $this->createMock(ILockingProvider::class)))
			->ensure($source, 23, 42, 'signed bytes', $journal, static function (): void {
			});
	}
}
