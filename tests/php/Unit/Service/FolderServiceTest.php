<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use Exception;
use OCA\Libresign\Service\FolderService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class FakeFolder implements ISimpleFolder {
	public Folder $folder;

	public function getName(): string {
		return 'fake';
	}

	public function getDirectoryListing(): array {
		return [];
	}

	/** @return ISimpleFolder[] */
	public function getFolderListing(): array {
		return [];
	}

	public function delete(): void {
	}

	public function fileExists(string $name): bool {
		return false;
	}

	public function getFile(string $name): ISimpleFile {
		throw new Exception('fake class');
	}

	public function newFile(string $name, $content = null): ISimpleFile {
		throw new Exception('fake class');
	}

	public function getFolder(string $name): ISimpleFolder {
		throw new Exception('fake class');
	}

	public function newFolder(string $path): ISimpleFolder {
		throw new Exception('fake class');
	}

	public function getOrCreateFolder(string $path, int $maxRetries = 5): ISimpleFolder {
		throw new Exception('fake class');
	}
}

final class FolderServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IRootFolder&MockObject $root;
	private IAppDataFactory&MockObject $appDataFactory;
	private IGroupManager&MockObject $groupManager;
	private IAppConfig&MockObject $appConfig;
	private IL10N&MockObject $l10n;
	private ISetupManager&MockObject $setupManager;
	private IUserManager&MockObject $userManager;
	private \OCP\Security\ICrypto&MockObject $crypto;

	public function setUp(): void {
		parent::setUp();
		$this->root = $this->createMock(IRootFolder::class);
		$this->appDataFactory = $this->createMock(IAppDataFactory::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->crypto = $this->createMock(\OCP\Security\ICrypto::class);
	}

	private function getInstance(?string $userId = '171'): FolderService {
		return new FolderService(
			$this->root,
			$this->appDataFactory,
			$this->groupManager,
			$this->appConfig,
			$this->l10n,
			$this->setupManager,
			$this->userManager,
			$userId,
			$this->crypto,
		);
	}

	public function testGetUserFolderReturnsNextcloudUserFolder(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$this->root
			->expects($this->once())
			->method('getUserFolder')
			->with('alice')
			->willReturn($userFolder);

		$this->assertSame($userFolder, $this->getInstance()->getUserFolder('alice'));
	}

	public function testGetReadableNodeByIdSkipsUnreadableMount(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$unreadableNode = $this->createMock(\OCP\Files\Node::class);
		$readableNode = $this->createMock(\OCP\Files\Node::class);
		$unreadableNode->method('isReadable')->willReturn(false);
		$readableNode->method('isReadable')->willReturn(true);

		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$userFolder
			->expects($this->once())
			->method('getById')
			->with(42)
			->willReturn([$unreadableNode, $readableNode]);

		$this->assertSame($readableNode, $this->getInstance()->getReadableNodeById('alice', 42));
	}

	public function testGetReadableNodeByIdReturnsNullWhenNoReadableMountExists(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$unreadableNode = $this->createMock(\OCP\Files\Node::class);
		$unreadableNode->method('isReadable')->willReturn(false);

		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$userFolder->method('getById')->with(42)->willReturn([$unreadableNode]);

		$this->assertNull($this->getInstance()->getReadableNodeById('alice', 42));
	}

	public function testGetCreatableFolderByIdSkipsNonCreatableMounts(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$readOnlyFolder = $this->createMock(Folder::class);
		$creatableFolder = $this->createMock(Folder::class);
		$readOnlyFolder->method('isCreatable')->willReturn(false);
		$creatableFolder->method('isCreatable')->willReturn(true);
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$userFolder->method('getById')->with(42)->willReturn([$readOnlyFolder, $creatableFolder]);

		$this->assertSame($creatableFolder, $this->getInstance()->getCreatableFolderById('alice', 42));
	}

	public function testGetCreatableFolderByIdReturnsNullWithoutCreatableFolder(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$file = $this->createMock(\OCP\Files\File::class);
		$folder = $this->createMock(Folder::class);
		$folder->method('isCreatable')->willReturn(false);
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$userFolder->method('getById')->with(42)->willReturn([$file, $folder]);

		$this->assertNull($this->getInstance()->getCreatableFolderById('alice', 42));
	}

	public function testReadLookupDoesNotForceFilesystemSetup(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$userFolder->method('getById')->willReturn([]);
		$this->setupManager->expects($this->never())->method('setupForUser');

		$this->getInstance()->getReadableNodeById('alice', 42);
	}

	public function testWriteDoesNotReinitializePreparedUserFilesystem(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('alice')->willReturn($user);
		$this->setupManager->expects($this->once())->method('isSetupComplete')->with($user)->willReturn(true);
		$this->setupManager->expects($this->never())->method('tearDown');
		$this->setupManager->expects($this->never())->method('setupForUser');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('isUpdateable')->willReturn(true);
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$this->invokePrivate($this->getInstance('alice'), 'getContainerFolder');
	}

	public function testWritePreparesUserFilesystemWhenSetupIsIncomplete(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('alice')->willReturn($user);
		$this->setupManager->expects($this->once())->method('isSetupComplete')->with($user)->willReturn(false);
		$this->setupManager->expects($this->once())->method('tearDown');
		$this->setupManager->expects($this->once())->method('setupForUser')->with($user);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('isUpdateable')->willReturn(true);
		$this->root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$this->invokePrivate($this->getInstance('alice'), 'getContainerFolder');
	}

	public function testGetContainerFolderAsUnauthenticatedWhenUserIdIsInvalid():void {
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$fakeFolder = new FakeFolder();
		$fakeFolder->folder = $folder;
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($fakeFolder);
		$this->appDataFactory->method('get')->willReturn($appData);

		$service = $this->getInstance(userId: null);
		$actual = $this->invokePrivate($service, 'getContainerFolder');
		$this->assertEquals($folder, $actual);
	}

	public function testGuestSignatureStorageDoesNotUseOrChangeTheDocumentOwnerContext(): void {
		$container = $this->createMock(Folder::class);
		$expected = $this->createMock(Folder::class);
		$container->method('getOrCreateFolder')->with('unauthenticated')->willReturn($expected);
		$fakeFolder = new FakeFolder();
		$fakeFolder->folder = $container;
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($fakeFolder);
		$this->appDataFactory->method('get')->willReturn($appData);
		$this->root->expects($this->never())->method('getUserFolder');
		$service = $this->getInstance('document-owner');

		$this->assertSame($expected, $service->getUnauthenticatedFolder());
		$this->assertSame('document-owner', $service->getUserId());
	}

	#[DataProvider('providerGetFolderName')]
	public function testGetFolderName(array $data, string $uid, ?string $expectExact, ?string $expectRegex): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		$service = $this->getInstance();
		$actual = $service->getFolderName($data, $user);

		if ($expectExact !== null) {
			self::assertSame($expectExact, $actual);
		} else {
			self::assertMatchesRegularExpression($expectRegex, $actual);
		}
	}

	public static function providerGetFolderName(): array {
		$defaultDateRegex = '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}-[0-9]{2}-[0-9]{6}';

		return [
			'explicit-folderName' => [
				'data' => [
					'name' => 'MyDoc',
					'settings' => [
						'folderName' => 'predefinido/abc',
					],
				],
				'uid' => 'u1',
				'expectExact' => 'predefinido/abc',
				'expectRegex' => null,
			],
			'defaults-with-name' => [
				'data' => [
					'name' => 'MyDoc',
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '_MyDoc_u1$/',
			],
			'defaults-without-name' => [
				'data' => [
					'settings' => [],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '_u1$/',
			],
			'custom-order-no-date' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '-',
						'folderPatterns' => [
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^Doc-u1$/',
			],
			'custom-date-format' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '.',
						'folderPatterns' => [
							['name' => 'date', 'setting' => 'Ymd'],
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^[0-9]{8}\.Doc\.u1$/',
			],
			'only-date' => [
				'data' => [
					'settings' => [
						'separator' => '/',
						'folderPatterns' => [
							['name' => 'date', 'setting' => 'Y-m-d\TH-i-s-u'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '$/',
			],
			'unknown-pattern-ignored' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '+',
						'folderPatterns' => [
							['name' => 'foo'],
							['name' => 'name'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^Doc$/',
			],
			'name-empty-token-ignored' => [
				'data' => [
					'name' => '',
					'settings' => [
						'separator' => '_',
						'folderPatterns' => [
							['name' => 'date', 'setting' => 'Y-m-d\TH-i-s-u'],
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '_u1$/',
			],
			'only-userId' => [
				'data' => [
					'settings' => [
						'separator' => '=',
						'folderPatterns' => [
							['name' => 'userId'],
						],
					],
				],
				'uid' => 'user-XYZ',
				'expectExact' => 'user-XYZ',
				'expectRegex' => null,
			],
			'only-name' => [
				'data' => [
					'name' => 'OnlyName',
					'settings' => [
						'separator' => '--',
						'folderPatterns' => [
							['name' => 'name'],
						],
					],
				],
				'uid' => 'u1',
				'expectExact' => 'OnlyName',
				'expectRegex' => null,
			],
			'multichar-separator-with-all' => [
				'data' => [
					'name' => 'DocX',
					'settings' => [
						'separator' => '~~',
						'folderPatterns' => [
							['name' => 'userId'],
							['name' => 'name'],
							['name' => 'date', 'setting' => 'YmdHis'],
						],
					],
				],
				'uid' => 'U777',
				'expectExact' => null,
				'expectRegex' => '/^U777~~DocX~~[0-9]{14}$/',
			],
			'settings-present-without-folderPatterns' => [
				'data' => [
					'name' => 'WithSettings',
					'settings' => [],
				],
				'uid' => 'u9',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '_WithSettings_u9$/',
			],
		];
	}

	#[DataProvider('providerGetFolderNameWithStringIdentifier')]
	public function testGetFolderNameWithStringIdentifier(array $data, string $identifier, ?string $expectExact, ?string $expectRegex): void {
		$service = $this->getInstance();
		$actual = $service->getFolderName($data, $identifier);

		if ($expectExact !== null) {
			self::assertSame($expectExact, $actual);
		} else {
			self::assertMatchesRegularExpression($expectRegex, $actual);
		}
	}

	public static function providerGetFolderNameWithStringIdentifier(): array {
		$defaultDateRegex = '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}-[0-9]{2}-[0-9]{6}';

		return [
			'string-id-empty-defaults' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [],
				],
				'identifier' => '',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '_Doc$/',
			],
			'string-id-empty-defaults-without-name' => [
				'data' => [
					'name' => '',
					'settings' => [],
				],
				'identifier' => '',
				'expectExact' => null,
				'expectRegex' => '/^' . $defaultDateRegex . '$/',
			],
			'string-id-empty-only-userId' => [
				'data' => [
					'settings' => [
						'separator' => '_',
						'folderPatterns' => [
							['name' => 'userId'],
						],
					],
				],
				'identifier' => '',
				'expectExact' => '',
				'expectRegex' => null,
			],
			'string-id-zero-only-userId' => [
				'data' => [
					'settings' => [
						'separator' => '_',
						'folderPatterns' => [
							['name' => 'userId'],
						],
					],
				],
				'identifier' => '0',
				'expectExact' => '',
				'expectRegex' => null,
			],
			'string-id-nonempty' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '-',
						'folderPatterns' => [
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'identifier' => 'guest-123',
				'expectExact' => 'Doc-guest-123',
				'expectRegex' => null,
			],
		];
	}

	#[DataProvider('providerGetFolderNameWithNonStringIdentifier')]
	public function testGetFolderNameWithNonStringIdentifier(array $data, mixed $identifier, string $expected): void {
		$service = $this->getInstance();
		$actual = $service->getFolderName($data, $identifier);

		self::assertSame($expected, $actual);
	}

	public static function providerGetFolderNameWithNonStringIdentifier(): array {
		return [
			'null-identifier-ignored' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '-',
						'folderPatterns' => [
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'identifier' => null,
				'expected' => 'Doc',
			],
			'int-identifier-ignored' => [
				'data' => [
					'name' => 'Doc',
					'settings' => [
						'separator' => '-',
						'folderPatterns' => [
							['name' => 'name'],
							['name' => 'userId'],
						],
					],
				],
				'identifier' => 123,
				'expected' => 'Doc',
			],
		];
	}

	public function testGetFolderForFileUsesEnvelopeFolderWhenProvided(): void {
		$envelopeFolderId = 456;
		$data = [
			'settings' => [
				'envelopeFolderId' => $envelopeFolderId,
			],
		];

		$mockUserFolder = $this->createMock(Folder::class);
		$mockEnvelopeFolder = $this->createMock(Folder::class);

		$readOnlyFolder = $this->createMock(Folder::class);
		$readOnlyFolder->method('isCreatable')->willReturn(false);
		$mockEnvelopeFolder->method('isCreatable')->willReturn(true);
		$mockUserFolder->expects($this->once())
			->method('getById')
			->with($envelopeFolderId)
			->willReturn([$readOnlyFolder, $mockEnvelopeFolder]);

		$this->appConfig->method('getUserValue')->willReturn('/LibreSign');
		$this->groupManager->method('isInGroup')->willReturn(false);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('isUpdateable')->willReturn(true);
		$userFolder->method('getOrCreateFolder')->willReturn($mockUserFolder);
		$this->root->method('getUserFolder')->willReturn($userFolder);

		$service = $this->getInstance('testuser');
		$result = $service->getFolderForFile($data, 'testuser');

		$this->assertInstanceOf(Folder::class, $result);
	}

	public function testGetFolderForFileRejectsEnvelopeFolderWithoutCreatePermission(): void {
		$envelopeFolderId = 456;
		$data = ['settings' => ['envelopeFolderId' => $envelopeFolderId]];

		$mockUserFolder = $this->createMock(Folder::class);
		$readOnlyFolder = $this->createMock(Folder::class);
		$readOnlyFolder->method('isCreatable')->willReturn(false);
		$mockUserFolder->method('getById')->with($envelopeFolderId)->willReturn([$readOnlyFolder]);

		$this->appConfig->method('getUserValue')->willReturn('/LibreSign');
		$this->groupManager->method('isInGroup')->willReturn(false);
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->willReturn($user);
		$this->setupManager->method('isSetupComplete')->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('isUpdateable')->willReturn(true);
		$userFolder->method('getOrCreateFolder')->willReturn($mockUserFolder);
		$this->root->method('getUserFolder')->willReturn($userFolder);

		$this->expectException(\OCA\Libresign\Exception\LibresignException::class);
		$this->expectExceptionMessage('Envelope folder not found');

		$this->getInstance('testuser')->getFolderForFile($data, 'testuser');
	}

	public function testGetFolderForFileCreatesNewFolderWhenNoEnvelopeId(): void {
		$data = [
			'name' => 'Document',
			'settings' => [],
		];

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');

		$mockUserFolder = $this->createMock(Folder::class);
		$mockNewFolder = $this->createMock(Folder::class);

		$mockUserFolder->expects($this->once())
			->method('newFolder')
			->willReturn($mockNewFolder);

		$this->appConfig->method('getUserValue')->willReturn('/LibreSign');
		$this->groupManager->method('isInGroup')->willReturn(false);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('isUpdateable')->willReturn(true);
		$userFolder->method('getOrCreateFolder')->willReturn($mockUserFolder);
		$this->root->method('getUserFolder')->willReturn($userFolder);

		$service = $this->getInstance('user1');
		$result = $service->getFolderForFile($data, $user);

		$this->assertInstanceOf(Folder::class, $result);
	}

	public function testGetUserRootFolderReturnsUserFolder(): void {
		$mockUserFolder = $this->createMock(IUserFolder::class);
		$this->root->expects($this->once())
			->method('getUserFolder')
			->with('171')
			->willReturn($mockUserFolder);

		$service = $this->getInstance('171');
		$result = $service->getUserRootFolder();

		$this->assertSame($mockUserFolder, $result);
	}

	#[DataProvider('providerGetOrCreateFolderByAbsolutePath')]
	public function testGetOrCreateFolderByAbsolutePathCreatesNestedFolders(
		string $path,
		array $existingFolders,
		array $expectedNewFolders,
	): void {
		$mockUserFolder = $this->createMock(IUserFolder::class);
		$this->root->method('getUserFolder')->willReturn($mockUserFolder);

		$currentFolder = $mockUserFolder;
		$segments = array_filter(explode('/', ltrim($path, '/')));

		foreach ($segments as $index => $segment) {
			if (in_array($segment, $existingFolders)) {
				$existingFolder = $this->createMock(Folder::class);
				$existingFolder->method('getDirectoryListing')->willReturn([]);
				$currentFolder->method('get')
					->with($segment)
					->willReturn($existingFolder);
				$currentFolder = $existingFolder;
			} elseif (in_array($segment, $expectedNewFolders)) {
				$currentFolder->method('get')
					->with($segment)
					->willThrowException(new \OCP\Files\NotFoundException());

				$newFolder = $this->createMock(Folder::class);
				$newFolder->method('getDirectoryListing')->willReturn([]);
				$currentFolder->method('newFolder')
					->with($segment)
					->willReturn($newFolder);
				$currentFolder = $newFolder;
			}
		}

		$service = $this->getInstance('171');
		$result = $service->getOrCreateFolderByAbsolutePath($path);

		$this->assertInstanceOf(Folder::class, $result);
	}

	public static function providerGetOrCreateFolderByAbsolutePath(): array {
		return [
			'create single folder at root' => [
				'/Envelopes',
				[],
				['Envelopes'],
			],
			'create nested folders' => [
				'/Documents/Legal/Contracts',
				[],
				['Documents', 'Legal', 'Contracts'],
			],
			'use existing folder' => [
				'/Existing',
				['Existing'],
				[],
			],
			'create inside existing folder' => [
				'/Documents/NewFolder',
				['Documents'],
				['NewFolder'],
			],
		];
	}

	public function testGetOrCreateFolderByAbsolutePathFailsWhenFolderNotEmpty(): void {
		$mockUserFolder = $this->createMock(IUserFolder::class);
		$this->root->method('getUserFolder')->willReturn($mockUserFolder);

		$existingFolder = $this->createMock(Folder::class);
		$existingFile = $this->createMock(\OCP\Files\File::class);
		$existingFolder->method('getDirectoryListing')->willReturn([$existingFile]);

		$mockUserFolder->method('get')
			->with('NotEmpty')
			->willReturn($existingFolder);

		$service = $this->getInstance('171');

		$this->expectException(\OCA\Libresign\Exception\LibresignException::class);
		$service->getOrCreateFolderByAbsolutePath('/NotEmpty');
	}
	public function testPreparedSignatureUsesPrivateAppDataAndVerifiesBytes(): void {
		$appData = $this->createMock(IAppData::class);
		$folder = $this->createMock(ISimpleFolder::class);
		$file = $this->createMock(ISimpleFile::class);
		$this->appDataFactory->method('get')->with('libresign')->willReturn($appData);
		$created = false;
		$appData->method('getFolder')->with('prepared-signatures')->willReturnCallback(function () use (&$created, $folder): ISimpleFolder {
			if (!$created) {
				throw new \OCP\Files\NotFoundException();
			}
			return $folder;
		});
		$appData->expects($this->once())->method('newFolder')->with('prepared-signatures')->willReturnCallback(function () use (&$created, $folder): ISimpleFolder {
			$created = true;
			return $folder;
		});
		$folder->method('fileExists')->with('42.pdf')->willReturn(false);
		$folder->expects($this->once())->method('newFile')->with('42.pdf')->willReturn($file);
		$folder->method('getFile')->with('42.pdf')->willReturn($file);
		$persisted = '';
		$this->crypto->expects($this->once())->method('encrypt')->with('signed PDF')->willReturn('authenticated ciphertext');
		$this->crypto->expects($this->exactly(2))->method('decrypt')->with('authenticated ciphertext')->willReturn('signed PDF');
		$file->expects($this->once())->method('putContent')->with('authenticated ciphertext')
			->willReturnCallback(function (string $content) use (&$persisted): void {
				$persisted = $content;
			});
		$file->method('getContent')->willReturnCallback(function () use (&$persisted): string {
			return $persisted;
		});
		$file->expects($this->once())->method('delete');
		$this->root->expects($this->never())->method('getUserFolder');
		$service = $this->getInstance();
		$service->deletePreparedSignature(42);
		$service->stagePreparedSignature(42, 'signed PDF');
		$this->assertSame('signed PDF', $service->readPreparedSignature(42));
		$service->deletePreparedSignature(42);
	}

	#[DataProvider('providePreparedRevisionWrites')]
	public function testPreparedRevisionIsCheckedInsideTheWritableStream(string $current, string $expected, string $output, bool $encrypted, bool $conflict): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isEncrypted')->willReturn($encrypted);
		$storage = $this->createMock(\OCP\Files\Storage\IStorage::class);
		$updater = $this->createMock(\OCP\Files\Cache\IUpdater::class);
		$storage->method('getUpdater')->willReturn($updater);
		$storage->method('free_space')->willReturn(1024 * 1024);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/document.pdf');
		$updater->expects($conflict ? $this->never() : $this->once())->method('update')->with('files/document.pdf');
		$file->expects($this->never())->method('putContent');
		$file->expects($this->never())->method('getContent');
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $current);
		rewind($stream);
		$bytesAfter = null;
		$wrapped = \Icewind\Streams\CallbackWrapper::wrap($stream, null, null, null, null, function ($source) use (&$bytesAfter): void {
			rewind($source);
			$bytesAfter = stream_get_contents($source);
		});
		$file->expects($this->once())->method('fopen')->with('r+')->willReturn($wrapped);
		try {
			$this->getInstance()->replacePreparedSignature($file, $output, hash('sha256', $expected));
			$this->assertFalse($conflict);
		} catch (\RuntimeException $e) {
			$this->assertTrue($conflict);
			$this->assertStringContainsString($encrypted ? 'shorten an encrypted PDF' : 'PDF changed during an interrupted signature', $e->getMessage());
		}
		$this->assertSame($conflict ? $current : $output, $bytesAfter);
		$this->assertFalse(is_resource($wrapped), 'The stream and its native lock must be released even on conflict');
	}

	public static function providePreparedRevisionWrites(): array {
		return [
			'append incremental signature' => ['original', 'original', 'original|signed', false, false],
			'replace with longer revision' => ['original', 'original', 'replacement PDF', false, false],
			'replace with shorter revision' => ['original', 'original', 'signed', false, false],
			'owner changed after initial check' => ['owner edit', 'original', 'original|signed', false, true],
			'do not truncate encrypted plaintext' => ['original', 'original', 'signed', true, true],
		];
	}

	#[DataProvider('provideShortWriteRevisions')]
	public function testShortWriteRestoresThePublishedPdf(string $original, string $output): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isEncrypted')->willReturn(false);
		$storage = $this->createMock(\OCP\Files\Storage\IStorage::class);
		$updater = $this->createMock(\OCP\Files\Cache\IUpdater::class);
		$storage->method('getUpdater')->willReturn($updater);
		$storage->method('free_space')->willReturn(1024 * 1024);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/document.pdf');
		// The storage accepts only part of the new bytes, then reports a short write.
		ShortWriteStream::$data = $original;
		ShortWriteStream::$limit = strlen($original) + 4;
		if (!in_array('shortwrite', stream_get_wrappers(), true)) {
			stream_wrapper_register('shortwrite', ShortWriteStream::class);
		}
		$file->expects($this->once())->method('fopen')->with('r+')
			->willReturn(fopen('shortwrite://pdf', 'r+b'));
		try {
			$this->getInstance()->replacePreparedSignature($file, $output, hash('sha256', $original));
			$this->fail('The short write must be reported');
		} catch (\RuntimeException $e) {
			$this->assertSame('Unable to write prepared PDF revision', $e->getMessage());
		}
		$this->assertSame($original, ShortWriteStream::$data);
	}

	public static function provideShortWriteRevisions(): array {
		return [
			'append incremental signature' => ['original', 'original|signed signature'],
			'replace with longer revision' => ['original', 'replacement PDF content'],
		];
	}

	public function testQuotaFailureNeverOpensThePublishedPdfForWriting(): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$storage = $this->createMock(\OCP\Files\Storage\IStorage::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/document.pdf');
		$storage->method('free_space')->with('files/document.pdf')->willReturn(5);
		$file->expects($this->never())->method('fopen');
		$this->expectExceptionMessage('Insufficient storage space for prepared PDF revision');
		$this->getInstance()->replacePreparedSignature($file, 'original|signed', hash('sha256', 'original'));
	}

}

/**
 * In-memory stream whose total size is capped. A write that does not fit is
 * accepted only up to the cap, like a quota-limited storage stream.
 */
final class ShortWriteStream {
	public static string $data = '';
	public static int $limit = 0;
	/** @var resource|null */
	public $context;
	private int $position = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		$this->position = 0;
		return true;
	}

	public function stream_read(int $count): string|false {
		$chunk = substr(self::$data, $this->position, $count);
		$this->position += strlen($chunk);
		return $chunk;
	}

	public function stream_write(string $data): int {
		$room = max(0, self::$limit - $this->position);
		$data = substr($data, 0, $room);
		self::$data = str_pad(substr(self::$data, 0, $this->position), $this->position, "\0")
			. $data . substr(self::$data, $this->position + strlen($data));
		$this->position += strlen($data);
		return strlen($data);
	}

	public function stream_eof(): bool {
		return $this->position >= strlen(self::$data);
	}

	public function stream_tell(): int {
		return $this->position;
	}

	public function stream_seek(int $offset, int $whence): bool {
		$base = match ($whence) {
			SEEK_SET => 0,
			SEEK_CUR => $this->position,
			default => strlen(self::$data),
		};
		if ($base + $offset < 0) {
			return false;
		}
		$this->position = $base + $offset;
		return true;
	}

	public function stream_truncate(int $size): bool {
		self::$data = substr(str_pad(self::$data, $size, "\0"), 0, $size);
		return true;
	}

	public function stream_flush(): bool {
		return true;
	}

	public function stream_stat(): array|false {
		return ['size' => strlen(self::$data)];
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2): bool {
		return false;
	}
}
