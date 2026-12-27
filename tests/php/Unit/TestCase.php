<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit;

use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\Response as MockWebServerResponse;
use OC\Memcache\Factory as CacheFactory;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\lib\AppConfigOverwrite;
use OCP\IAppConfig;
use OCP\IConfig;

class TestCase extends \Test\TestCase {
	private const TEST_DIR_MODE = 0750;
	private const TEST_FILE_MODE = 0640;

	protected static MockWebServer $server;
	private static bool $preservedOriginalAppData = false;
	private static bool $hadOriginalLibresignAppData = false;
	private static string $libresignAppDataPath = '';
	private static string $libresignAppDataCachePath = '';
	private static string $originalLibresignAppDataBackupPath = '';
	private RequestSignatureService $requestSignatureService;
	private SignRequestMapper $signRequestMapper;
	private array $users = [];

	public static function getMockAppConfig(): IAppConfig {
		return \OCP\Server::get(IAppConfig::class);
	}

	public static function getMockAppConfigWithReset(): IAppConfig {
		$appConfig = self::getMockAppConfig();
		if (method_exists($appConfig, 'reset')) {
			$appConfig->reset();
		}
		return $appConfig;
	}

	public function mockConfig($config):void {
		$appConfig = self::getMockAppConfig();
		foreach ($config as $app => $keys) {
			foreach ($keys as $key => $value) {
				if (is_bool($value)) {
					$appConfig->setValueBool($app, $key, $value);
					continue;
				}
				if (is_int($value)) {
					$appConfig->setValueInt($app, $key, $value);
					continue;
				}
				if (is_float($value)) {
					$appConfig->setValueFloat($app, $key, $value);
					continue;
				}
				if (is_array($value) || is_object($value)) {
					$value = json_encode($value);
				}
				$appConfig->setValueString($app, $key, (string)$value);
			}
		}
	}

	public function haveDependents(): bool {
		$reflector = new \ReflectionClass(static::class);

		$methods = $reflector->getMethods();
		foreach ($methods as $method) {
			$docblock = $reflector->getMethod($method->getName())->getDocComment();
			if (!$docblock) {
				return false;
			}
			if (preg_match('#@depends ' . $this->name() . '\n#s', $docblock)) {
				return true;
			}
		}
		return false;
	}

