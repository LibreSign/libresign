<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\ImmutableArtifactStore;
use OCA\Libresign\Service\Signing\External\PublicationArtifact;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class ImmutableArtifactStoreTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const string SIGNED = "%PDF-1.7\nsigned bytes\n%%EOF";

	private Folder $folder;
	private File $source;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$user = $this->createAccount('artifact-owner-' . bin2hex(random_bytes(5)), 'discard-after-test');
		$this->folder = Server::get(IRootFolder::class)->getUserFolder($user->getUID())->newFolder('contracts');
		$this->source = $this->folder->newFile('contract.pdf', "%PDF-1.7\noriginal\n%%EOF");
	}

	private function store(): ImmutableArtifactStore {
		return Server::get(ImmutableArtifactStore::class);
	}

	/** @return list<string> */
	private function names(): array {
		$names = array_map(static fn (\OCP\Files\Node $node): string => $node->getName(), $this->folder->getDirectoryListing());
		sort($names);
		return $names;
	}

	public function testTheNameIsRecordedBeforeTheSignedFileIsCreated(): void {
		$recorded = null;

		$output = $this->store()->ensure($this->source, 7, 9, self::SIGNED, null,
			function (PublicationArtifact $artifact) use (&$recorded): void {
				self::assertFalse($this->folder->nodeExists($artifact->name));
				$recorded = $artifact;
			});

		self::assertInstanceOf(PublicationArtifact::class, $recorded);
		self::assertMatchesRegularExpression('/^contract_signed_7_9_[a-f0-9]{32}\.pdf$/D', $recorded->name);
		self::assertSame($recorded->name, $output->getName());
		self::assertSame($this->folder->getId(), $recorded->folderId);
		self::assertSame($this->source->getOwner()->getUID(), $recorded->ownerUid);
		self::assertSame(hash('sha256', self::SIGNED), $recorded->sha256);
		self::assertSame(self::SIGNED, $output->getContent());
	}

	public function testAFileEditedRightAfterItsCreationIsKept(): void {
		$name = $this->journal()->name;
		$edit = static function (GenericEvent $event) use ($name): void {
			$node = $event->getSubject();
			if ($node instanceof File && $node->getName() === $name) {
				$node->putContent('edited by the owner');
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener('\\' . \OCP\Files::class . '::postCreate', $edit);

		try {
			$this->store()->ensure($this->source, 7, 9, self::SIGNED, $this->journal(), static function (): void {
			});
			self::fail('An edited file must not be published');
		} catch (\DomainException) {
		} finally {
			$dispatcher->removeListener('\\' . \OCP\Files::class . '::postCreate', $edit);
		}

		$node = $this->folder->get($name);
		self::assertInstanceOf(File::class, $node);
		self::assertSame('edited by the owner', $node->getContent());
	}

	public function testNothingIsCreatedWhenTheNameCannotBeRecorded(): void {
		$before = $this->names();

		try {
			$this->store()->ensure($this->source, 7, 9, self::SIGNED, null, static function (): never {
				throw new \RuntimeException('journal unavailable');
			});
			self::fail('The signed file must not be created without a journal');
		} catch (\RuntimeException $exception) {
			self::assertSame('journal unavailable', $exception->getMessage());
		}

		self::assertSame($before, $this->names());
	}

	private function journal(): PublicationArtifact {
		return new PublicationArtifact($this->folder->getId(), $this->source->getOwner()->getUID(),
			'contract_signed_7_9_' . str_repeat('c', 32) . '.pdf', hash('sha256', self::SIGNED));
	}

	public function testARecordedNameWithoutAFileIsCreatedWithoutRecordingAgain(): void {
		$output = $this->store()->ensure($this->source, 7, 9, self::SIGNED, $this->journal(), static function (): never {
			throw new \LogicException('An existing journal must not be recorded again');
		});

		self::assertSame($this->journal()->name, $output->getName());
		self::assertSame(self::SIGNED, $output->getContent());
	}

	public function testTheRecordedFileIsReusedWithoutBeingRewritten(): void {
		$existing = $this->folder->newFile($this->journal()->name, self::SIGNED);
		$etag = $existing->getEtag();

		$output = $this->store()->ensure($this->source, 7, 9, self::SIGNED, $this->journal(), static function (): never {
			throw new \LogicException('An existing journal must not be recorded again');
		});

		self::assertSame($existing->getId(), $output->getId());
		self::assertSame($etag, $this->folder->get($this->journal()->name)->getEtag());
	}

	public function testADifferentFileAtTheRecordedNameIsNeverOverwritten(): void {
		$this->folder->newFile($this->journal()->name, 'changed by a user');

		try {
			$this->store()->ensure($this->source, 7, 9, self::SIGNED, $this->journal(), static function (): void {
			});
			self::fail('A different file must not be reused or replaced');
		} catch (\DomainException) {
		}

		$node = $this->folder->get($this->journal()->name);
		self::assertInstanceOf(File::class, $node);
		self::assertSame('changed by a user', $node->getContent());
	}

	/** @return array<string, array{string}> */
	public static function foreignJournals(): array {
		return ['other content' => ['content'], 'other folder' => ['folder'], 'other owner' => ['owner']];
	}

	#[DataProvider('foreignJournals')]
	public function testAJournalOfAnotherDocumentOrContentIsRefused(string $difference): void {
		$journal = $this->journal();
		$journal = new PublicationArtifact(
			$difference === 'folder' ? $journal->folderId + 1 : $journal->folderId,
			$difference === 'owner' ? 'someone-else' : $journal->ownerUid,
			$journal->name,
			$difference === 'content' ? hash('sha256', 'other') : $journal->sha256,
		);
		$before = $this->names();

		$this->expectException(\DomainException::class);
		try {
			$this->store()->ensure($this->source, 7, 9, self::SIGNED, $journal, static function (): void {
			});
		} finally {
			self::assertSame($before, $this->names());
		}
	}

	public function testALongUnicodeSourceNameIsCutOnACharacterBoundary(): void {
		$source = $this->folder->newFile(str_repeat('ç', 70) . '.pdf', "%PDF-1.7\noriginal\n%%EOF");

		$output = $this->store()->ensure($source, 7, 9, self::SIGNED, null, static function (): void {
		});

		self::assertTrue(mb_check_encoding($output->getName(), 'UTF-8'));
		self::assertStringStartsWith(str_repeat('ç', 40) . '_signed_7_9_', $output->getName());
	}
}
