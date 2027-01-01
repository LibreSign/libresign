<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OC\Authentication\Login\Chain;
use OCA\Libresign\Controller\AccountController;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\AccountService;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\SignFileService;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Http;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AccountControllerConfigTest extends TestCase {
	public static function configValues(): array {
		return [
			'string' => ['date', 'date'],
			'boolean true' => [true, '1'],
			'boolean false' => [false, '0'],
			'integer' => [4, '4'],
			'fractional number' => [1.25, '1.25'],
			'empty list' => [[], '[]'],
			'nested JSON' => [['advanced' => true, 'filters' => ['ids' => [1, null, 'a'], 'hidden' => false]], '{"advanced":true,"filters":{"ids":[1,null,"a"],"hidden":false}}'],
		];
	}

	#[DataProvider('configValues')]
	public function testConfigValuesAreStoredAsStrings(mixed $input, string $stored): void {
		$config = $this->createMock(IUserConfig::class);
		$config->expects($this->once())
			->method('setValueString')
			->with('account-test', 'libresign', 'files_list_sorting_mode', $stored)
			->willReturn(true);
		$response = $this->controller($config)->setConfig('files_list_sorting_mode', $input);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['key' => 'files_list_sorting_mode', 'value' => $stored], $response->getData());
	}

	public function testExplicitNullDoesNotWriteAConfigValue(): void {
		$config = $this->createMock(IUserConfig::class);
		$config->expects($this->never())->method('setValueString');
		$response = $this->controller($config)->setConfig('files_list_sorting_mode', null);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public static function keysOutsideTheInterface(): array {
		return [
			'policy assigned by an administrator' => ['policy.groups_request_sign.assigned'],
			'policy preference' => ['policy.signature_flow'],
			'unknown key' => ['setting'],
		];
	}

	#[DataProvider('keysOutsideTheInterface')]
	public function testOnlyInterfaceSettingsAreWritten(string $key): void {
		$config = $this->createMock(IUserConfig::class);
		$config->expects($this->never())->method('setValueString');
		$response = $this->controller($config)->setConfig($key, 'value');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	private function controller(IUserConfig $config): AccountController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('account-test');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		return new AccountController(
			$this->createStub(IRequest::class),
			$this->createStub(IL10N::class),
			$this->createStub(IAccountManager::class),
			$this->createStub(AccountService::class),
			$this->createStub(SignFileService::class),
			$this->createStub(Pkcs12Handler::class),
			$this->createStub(Chain::class),
			$this->createStub(IURLGenerator::class),
			$this->createStub(LoggerInterface::class),
			$userSession,
			$this->createStub(SessionService::class),
			$config,
		);
	}
}