	public function iDependOnOthers(): bool {
		$reflector = new \ReflectionClass(static::class);
		$docblock = $reflector->getMethod($this->name())->getDocComment();
		if (!$docblock) {
			return false;
		}
		if (preg_match('#@depends #s', $docblock)) {
			return true;
		}
		return false;
	}

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::preserveOriginalLibresignAppData();
		self::$server = new MockWebServer();
		self::$server->start();
	}

	private static function preserveOriginalLibresignAppData(): void {
		if (self::$preservedOriginalAppData) {
			return;
		}

		self::$preservedOriginalAppData = true;
		register_shutdown_function(static function (): void {
			self::restoreOriginalLibresignAppData();
		});

		self::$libresignAppDataPath = self::getFullLiresignAppFolder(false);
		if (self::$libresignAppDataPath === '') {
			self::$libresignAppDataPath = self::buildLibresignAppFolderPath();
		}
		self::$libresignAppDataCachePath = self::buildLibresignAppDataCachePath(self::$libresignAppDataPath);
		self::$originalLibresignAppDataBackupPath = self::$libresignAppDataCachePath !== ''
			? self::$libresignAppDataCachePath . '__original'
			: '';

		self::$hadOriginalLibresignAppData = self::directoryHasContents(self::$libresignAppDataPath);
		if (!self::$hadOriginalLibresignAppData) {
			return;
		}

		$backupPath = self::$originalLibresignAppDataBackupPath;
		if ($backupPath === '') {
			return;
		}

		self::removeDirectoryRecursively($backupPath);
		self::recursiveCopy(self::$libresignAppDataPath, $backupPath);
	}

	private static function restoreOriginalLibresignAppData(): void {
		if (!self::$preservedOriginalAppData) {
			return;
		}

		$appPath = self::$libresignAppDataPath;
		if ($appPath !== '') {
			self::removeDirectoryRecursively($appPath);
		}

		if (!self::$hadOriginalLibresignAppData) {
			return;
		}

		$backupPath = self::$originalLibresignAppDataBackupPath;
		if ($backupPath === '' || !self::directoryHasContents($backupPath)) {
			return;
		}

		self::recursiveCopy($backupPath, $appPath);
	}

	private static function buildLibresignAppDataCachePath(string $appPath): string {
		$cachePath = preg_replace(
			'/\/.*\/appdata_[a-z0-9]*/',
			(string)\OCP\Server::get(\OCP\ITempManager::class)->getTempBaseDir(),
			$appPath
		);

		if (!is_string($cachePath) || $cachePath === '') {
			return '';
		}

		return $cachePath;
	}

	private static function restoreCachedLibresignAppData(): void {
		if (self::$libresignAppDataPath === '' || self::$libresignAppDataCachePath === '') {
			return;
		}

		if (!self::directoryHasContents(self::$libresignAppDataCachePath)) {
			return;
		}

		self::removeDirectoryRecursively(self::$libresignAppDataPath);
		self::recursiveCopy(self::$libresignAppDataCachePath, self::$libresignAppDataPath);
	}

	private static function directoryHasContents(string $path): bool {
		if ($path === '' || !is_dir($path)) {
			return false;
		}

		$entries = scandir($path);
		return is_array($entries) && count($entries) > 2;
	}

	public function setUp(): void {
		// The server's TestCase puts this connection back after a failed or skipped
		// test, but only its own setUp(), which is not called here, fills it.
		self::$realDatabase ??= \OCP\Server::get(\OCP\IDBConnection::class);
		$this->ensureAppConfigOverwrite();
		static::getMockAppConfig();
		$this->suppressMailDelivery();
		$this->mockConfig([
			'dav' => [
				'enableDefaultContact' => false,
			],
		]);
		$this->ensureDavDefaultContactFixture();
		$this->getBinariesFromCache();
		if ($this->iDependOnOthers() || !$this->IsDatabaseAccessAllowed()) {
			return;
		}
		$this->cleanDatabase();
	}

	private function suppressMailDelivery(): void {
		$mailService = $this->createMock(\OCA\Libresign\Service\MailService::class);
		$mailService->method('notifyUnsignedUser')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifySignDataUpdated')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifySignedUser')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifyCanceledRequest')->willReturnCallback(static function (): void {
		});
		$mailService->method('sendCodeToSign')->willReturnCallback(static function (): void {
		});
		$this->overwriteService(\OCA\Libresign\Service\MailService::class, $mailService);
	}

	private function ensureAppConfigOverwrite(): void {
		$service = self::getMockAppConfig();
		if ($service instanceof AppConfigOverwrite) {
			return;
		}

		$connection = $this->getDbConnection();
		if (!$connection instanceof \OCP\IDBConnection) {
			return;
		}

		$this->overwriteService(IAppConfig::class, new AppConfigOverwrite(
			$connection,
			\OCP\Server::get(IConfig::class),
			\OCP\Server::get(\OC\Config\ConfigManager::class),
			\OCP\Server::get(\OC\Config\PresetManager::class),
			\OCP\Server::get(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(\OCP\Security\ICrypto::class),
			\OCP\Server::get(CacheFactory::class),
		));
	}

	private function getDbConnection(): ?\OCP\IDBConnection {
		$connection = \OCP\Server::get(\OCP\IDBConnection::class);
		if ($connection instanceof \OCP\IDBConnection) {
			return $connection;
		}

		if (!isset(\OC::$server)) {
			return null;
		}

		try {
			$connection = \OC::$server->get(\OCP\IDBConnection::class);
		} catch (\Throwable) {
			return null;
		}

		return $connection instanceof \OCP\IDBConnection ? $connection : null;
	}

	private function ensureDavDefaultContactFixture(): void {
		$instanceId = self::getInstanceId();
		$dir = self::getDataDirectoryPath() . '/appdata_' . $instanceId . '/dav/defaultContact';
		if (!is_dir($dir)) {
			mkdir($dir, self::TEST_DIR_MODE, true);
		}

		$file = $dir . '/defaultContact.vcf';
		if (!file_exists($file)) {
			file_put_contents($file, "BEGIN:VCARD\nVERSION:3.0\nFN:Default Contact\nEND:VCARD\n");
			@chmod($file, self::TEST_FILE_MODE);
		}
	}

	public function tearDown(): void {
		$this->backupBinaries();
		if ($this->haveDependents() || !$this->IsDatabaseAccessAllowed()) {
			return;
		}
		$this->cleanDatabase();
	}

	public static function tearDownAfterClass(): void {
		try {
			parent::tearDownAfterClass();
		} catch (\Throwable) {
		} finally {
			self::restoreCachedLibresignAppData();
		}
	}

	private function cleanDatabase(): void {
		$db = $this->getDbConnection();
		if (!$db) {
			return;
		}
		$this->deleteUsers();

		$delete = $db->getQueryBuilder();
		$delete->delete('libresign_file')->executeStatement();
		$delete->delete('libresign_identify_method')->executeStatement();
		$delete->delete('libresign_sign_request')->executeStatement();
		$delete->delete('libresign_user_element')->executeStatement();
		$delete->delete('libresign_file_element')->executeStatement();
		$delete->delete('libresign_id_docs')->executeStatement();
	}

	/**
	 * Create user
	 */
	public function createAccount(string $username, string $password, string $groupName = 'testGroup'):\OC\User\User {
		$this->users[] = $username;
		$this->mockConfig([
			'core' => [
				'newUser.sendEmail' => 'no'
			]
		]);

		$userManager = \OCP\Server::get(\OCP\IUserManager::class);
		$groupManager = \OCP\Server::get(\OCP\IGroupManager::class);

		$user = $userManager->get($username);
		if (!$user) {
			$user = @$userManager->createUser($username, $password);
		}
		$group = $groupManager->get($groupName);
		if (!$group) {
			$group = $groupManager->createGroup($groupName);
		}

		if ($group && $user) {
			$group->addUser($user);
		}
		return $user;
	}

	public function markUserExists($username): void {
		$this->users[] = $username;
	}

	public function deleteUsers():void {
		foreach ($this->users as $username) {
			$this->deleteUserIfExists($username);
		}
	}

	public function deleteUserIfExists($username): void {
		$user = \OCP\Server::get(\OCP\IUserManager::class)->get($username);
		if ($user) {
			try {
				$user->delete();
			} catch (\Throwable) {
			}
		}
	}

	private function getBinariesFromCache(): void {
		$appPath = self::getFullLiresignAppFolder();
		if (!$appPath) {
			return;
		}
		$cachePath = self::$libresignAppDataCachePath !== ''
			? self::$libresignAppDataCachePath
			: self::buildLibresignAppDataCachePath($appPath);
		if (!file_exists($cachePath)) {
			return;
		}
		if (!is_dir($appPath)) {
			mkdir($appPath, self::TEST_DIR_MODE, true);
		}
		self::recursiveCopy($cachePath, $appPath);
	}

	private static function buildLibresignAppFolderPath(): string {
		return self::getDataDirectoryPath() . '/appdata_' . self::getInstanceId() . '/libresign';
	}

	private static function getDataDirectoryPath(): string {
		return rtrim(
			\OCP\Server::get(IConfig::class)->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'),
			'/'
		);
	}

	private static function getFullLiresignAppFolder(bool $createIfMissing = true): string {
		$path = self::buildLibresignAppFolderPath();
		if ($createIfMissing && !is_dir($path)) {
			mkdir($path, self::TEST_DIR_MODE, true);
			$user = fileowner(__FILE__);
			chown($path, $user);
			@chgrp($path, $user);
		}

		if (is_dir($path)) {
			$resolvedPath = realpath($path);
			if (is_string($resolvedPath) && $resolvedPath !== '') {
				return $resolvedPath;
			}
		}

		return $createIfMissing ? $path : (is_string($path) ? $path : '');
	}

	private static function getInstanceId(): string {
		$instanceId = \OCP\Server::get(IConfig::class)->getSystemValueString('instanceid', '');
		if ($instanceId === '') {
			throw new \RuntimeException('Missing Nextcloud instanceid from system config.');
		}
		return $instanceId;
	}

	private function backupBinaries(): void {
		$appPath = self::getFullLiresignAppFolder();
		if (!is_readable($appPath)) {
			return;
		}
		$isEmpty = count(scandir($appPath)) == 2;
		if ($isEmpty) {
			return;
		}
		$cachePath = self::$libresignAppDataCachePath !== ''
			? self::$libresignAppDataCachePath
			: self::buildLibresignAppDataCachePath($appPath);
		if (!file_exists($cachePath)) {
			mkdir($cachePath, self::TEST_DIR_MODE, true);
		}
		self::recursiveCopy($appPath, $cachePath);
	}

	private static function normalizeCopiedFileMode(int $sourcePerms): int {
		$execBits = $sourcePerms & 0111;
		return self::TEST_FILE_MODE | $execBits;
	}

	private static function recursiveCopy(string $source, string $dest): void {
		if (!is_dir($source)) {
			return;
		}
		if (!is_dir($dest)) {
			@mkdir($dest, self::TEST_DIR_MODE, true);
			if (!is_dir($dest)) {
				return;
			}
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
			\RecursiveIteratorIterator::CATCH_GET_CHILD,
		);

		foreach ($iterator as $item) {
			$sourcePath = $item->getPathname();
			if (!file_exists($sourcePath)) {
				continue;
			}
			$subIterator = $iterator->getSubIterator();
			if (!$subIterator instanceof \RecursiveDirectoryIterator) {
				continue;
			}
			$newDest = $dest . DIRECTORY_SEPARATOR . $subIterator->getSubPathname();
			if (!file_exists($newDest)) {
				if ($item->isDir()) {
					if (!is_dir($newDest)) {
						@mkdir($newDest, self::TEST_DIR_MODE, true);
						if (!is_dir($newDest)) {
							continue;
						}
					}
				} elseif (is_file($sourcePath)) {
					$newDestFolder = dirname($newDest);
					if (!is_dir($newDestFolder)) {
						@mkdir($newDestFolder, self::TEST_DIR_MODE, true);
						if (!is_dir($newDestFolder)) {
							continue;
						}
					}
					if (!@copy($sourcePath, $newDest)) {
						continue;
					}
				}
			}
			$sourcePerms = @fileperms($sourcePath);
			$destPerms = @fileperms($newDest);
			if ($item->isDir()) {
				$expectedMode = self::TEST_DIR_MODE;
			} elseif (is_int($sourcePerms)) {
				$expectedMode = self::normalizeCopiedFileMode($sourcePerms);
			} else {
				$expectedMode = self::TEST_FILE_MODE;
			}
			if (!is_int($destPerms) || (($destPerms & 0777) !== $expectedMode)) {
				@chmod($newDest, $expectedMode);
			}
		}
	}

	private static function removeDirectoryRecursively(string $path): void {
		if ($path === '' || !file_exists($path)) {
			return;
		}

		if (is_file($path) || is_link($path)) {
			@unlink($path);
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
			\RecursiveIteratorIterator::CATCH_GET_CHILD,
		);

		foreach ($iterator as $item) {
			$pathname = $item->getPathname();
			if ($item->isDir() && !$item->isLink()) {
				@rmdir($pathname);
				continue;
			}
			@unlink($pathname);
		}

		@rmdir($path);
	}

	public function requestSignFile($data): File {
		self::$server->setResponseOfPath('/api/v1/cfssl/newcert', new MockWebServerResponse(
			file_get_contents(__DIR__ . '/../fixtures/cfssl/newcert-with-success.json')
		));

		$appConfig = static::getMockAppConfig();
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueString(Application::APP_ID, 'commonName', 'CommonName');
		$appConfig->setValueString(Application::APP_ID, 'country', 'Brazil');
		$appConfig->setValueString(Application::APP_ID, 'organization', 'Organization');
		$appConfig->setValueString(Application::APP_ID, 'organizationalUnit', 'organizationalUnit');
		$appConfig->setValueString(Application::APP_ID, 'cfsslUri', self::$server->getServerRoot() . '/api/v1/cfssl/');

		$mailService = $this->createMock(\OCA\Libresign\Service\MailService::class);
		$mailService->method('notifyUnsignedUser')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifySignDataUpdated')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifySignedUser')->willReturnCallback(static function (): void {
		});
		$mailService->method('notifyCanceledRequest')->willReturnCallback(static function (): void {
		});
		$mailService->method('sendCodeToSign')->willReturnCallback(static function (): void {
		});
		$this->overwriteService(\OCA\Libresign\Service\MailService::class, $mailService);

		if (!isset($data['settings'])) {
			$data['settings']['separator'] = '_';
			$data['settings']['folderPatterns'][] = [
				'name' => 'date',
				'setting' => 'Y-m-d\TH:i:s.u'
			];
			$data['settings']['folderPatterns'][] = [
				'name' => 'name'
			];
			$data['settings']['folderPatterns'][] = [
				'name' => 'userId'
			];
		}
		$file = $this->getRequestSignatureService()->save($data);
		return $file;
	}

	/**
	 * @return \OCA\Libresign\Service\RequestSignatureService
	 */
	private function getRequestSignatureService(): \OCA\Libresign\Service\RequestSignatureService {
		if (!isset($this->requestSignatureService)) {
			$this->requestSignatureService = \OCP\Server::get(\OCA\Libresign\Service\RequestSignatureService::class);
		}
		return $this->requestSignatureService;
	}

	public function getSignersFromFileId(int $fileId): array {
		return $this->getSignRequestMapper()->getByFileId($fileId);
	}

	/**
	 * @return \OCA\Libresign\Db\signRequestMapper
	 */
	private function getSignRequestMapper(): \OCA\Libresign\Db\SignRequestMapper {
		if (!isset($this->signRequestMapper)) {
			$this->signRequestMapper = \OCP\Server::get(\OCA\Libresign\Db\SignRequestMapper::class);
		}
		return $this->signRequestMapper;
	}
}
