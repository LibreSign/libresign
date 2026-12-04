<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Service\FolderService;

/**
 * @internal
 * @group DB
 */
final class FolderServiceTest extends \OCA\Libresign\Tests\Integration\TestCase {
	/** @runInSeparateProcess */
	public function testGetFolderRestoresMissingUserFilesystemBeforeWriting(): void {
		$user = $this->createAccount('folderserviceuser', 'password');
		$userFilesDirectory = $user->getHome() . '/files';
		$this->removeDirectory($userFilesDirectory);

		self::assertDirectoryDoesNotExist($userFilesDirectory);

		$service = \OCP\Server::get(FolderService::class);
		$service->setUserId($user->getUID());
		$folder = $service->getFolder();
		$folder->newFile('signature.pfx', 'test pfx content');

		/** @var \OCP\Files\File $file */
		$file = $folder->get('signature.pfx');
		self::assertSame('test pfx content', $file->getContent());
		self::assertDirectoryExists($userFilesDirectory . '/LibreSign');
	}

	public function testPreparedSignatureReplacementUsesNextcloudStorageLock(): void {
		$user = $this->createAccount('prepared-signature-writer', 'test-password');
		$folder = \OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($user->getUID());
		$file = $folder->newFile('prepared-signature.pdf', 'original PDF');
		$service = \OCP\Server::get(FolderService::class);
		$stream = $file->fopen('r+');
		$this->assertIsResource($stream);
		try {
			try {
				$file->putContent('concurrent owner edit');
				$this->fail('The writable stream must exclude concurrent writers');
			} catch (\OCP\Lock\LockedException) {
				$this->assertSame('original PDF', stream_get_contents($stream));
			}
		} finally {
			fclose($stream);
		}

		$service->replacePreparedSignature($file, 'original PDF|signed', hash('sha256', 'original PDF'));
		$this->assertSame('original PDF|signed', $file->getContent());
		$this->assertSame(strlen('original PDF|signed'), $folder->get('prepared-signature.pdf')->getSize());

		$file->putContent('owner edit');
		try {
			$service->replacePreparedSignature($file, 'original PDF|second signature', hash('sha256', 'original PDF|signed'));
			$this->fail('A stale prepared output must not replace the owner edit');
		} catch (\RuntimeException $exception) {
			$this->assertSame('PDF changed during an interrupted signature; manual recovery is required', $exception->getMessage());
		}
		$this->assertSame('owner edit', $file->getContent());
	}

	private function removeDirectory(string $path): void {
		if (!is_dir($path)) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
				continue;
			}

			@unlink($item->getPathname());
		}

		@rmdir($path);
	}
}
