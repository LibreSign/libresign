<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\SignedFileWriter;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\BeforeNodeWrittenEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Node;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class SignedFileWriterTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const string PREVIOUS = "%PDF-1.7\nfirst signature\n%%EOF";
	private const string UPDATED = self::PREVIOUS . "\nsecond signature\n%%EOF";

	private Folder $folder;
	private File $file;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		Server::get(IUserSession::class)->setUser(null);
		$user = $this->createAccount('writer-owner-' . bin2hex(random_bytes(5)), 'discard-after-test');
		$this->folder = Server::get(IRootFolder::class)->getUserFolder($user->getUID());
		$this->file = $this->folder->newFile('signed.pdf', self::PREVIOUS);
	}

	private function replace(string $expected = self::PREVIOUS): bool {
		return Server::get(SignedFileWriter::class)->replace($this->file, hash('sha256', $expected), self::UPDATED);
	}

	private function stored(): File {
		$node = $this->folder->get('signed.pdf');
		self::assertInstanceOf(File::class, $node);
		return $node;
	}

	public function testTheExpectedRevisionIsReplaced(): void {
		self::assertTrue($this->replace());

		self::assertSame(self::UPDATED, $this->stored()->getContent());
		self::assertSame(strlen(self::UPDATED), $this->stored()->getSize());
		self::assertSame($this->file->getId(), $this->stored()->getId());
	}

	public function testAnotherRevisionIsKept(): void {
		self::assertFalse($this->replace('something else'));

		self::assertSame(self::PREVIOUS, $this->stored()->getContent());
	}

	public function testTheFileCannotBeEditedBetweenTheCheckAndTheWrite(): void {
		$refused = false;
		$this->during(BeforeNodeWrittenEvent::class, function () use (&$refused): void {
			try {
				$this->stored()->putContent('edited by the owner');
			} catch (LockedException) {
				$refused = true;
			}
		}, function (): void {
			self::assertTrue($this->replace());
		});

		self::assertTrue($refused);
		self::assertSame(self::UPDATED, $this->stored()->getContent());
	}

	public function testAFileInUseIsNotReplacedAndCanBeReplacedLater(): void {
		$this->file->lock(ILockingProvider::LOCK_SHARED);
		try {
			$this->replace();
			self::fail('A file in use must not be replaced');
		} catch (LockedException) {
		} finally {
			$this->file->unlock(ILockingProvider::LOCK_SHARED);
		}
		self::assertSame(self::PREVIOUS, $this->stored()->getContent());

		self::assertTrue($this->replace());
	}

	public function testOtherAppsAreToldAboutTheWriteMadeAsTheOwner(): void {
		$session = Server::get(IUserSession::class);
		$before = $session->getUser()?->getUID();
		$writers = [];

		$this->during(NodeWrittenEvent::class, static function (NodeWrittenEvent $event) use (&$writers, $session): void {
			$node = $event->getNode();
			$writers[] = [$node->getId(), $node->getSize(), $session->getUser()?->getUID()];
		}, function (): void {
			$this->replace();
		});

		self::assertSame([[$this->file->getId(), strlen(self::UPDATED), $this->file->getOwner()?->getUID()]], $writers);
		self::assertSame($before, $session->getUser()?->getUID());
	}

	public function testTheOwnerKeepsThePreviousVersionWhenAnotherAccountIsSigning(): void {
		$signer = $this->createAccount('writer-signer-' . bin2hex(random_bytes(5)), 'discard-after-test');
		$setupManager = Server::get(ISetupManager::class);
		$setupManager->tearDown();
		$setupManager->setupForUser($signer);
		$session = Server::get(IUserSession::class);
		$before = $session->getUser();
		$session->setVolatileActiveUser($signer);

		try {
			$this->during(NodeWrittenEvent::class, static function (): void {
			}, function (): void {
				self::assertTrue($this->replace());
			});
			self::assertSame($signer->getUID(), $session->getUser()?->getUID());
		} finally {
			$session->setVolatileActiveUser($before);
		}

		self::assertSame([self::PREVIOUS], $this->previousVersions());
	}

	/** @return list<string> */
	private function previousVersions(): array {
		$versions = Server::get(IRootFolder::class)->get('/' . $this->file->getOwner()?->getUID() . '/files_versions');
		self::assertInstanceOf(Folder::class, $versions);
		return array_map(static function (Node $version): string {
			self::assertInstanceOf(File::class, $version);
			return $version->getContent();
		}, $versions->getDirectoryListing());
	}

	/** Runs the action with a listener that is called once. */
	private function during(string $event, \Closure $listener, \Closure $action): void {
		$dispatcher = Server::get(IEventDispatcher::class);
		$called = false;
		$once = static function ($event) use ($listener, &$called): void {
			if (!$called) {
				$called = true;
				$listener($event);
			}
		};
		$dispatcher->addListener($event, $once);
		try {
			$action();
		} finally {
			$dispatcher->removeListener($event, $once);
		}
		self::assertTrue($called);
	}
}
