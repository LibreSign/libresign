<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Service\FolderService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory as L10NFactory;
use OCP\Security\ICrypto;
use OCP\Server;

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

	public function testPreparedSignatureStagingEncryptsAndAuthenticatesPdfBytes(): void {
		// Use a test-owned namespace: earlier integration tests replace or
		// delete the shared LibreSign appdata directory and its file cache.
		$appData = Server::get(IAppDataFactory::class)->get('libresign-test-' . bin2hex(random_bytes(8)));
		$factory = $this->createMock(IAppDataFactory::class);
		$factory->method('get')->with('libresign')->willReturn($appData);
		$service = new FolderService(
			Server::get(IRootFolder::class),
			$factory,
			Server::get(IGroupManager::class),
			new \OC\AppFramework\Services\AppConfig(Server::get(\OCP\IConfig::class), Server::get(IAppConfig::class), 'libresign'),
			Server::get(L10NFactory::class)->get('libresign'),
			Server::get(ISetupManager::class),
			Server::get(IUserManager::class),
			null,
			Server::get(ICrypto::class),
		);
		$requestId = random_int(1000000000, 2000000000);
		$bytes = "%PDF-1.7\n" . random_bytes(32);
		try {
			$service->stagePreparedSignature($requestId, $bytes);
			$stage = $appData->getFolder('prepared-signatures')->getFile($requestId . '.pdf');
			$ciphertext = $stage->getContent();
			$this->assertNotSame($bytes, $ciphertext);
			$this->assertSame($bytes, $service->readPreparedSignature($requestId));
			$stage->putContent('corrupted ciphertext');
			$this->expectException(\Exception::class);
			$service->readPreparedSignature($requestId);
		} finally {
			$service->deletePreparedSignature($requestId);
			$appData->getFolder('/')->delete();
		}
	}

	public function testInsufficientQuotaDoesNotModifyPublishedPdf(): void {
		$user = $this->createAccount('prepared-signature-quota', 'test-password');
		$user->setQuota('5 MB');
		$folder = \OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($user->getUID());
		$original = str_repeat('a', 32768);
		$prepared = $original . str_repeat('b', 65536);
		$file = $folder->newFile('quota-signature.pdf', $original);
		$free = $file->getStorage()->free_space($file->getInternalPath());
		$this->assertGreaterThan(strlen($prepared) + 32768, $free);
		$filler = $folder->newFile('quota-filler.txt', str_repeat('q', (int)$free - 16384));
		$service = \OCP\Server::get(FolderService::class);
		try {
			$this->assertLessThan(strlen($prepared), $file->getStorage()->free_space($file->getInternalPath()));
			try {
				$service->replacePreparedSignature($file, $prepared, hash('sha256', $original));
				$this->fail('A quota failure must reject the replacement before writing');
			} catch (\RuntimeException $exception) {
				$this->assertSame('Insufficient storage space for prepared PDF revision', $exception->getMessage());
			}
			$this->assertSame($original, $file->getContent());
		} finally {
			$filler->delete();
		}
		$service->replacePreparedSignature($file, $prepared, hash('sha256', $original));
		$this->assertSame($prepared, $file->getContent());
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
