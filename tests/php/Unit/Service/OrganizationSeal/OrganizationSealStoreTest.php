<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\OrganizationSeal;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\OrganizationSeal\OrganizationSealStore;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrganizationSealStoreTest extends TestCase {
	private IAppConfig $appConfig;
	private IGroupManager&MockObject $groupManager;
	private IUserManager&MockObject $userManager;
	private int $idCounter = 0;

	public function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->getMockAppConfigWithReset();
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
	}

	private function getStore(?IAppConfig $appConfig = null): OrganizationSealStore {
		$secureRandom = $this->createMock(ISecureRandom::class);
		$secureRandom->method('generate')->willReturnCallback(fn (): string => 'seal' . ++$this->idCounter);
		return new OrganizationSealStore($appConfig ?? $this->appConfig, $secureRandom, $this->groupManager, $this->userManager);
	}

	public function testAddListsTheSealWithoutItsCredentials(): void {
		$credential = self::generatePkcs12('Example Seal', 'secret');
		$store = $this->getStore();

		$seal = $store->add('  Main seal ', $credential['pfx'], 'secret');

		$this->assertSame('seal1', $seal['id']);
		$this->assertSame('Main seal', $seal['label']);
		$this->assertSame('Example Seal', $seal['subject']);
		$this->assertNotSame('', $seal['validTo']);
		$this->assertSame(64, strlen($seal['fingerprint']));
		$this->assertSame([], $seal['groups']);
		$this->assertSame([], $seal['users']);
		$this->assertSame([$seal], $store->list());
		$index = $this->appConfig->getValueString(Application::APP_ID, OrganizationSealStore::INDEX_APP_CONFIG_KEY);
		$this->assertStringNotContainsString('secret', $index);
		$this->assertStringNotContainsString(base64_encode($credential['pfx']), $index);
	}

	public function testGetCredentialsReturnsTheStoredCertificate(): void {
		$credential = self::generatePkcs12('Example Seal', 'secret');
		$store = $this->getStore();
		$seal = $store->add('Main seal', $credential['pfx'], 'secret');

		$this->assertSame(
			['pfx' => $credential['pfx'], 'password' => 'secret', 'subject' => 'Example Seal'],
			$store->getCredentials($seal['id']),
		);
		$this->assertNull($store->getCredentials('unknown'));
	}

	public function testCredentialsAreStoredAsSensitiveLazyValue(): void {
		$credential = self::generatePkcs12('Example Seal', 'secret');
		$writes = [];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('[]');
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false) use (&$writes): bool {
				$writes[$key] = ['lazy' => $lazy, 'sensitive' => $sensitive];
				return true;
			}
		);

		$this->getStore($appConfig)->add('Main seal', $credential['pfx'], 'secret');

		$this->assertSame(['lazy' => true, 'sensitive' => true], $writes[OrganizationSealStore::CREDENTIAL_APP_CONFIG_KEY_PREFIX . 'seal1']);
		$this->assertSame(['lazy' => true, 'sensitive' => false], $writes[OrganizationSealStore::INDEX_APP_CONFIG_KEY]);
	}

	private function userNamed(string $uid, bool $enabled = true): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($enabled);
		return $user;
	}

	public function testASealWithoutAccessListsIsOnlyForAdministrators(): void {
		$store = $this->getStore();
		$seal = $store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret');
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): IUser => $this->userNamed($uid));
		$this->groupManager->method('isAdmin')->willReturnCallback(static fn (string $uid): bool => $uid === 'admin');
		$this->groupManager->method('isInGroup')->willReturn(false);

		$this->assertTrue($store->canUse($seal['id'], 'admin'));
		$this->assertFalse($store->canUse($seal['id'], 'alice'));
	}

	public function testASealCanBeUsedByTheListedUsersAndGroupMembers(): void {
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->userManager->method('userExists')->willReturn(true);
		$store = $this->getStore();
		$seal = $store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret', ['finance'], ['alice']);
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): IUser => $this->userNamed($uid));
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isInGroup')->willReturnCallback(static fn (string $uid, string $gid): bool => $uid === 'bob' && $gid === 'finance');

		$this->assertSame(['finance'], $seal['groups']);
		$this->assertSame(['alice'], $seal['users']);
		$this->assertTrue($store->canUse($seal['id'], 'alice'));
		$this->assertTrue($store->canUse($seal['id'], 'bob'));
		$this->assertFalse($store->canUse($seal['id'], 'carol'));
	}

	public function testNobodyCanUseAnUnknownSealOrWithoutAUser(): void {
		$store = $this->getStore();
		$seal = $store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret');
		$this->userManager->method('get')->willReturn($this->userNamed('admin'));
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->assertFalse($store->canUse('unknown', 'admin'));
		$this->assertFalse($store->canUse($seal['id'], null));
		$this->assertFalse($store->canUse($seal['id'], ''));
	}

	public function testADisabledOrDeletedUserCannotUseASeal(): void {
		$store = $this->getStore();
		$seal = $store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret');
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'gone' ? null : $this->userNamed($uid, false));
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->assertFalse($store->canUse($seal['id'], 'gone'));
		$this->assertFalse($store->canUse($seal['id'], 'disabled'));
	}

	public function testAddRejectsAnUnknownGroupOrUser(): void {
		$this->groupManager->method('groupExists')->willReturn(false);
		$store = $this->getStore();

		try {
			$store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret', ['nope']);
			$this->fail('The seal must be refused');
		} catch (LibresignException) {
		}
		$this->assertSame([], $store->list());
	}

	public function testDeleteRemovesTheSealAndItsCredentials(): void {
		$store = $this->getStore();
		$first = $store->add('First', self::generatePkcs12('First Seal', 'one')['pfx'], 'one');
		$second = $store->add('Second', self::generatePkcs12('Second Seal', 'two')['pfx'], 'two');

		$this->assertTrue($store->delete($first['id']));
		$this->assertFalse($store->delete($first['id']));

		$this->assertSame([$second], $store->list());
		$this->assertFalse($this->appConfig->hasKey(Application::APP_ID, OrganizationSealStore::CREDENTIAL_APP_CONFIG_KEY_PREFIX . $first['id']));
		$this->assertTrue($store->exists($second['id']));
	}

	public function testAddRejectsADuplicateLabel(): void {
		$store = $this->getStore();
		$store->add('Main seal', self::generatePkcs12('Example Seal', 'secret')['pfx'], 'secret');

		$this->expectException(LibresignException::class);
		$store->add('Main seal', self::generatePkcs12('Other Seal', 'secret')['pfx'], 'secret');
	}

	#[DataProvider('providerUnusableCertificate')]
	public function testAddRejectsAnUnusableCertificate(string $label, string $kind, string $password): void {
		$store = $this->getStore();
		$pfx = match ($kind) {
			'valid' => self::generatePkcs12('Example Seal', 'secret')['pfx'],
			'expired' => self::generatePkcs12('Expired Seal', 'secret', 0)['pfx'],
			'garbage' => 'not a certificate',
			default => '',
		};

		try {
			$store->add($label, $pfx, $password);
			$this->fail('The seal must be refused');
		} catch (LibresignException) {
		}

		$this->assertSame([], $store->list());
	}

	public static function providerUnusableCertificate(): array {
		return [
			'empty label' => [' ', 'valid', 'secret'],
			'label too long' => [str_repeat('a', OrganizationSealStore::MAX_LABEL_LENGTH + 1), 'valid', 'secret'],
			'wrong password' => ['Main seal', 'valid', 'wrong'],
			'not a PKCS#12 file' => ['Main seal', 'garbage', 'secret'],
			'empty file' => ['Main seal', 'empty', 'secret'],
			'expired certificate' => ['Main seal', 'expired', 'secret'],
		];
	}

	/**
	 * A throwaway self-signed credential.
	 *
	 * @return array{pfx: string}
	 */
	public static function generatePkcs12(string $commonName, string $password, int $days = 1): array {
		$options = ['digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
		$key = openssl_pkey_new($options);
		if ($key === false) {
			throw new \RuntimeException('openssl_pkey_new failed: ' . openssl_error_string());
		}
		$csr = openssl_csr_new(['commonName' => $commonName], $key, $options);
		if ($csr === false) {
			throw new \RuntimeException('openssl_csr_new failed: ' . openssl_error_string());
		}
		$certificate = openssl_csr_sign($csr, null, $key, $days, $options, random_int(1, 0x7fffffff));
		if ($certificate === false) {
			throw new \RuntimeException('openssl_csr_sign failed: ' . openssl_error_string());
		}
		if (!openssl_pkcs12_export($certificate, $pfx, $key, $password)) {
			throw new \RuntimeException('openssl_pkcs12_export failed: ' . openssl_error_string());
		}
		return ['pfx' => $pfx];
	}
}
