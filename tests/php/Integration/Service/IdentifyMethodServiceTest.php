<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Service\IdentifyMethod\Account;
use OCA\Libresign\Service\IdentifyMethod\Email;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\Signal;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\AbstractSignatureMethod;
use OCA\Libresign\Service\IdentifyMethod\Sms;
use OCA\Libresign\Service\IdentifyMethod\Telegram;
use OCA\Libresign\Service\IdentifyMethod\Whatsapp;
use OCA\Libresign\Service\IdentifyMethod\Whatsappbusiness;
use OCA\Libresign\Service\IdentifyMethod\Xmpp;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @internal
 */
final class IdentifyMethodServiceTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private IdentifyMethodService $service;
	private IdentifyMethodMapper&MockObject $identifyMethodMapper;
	private IL10N&MockObject $l10n;
	private IUserManager&MockObject $userManager;
	private Account&MockObject $account;
	private Email&MockObject $email;
	private Signal&MockObject $signal;
	private Sms&MockObject $sms;
	private Telegram&MockObject $telegram;
	private Whatsapp&MockObject $whatsapp;
	private Whatsappbusiness&MockObject $whatsappbusiness;
	private Xmpp&MockObject $xmpp;
	private SubjectAlternativeNameService&MockObject $subjectAlternativeNameService;

	public function setUp(): void {
		parent::setUp();
		$this->identifyMethodMapper = $this->createMock(IdentifyMethodMapper::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->account = $this->createMock(Account::class);
		$this->email = $this->createMock(Email::class);
		$this->signal = $this->createMock(Signal::class);
		$this->sms = $this->createMock(Sms::class);
		$this->telegram = $this->createMock(Telegram::class);
		$this->whatsapp = $this->createMock(Whatsapp::class);
		$this->whatsappbusiness = $this->createMock(Whatsappbusiness::class);
		$this->xmpp = $this->createMock(Xmpp::class);
		$this->subjectAlternativeNameService = $this->createMock(SubjectAlternativeNameService::class);

		$this->service = new IdentifyMethodService(
			$this->identifyMethodMapper,
			$this->l10n,
			$this->userManager,
			$this->account,
			$this->email,
			$this->signal,
			$this->sms,
			$this->telegram,
			$this->whatsapp,
			$this->whatsappbusiness,
			$this->xmpp,
			$this->subjectAlternativeNameService,
		);
	}

	public function testSignRequestsSharingAnIdentifierKeepTheirOwnIdentifyMethod(): void {
		$entities = [];
		foreach ([10, 20] as $signRequestId) {
			$entity = new IdentifyMethod();
			$entity->setId($signRequestId + 1);
			$entity->setSignRequestId($signRequestId);
			$entity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
			$entity->setIdentifierValue('shared@example.com');
			$entities[$signRequestId] = $entity;
		}
		$this->identifyMethodMapper->expects($this->once())
			->method('getIdentifyMethodsFromSignRequestIds')
			->with([10, 20])
			->willReturn([[$entities[10]], [$entities[20]]]);

		$methods = $this->service->setIsRequest(false)->getIdentifyMethodsFromSignRequestIds([10, 20]);

		$this->assertSame([10, 20], array_keys($methods));
		foreach ($entities as $signRequestId => $entity) {
			$this->assertCount(1, $methods[$signRequestId][IdentifyMethodService::IDENTIFY_EMAIL] ?? []);
			$this->assertSame($entity, $methods[$signRequestId][IdentifyMethodService::IDENTIFY_EMAIL][0]->getEntity());
		}
	}

	#[DataProvider('providerFindMethodsInMatrix')]
	public function testFindMethodsInMatrix(
		?string $expectedIdentifiedKey,
		?string $expectedFirstKey,
		array $methodsData,
	): void {
		$matrix = $this->buildMatrix($methodsData);
		[$identifiedMethod, $firstMethod] = self::invokePrivate($this->service, 'findMethodsInMatrix', [$matrix]);

		if ($expectedIdentifiedKey === null) {
			$this->assertNull($identifiedMethod);
		} else {
			$this->assertNotNull($identifiedMethod);
			$this->assertEquals($expectedIdentifiedKey, $identifiedMethod->getEntity()->getIdentifierKey());
		}

		if ($expectedFirstKey === null) {
			$this->assertNull($firstMethod);
		} else {
			$this->assertNotNull($firstMethod);
			$this->assertEquals($expectedFirstKey, $firstMethod->getEntity()->getIdentifierKey());
		}
	}

	public static function providerFindMethodsInMatrix(): array {
		return [
			'No methods' => [
				null, null,
				[],
			],
			'Single unidentified method' => [
				null, 'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
				],
			],
			'Single identified method' => [
				'email', 'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => true],
				],
			],
			'First unidentified, second identified' => [
				'account', 'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
					['key' => 'account', 'value' => 'john', 'identified' => true],
				],
			],
			'Multiple identified returns first identified' => [
				'email', 'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => true],
					['key' => 'account', 'value' => 'john', 'identified' => true],
				],
			],
		];
	}

	#[DataProvider('providerFindIdentifiedMethod')]
	public function testFindIdentifiedMethod(?string $expectedKey, array $methodsData): void {
		$matrix = $this->buildMatrix($methodsData);
		[$result, $_] = self::invokePrivate($this->service, 'findMethodsInMatrix', [$matrix]);

		if ($expectedKey === null) {
			$this->assertNull($result);
		} else {
			$this->assertNotNull($result);
			$this->assertEquals($expectedKey, $result->getEntity()->getIdentifierKey());
		}
	}

	public static function providerFindIdentifiedMethod(): array {
		return [
			'No identified method' => [
				null,
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
					['key' => 'account', 'value' => 'john', 'identified' => false],
				],
			],
			'First method identified' => [
				'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => true],
					['key' => 'account', 'value' => 'john', 'identified' => false],
				],
			],
			'Second method identified' => [
				'account',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
					['key' => 'account', 'value' => 'john', 'identified' => true],
				],
			],
			'Multiple identified returns first' => [
				'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => true],
					['key' => 'account', 'value' => 'john', 'identified' => true],
				],
			],
			'Empty matrix' => [
				null,
				[],
			],
		];
	}

	public function testGetDefaultIdentifyMethodsPolicy(): void {
		$this->account->method('getDefaultSettings')->willReturn([
			'name' => 'account',
			'enabled' => true,
			'requirement' => 'required',
			'signatureMethods' => [
				'clickToSign' => ['enabled' => false, 'name' => 'clickToSign', 'label' => 'clickToSign'],
				'password' => ['enabled' => true, 'name' => 'password', 'label' => 'password'],
			],
		]);
		$this->email->method('getDefaultSettings')->willReturn([
			'name' => 'email',
			'enabled' => false,
			'requirement' => 'optional',
			'signatureMethods' => [
				'emailToken' => ['enabled' => true, 'name' => 'emailToken', 'label' => 'emailToken'],
			],
		]);

		$result = $this->service->getDefaultIdentifyMethodsPolicy();

		self::assertSame([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'clickToSign' => ['enabled' => false, 'name' => 'clickToSign', 'label' => 'clickToSign'],
					'password' => ['enabled' => true, 'name' => 'password', 'label' => 'password'],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => false,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true, 'name' => 'emailToken', 'label' => 'emailToken'],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		], $result);
	}

	public function testGetIdentifyMethodsCatalogSettingsUsesDefaultSettings(): void {
		$accountDefaultSettings = [
			'name' => 'account',
			'friendly_name' => 'Account',
			'enabled' => true,
			'requirement' => 'required',
			'signatureMethods' => [
				'password' => ['enabled' => true],
			],
		];
		$emailDefaultSettings = [
			'name' => 'email',
			'friendly_name' => 'Email',
			'enabled' => false,
			'requirement' => 'optional',
			'signatureMethods' => [
				'emailToken' => ['enabled' => true],
			],
			'can_create_account' => false,
		];
		$smsDefaultSettings = [
			'name' => 'sms',
			'friendly_name' => 'SMS',
			'enabled' => true,
			'requirement' => 'required',
			'signatureMethods' => [
				'smsToken' => ['enabled' => true],
			],
		];

		$this->account->expects($this->once())
			->method('getDefaultSettings')
			->willReturn($accountDefaultSettings);
		$this->account->expects($this->never())
			->method('getSettings');
		$this->email->expects($this->once())
			->method('getDefaultSettings')
			->willReturn($emailDefaultSettings);
		$this->email->expects($this->never())
			->method('getSettings');
		$this->signal->method('isTwofactorGatewayEnabled')->willReturn(false);
		$this->telegram->method('isTwofactorGatewayEnabled')->willReturn(false);
		$this->whatsapp->method('isTwofactorGatewayEnabled')->willReturn(false);
		$this->whatsappbusiness->method('isTwofactorGatewayEnabled')->willReturn(false);
		$this->xmpp->method('isTwofactorGatewayEnabled')->willReturn(false);
		$this->sms->expects($this->once())
			->method('isTwofactorGatewayEnabled')
			->willReturn(true);
		$this->sms->expects($this->once())
			->method('getDefaultSettings')
			->willReturn($smsDefaultSettings);
		$this->sms->expects($this->never())
			->method('getSettings');

		$result = $this->service->getIdentifyMethodsCatalogSettings();

		self::assertSame([
			$accountDefaultSettings,
			$emailDefaultSettings,
			$smsDefaultSettings,
		], $result);
	}

	#[DataProvider('providerGetFirstAvailableMethod')]
	public function testGetFirstAvailableMethod(?string $expectedKey, array $methodsData): void {
		$matrix = $this->buildMatrix($methodsData);
		[$_, $result] = self::invokePrivate($this->service, 'findMethodsInMatrix', [$matrix]);

		if ($expectedKey === null) {
			$this->assertNull($result);
		} else {
			$this->assertNotNull($result);
			$this->assertEquals($expectedKey, $result->getEntity()->getIdentifierKey());
		}
	}

	public static function providerGetFirstAvailableMethod(): array {
		return [
			'Single method' => [
				'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
				],
			],
			'Multiple methods returns first' => [
				'email',
				[
					['key' => 'email', 'value' => 'user@example.com', 'identified' => false],
					['key' => 'account', 'value' => 'john', 'identified' => false],
				],
			],
			'Empty matrix' => [
				null,
				[],
			],
		];
	}

	public function testGetIdentifiedMethodWithIdentifiedMethod(): void {
		$entity1 = $this->createIdentifyMethodEntity(1, 'email', 'user@example.com', '2024-01-14 10:00:00');
		$identifyMethod1 = $this->createMock(IIdentifyMethod::class);
		$identifyMethod1->method('getEntity')->willReturn($entity1);

		$entity2 = $this->createIdentifyMethodEntity(2, 'account', 'john', null);
		$identifyMethod2 = $this->createMock(IIdentifyMethod::class);
		$identifyMethod2->method('getEntity')->willReturn($entity2);

		$this->identifyMethodMapper
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturn([$entity1, $entity2]);

		// Mock the internal call to prevent real object instantiation
		$service = $this->getMockBuilder(IdentifyMethodService::class)
			->setConstructorArgs([
				$this->identifyMethodMapper,
				$this->l10n,
				$this->userManager,
				$this->account,
				$this->email,
				$this->signal,
				$this->sms,
				$this->telegram,
				$this->whatsapp,
				$this->whatsappbusiness,
				$this->xmpp,
				$this->subjectAlternativeNameService,
			])
			->onlyMethods(['getIdentifyMethodsFromSignRequestId'])
			->getMock();

		$matrix = [
			'email' => [$identifyMethod1],
			'account' => [$identifyMethod2],
		];

		$service->method('getIdentifyMethodsFromSignRequestId')
			->willReturn($matrix);

		$result = self::invokePrivate($service, 'getIdentifiedMethod', [1]);

		$this->assertNotNull($result);
		$this->assertEquals('email', $result->getEntity()->getIdentifierKey());
	}

	#[DataProvider('providerIdentifyMethodsSettings')]
	public function testGetIdentifyMethodsSettings(
		array $settingsData,
		bool $isTwofactorGatewayEnabled,
		?array $expectedSettings,
	): void {
		$methodName = $settingsData['name'];

		$this->assertObjectHasProperty($methodName, $this);
		$mock = $this->{$methodName};
		$mock->method('isTwofactorGatewayEnabled')->willReturn($isTwofactorGatewayEnabled);
		if ($isTwofactorGatewayEnabled) {
			$mock->method('getSettings')->willReturn($settingsData);
		}

		$result = $this->service->getIdentifyMethodsSettings();
		$byName = array_column($result, null, 'name');

		if ($expectedSettings === null) {
			$this->assertArrayNotHasKey($methodName, $byName);
		} else {
			$this->assertArrayHasKey($methodName, $byName);
			$this->assertEquals($expectedSettings, $byName[$methodName]);
		}
	}

	public static function providerIdentifyMethodsSettings(): array {
		$whatsappSettingsData = [
			'name' => 'whatsapp',
			'friendly_name' => 'WhatsApp',
			'enabled' => true,
			'mandatory' => true,
			'signatureMethods' => [
				'clickToSign' => ['name' => 'clickToSign', 'enabled' => false],
				'whatsappToken' => ['name' => 'whatsappToken', 'enabled' => true],
			],
			'test_url' => '/settings/user/security',
			'signatureMethodEnabled' => 'whatsappToken',
		];

		$smsSettingsData = [
			'name' => 'sms',
			'friendly_name' => 'SMS',
			'enabled' => true,
			'mandatory' => true,
			'signatureMethods' => [
				'clickToSign' => ['name' => 'clickToSign', 'enabled' => false],
				'smsToken' => ['name' => 'smsToken', 'enabled' => true],
			],
			'test_url' => '/settings/user/security',
			'signatureMethodEnabled' => 'smsToken',
		];

		$whatsappBusinessSettingsData = [
			'name' => 'whatsappbusiness',
			'friendly_name' => 'WhatsApp Business',
			'enabled' => true,
			'mandatory' => true,
			'signatureMethods' => [
				'clickToSign' => ['name' => 'clickToSign', 'enabled' => false],
				'whatsappToken' => ['name' => 'whatsappToken', 'enabled' => true],
			],
			'test_url' => '/settings/user/security',
			'signatureMethodEnabled' => 'whatsappToken',
		];

		return [
			'whatsapp twofactor enabled' => [
				$whatsappSettingsData,
				true,
				$whatsappSettingsData,
			],
			'whatsapp twofactor disabled' => [
				$whatsappSettingsData,
				false,
				null,
			],
			'whatsappbusiness twofactor enabled' => [
				$whatsappBusinessSettingsData,
				true,
				$whatsappBusinessSettingsData,
			],
			'whatsappbusiness twofactor disabled' => [
				$whatsappBusinessSettingsData,
				false,
				null,
			],
			'sms twofactor enabled' => [
				$smsSettingsData,
				true,
				$smsSettingsData,
			],
			'sms twofactor disabled' => [
				$smsSettingsData,
				false,
				null,
			],
		];
	}

	public function testSetAllEntityDataUsesIdentifyMethodsOnly(): void {
		$emailEntity = new IdentifyMethod();
		$emailMethod = $this->createMock(IIdentifyMethod::class);
		$emailMethod->method('getEntity')->willReturn($emailEntity);
		$emailMethod->expects($this->exactly(2))->method('validateToRequest');

		$service = $this->getMockBuilder(IdentifyMethodService::class)
			->setConstructorArgs([
				$this->identifyMethodMapper,
				$this->l10n,
				$this->userManager,
				$this->account,
				$this->email,
				$this->signal,
				$this->sms,
				$this->telegram,
				$this->whatsapp,
				$this->whatsappbusiness,
				$this->xmpp,
				$this->subjectAlternativeNameService,
			])
			->onlyMethods(['getInstanceOfIdentifyMethod'])
			->getMock();

		$expectedCalls = [
			['email', 'user@example.com'],
			['account', 'john'],
		];

		$service->expects($this->exactly(2))
			->method('getInstanceOfIdentifyMethod')
			->willReturnCallback(function (string $method, string $value) use ($emailMethod, &$expectedCalls): IIdentifyMethod {
				$expectedCall = array_shift($expectedCalls);
				$this->assertNotNull($expectedCall);
				[$expectedMethod, $expectedValue] = $expectedCall;
				$this->assertSame($expectedMethod, $method);
				$this->assertSame($expectedValue, $value);
				return $emailMethod;
			});

		$service->setAllEntityData([
			'identifyMethods' => [
				['method' => 'email', 'value' => 'user@example.com'],
				['method' => 'account', 'value' => 'john'],
			],
		]);

		$this->assertSame([], $expectedCalls);
	}

	public function testSetAllEntityDataSkipsMalformedIdentifyMethods(): void {
		$service = $this->getMockBuilder(IdentifyMethodService::class)
			->setConstructorArgs([
				$this->identifyMethodMapper,
				$this->l10n,
				$this->userManager,
				$this->account,
				$this->email,
				$this->signal,
				$this->sms,
				$this->telegram,
				$this->whatsapp,
				$this->whatsappbusiness,
				$this->xmpp,
				$this->subjectAlternativeNameService,
			])
			->onlyMethods(['getInstanceOfIdentifyMethod'])
			->getMock();

		$service->expects($this->never())
			->method('getInstanceOfIdentifyMethod');

		$service->setAllEntityData([
			'identifyMethods' => [
				['method' => 'email'],
				['value' => 'user@example.com'],
				'not-an-array',
			],
		]);
		$this->addToAssertionCount(1);
	}

	private function buildMatrix(array $methodsData): array {
		$matrix = [];

		foreach ($methodsData as $data) {
			$entity = $this->createIdentifyMethodEntity(
				count($matrix) + 1,
				$data['key'],
				$data['value'],
				$data['identified'] ? '2024-01-14 10:00:00' : null,
			);

			$identifyMethod = $this->createMock(IIdentifyMethod::class);
			$identifyMethod->method('getEntity')->willReturn($entity);

			$matrix[$data['key']][] = $identifyMethod;
		}

		return $matrix;
	}

	private function createIdentifyMethodEntity(
		int $id,
		string $key,
		string $value,
		?string $identifiedAt,
	): IdentifyMethod {
		$entity = new IdentifyMethod();
		$entity->setId($id);
		$entity->setIdentifierKey($key);
		$entity->setIdentifierValue($value);
		if ($identifiedAt) {
			$entity->setIdentifiedAtDate($identifiedAt);
		}

		return $entity;
	}

	public function testGetSignMethodsOfAccountBuildsTheApproverIdentityInMemory(): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('account');

		$password = $this->createMock(AbstractSignatureMethod::class);
		$password->method('isEnabled')->willReturn(true);
		$password->method('getName')->willReturn('password');
		$password->method('toArray')->willReturn(['label' => 'Certificate with password', 'name' => 'password', 'enabled' => true]);
		$password->expects($this->once())->method('setEntity')->with($entity);

		$clickToSign = $this->createMock(AbstractSignatureMethod::class);
		$clickToSign->method('isEnabled')->willReturn(false);
		$clickToSign->expects($this->never())->method('toArray');

		$this->account->method('getEntity')->willReturn($entity);
		$this->account->method('getSignatureMethods')->willReturn([$password, $clickToSign]);
		$this->identifyMethodMapper->expects($this->never())->method('insert');
		$this->identifyMethodMapper->expects($this->never())->method('update');

		$this->overwriteService(Account::class, $this->account);
		try {
			$result = $this->service->getSignMethodsOfAccount('approver');
		} finally {
			$this->restoreService(Account::class);
		}

		$this->assertSame(['password'], array_keys($result));
		$this->assertSame('approver', $entity->getIdentifierValue());
		$this->assertEmpty($entity->getSignRequestId());
		$this->assertSame([], self::invokePrivate($this->service, 'identifyMethods'), 'in-memory identity must not be registered for save()');
	}
}
