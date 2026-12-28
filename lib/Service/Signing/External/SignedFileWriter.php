<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\BeforeNodeWrittenEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\GenericFileException;
use OCP\Files\Node;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Replaces the content of a file only while it still holds the expected revision.
 *
 * File::putContent() takes the file lock by itself, so an edit saved between a check made before it and the write
 * would be lost. Here the lock is held from the check to the end of the write, which is why the storage is written
 * directly and the node events are dispatched here.
 */
final class SignedFileWriter {
	public function __construct(
		private FileOwnerSession $ownerSession,
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return bool false when the file holds another revision, which is kept
	 * @throws \OCP\Lock\LockedException when the file is being used
	 */
	public function replace(File $file, string $expectedSha256, #[\SensitiveParameter] string $content): bool {
		return $this->ownerSession->run($file->getOwner(), function () use ($file, $expectedSha256, $content): bool {
			$file->lock(ILockingProvider::LOCK_SHARED);
			try {
				if (!hash_equals($expectedSha256, hash('sha256', $file->getContent()))) {
					return false;
				}
				$this->notify(new BeforeNodeWrittenEvent($this->current($file)));
				$file->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
				try {
					$this->write($file, $content);
				} finally {
					$file->changeLock(ILockingProvider::LOCK_SHARED);
				}
				$this->notify(new NodeWrittenEvent($this->current($file)));
				return true;
			} finally {
				$file->unlock(ILockingProvider::LOCK_SHARED);
			}
		});
	}

	private function write(File $file, #[\SensitiveParameter] string $content): void {
		$storage = $file->getStorage();
		$written = $storage->file_put_contents($file->getInternalPath(), $content);
		if ($written !== strlen($content)) {
			throw new GenericFileException('The signed PDF could not be written');
		}
		$storage->getUpdater()->update($file->getInternalPath());
	}

	/** The given node keeps the metadata it was loaded with. */
	private function current(File $file): Node {
		return $file->getParent()->get($file->getName());
	}

	/** Like the hooks of File::putContent(), a failing listener does not undo the write. */
	private function notify(Event $event): void {
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (\Throwable $exception) {
			$this->logger->error('A listener failed while a signed PDF was written', ['exception' => $exception]);
		}
	}
}
