<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod\SignatureMethod;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\AbstractIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\EmailToken;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\TokenService;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\IHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class EmailTokenTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IdentifyService&MockObject $identifyService;
	private TokenService&MockObject $tokenService;

	#[\Override]
	protected function setUp(): void {
		$identifyService = $this->getMockBuilder(IdentifyService::class)
			->disableOriginalConstructor()
			->onlyMethods(['getL10n', 'getSignRequestMapper', 'getHasher', 'getUserManager', 'save', 'isCodeAttemptRefused', 'isCodeRequestRefused', 'resetCodeAttempts'])
			->getMock();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
		$identifyService->method('getL10n')->willReturn($l10n);
		$this->identifyService = $identifyService;
		$this->tokenService = $this->createMock(TokenService::class);
	}

	private function getClass(): EmailToken {
		return new EmailToken(
			$this->identifyService,
			$this->tokenService,
		);
	}

	#[DataProvider('providerValidateEmail')]
	public function testValidateEmail(string $email, string $blurred, string $hash): void {
		$instance = $this->getClass();
		$identifyMethod = new IdentifyMethod();
		$entity['identifierKey'] = 'email';
		$entity['identifierValue'] = $email;
		$identifyMethod = $identifyMethod->fromParams($entity);
		$instance->setEntity($identifyMethod);
		$actual = $instance->toArray();

		$this->assertArrayHasKey('blurredEmail', $actual);
		$this->assertIsString($actual['blurredEmail']);
		$this->assertSame($blurred, $actual['blurredEmail']);

		$this->assertArrayHasKey('hashOfEmail', $actual);
		$this->assertIsString($actual['hashOfEmail']);
		$this->assertSame($hash, $actual['hashOfEmail']);
	}

	public static function providerValidateEmail(): array {
		return [
			['valid@domain.coop', 'val***@***.coop', md5('valid@domain.coop')],
			['valiD@Domain.coop', 'val***@***.coop', md5('valid@domain.coop')],
			['VALID@DOMAIN.COOP', 'val***@***.coop', md5('valid@domain.coop')],
		];
	}

	#[DataProvider('dataToArrayResolvesEmailByIdentifierKey')]
	public function testToArrayResolvesEmailByIdentifierKey(string $identifierKey, string $identifierValue, ?string $accountEmail, string $expectedIdentifyMethod, string $expectedEmail): void {
		$user = null;
		if ($accountEmail !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getEMailAddress')->willReturn($accountEmail);
		}
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->with($identifierValue)->willReturn($user);
		$this->identifyService->method('getUserManager')->willReturn($userManager);

		$instance = $this->getClass();
		$instance->setEntity((new IdentifyMethod())->fromParams([
			'identifierKey' => $identifierKey,
			'identifierValue' => $identifierValue,
		]));

		$actual = $instance->toArray();

		$this->assertSame($expectedIdentifyMethod, $actual['identifyMethod']);
		if ($expectedEmail === '') {
			$this->assertSame('', $actual['hashOfEmail']);
			$this->assertSame('', $actual['blurredEmail']);
			return;
		}
		$this->assertSame(md5($expectedEmail), $actual['hashOfEmail']);
		$this->assertNotSame('', $actual['blurredEmail']);
	}

	public static function dataToArrayResolvesEmailByIdentifierKey(): array {
		return [
			'emailToken uses the identifier value' => ['emailToken', 'Valid@Domain.coop', null, 'email', 'valid@domain.coop'],
			'account uses the email of the user' => ['account', 'joao', 'Joao@Domain.coop', 'account', 'joao@domain.coop'],
			'account without a user has no email' => ['account', 'ghost', null, 'account', ''],
			'unknown key has no email' => ['phone', '+5511999999999', null, 'phone', ''],
		];
	}

	#[DataProvider('providerToArrayWithValidData')]
	public function testToArrayWithValidData(array $entity, ?string $codeSentByUser, array $expected): void {
		$instance = $this->getClass();
		$identifyMethod = new IdentifyMethod();
		$entity['identifierKey'] = 'email';
		$entity['identifierValue'] = 'valid@domain.coop';
		$identifyMethod = $identifyMethod->fromParams($entity);
		$instance->setEntity($identifyMethod);
		$instance->setCodeSentByUser($codeSentByUser);

		$actual = $instance->toArray();

		$this->assertArrayHasKey('hashOfEmail', $actual);
		$this->assertEquals(md5(strtolower('valid@domain.coop')), $actual['hashOfEmail']);
		unset($actual['hashOfEmail']);

		$this->assertArrayHasKey('blurredEmail', $actual);
		$this->assertEquals('val***@***.coop', $actual['blurredEmail']);
		unset($actual['blurredEmail']);

		$this->assertArrayHasKey('label', $actual);
		$this->assertEquals('Email token', $actual['label']);
		unset($actual['label']);

		$this->assertArrayHasKey('identifyMethod', $actual);
		$this->assertEquals('email', $actual['identifyMethod']);
		unset($actual['identifyMethod']);

		$this->assertEquals($expected, $actual);
	}

	public static function providerToArrayWithValidData(): array {
		return [
			'case_01' => [['code' => null,     'identifiedAtDate' => null],         '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_02' => [['code' => null,     'identifiedAtDate' => null],         '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_03' => [['code' => null,     'identifiedAtDate' => null],         'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_04' => [['code' => null,     'identifiedAtDate' => ''],           '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_05' => [['code' => null,     'identifiedAtDate' => ''],           '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_06' => [['code' => null,     'identifiedAtDate' => ''],           'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_07' => [['code' => null,     'identifiedAtDate' => '0'],          '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_08' => [['code' => null,     'identifiedAtDate' => '0'],          '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_09' => [['code' => null,     'identifiedAtDate' => '0'],          'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_10' => [['code' => null,     'identifiedAtDate' => '2025-08-11'], '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_11' => [['code' => null,     'identifiedAtDate' => '2025-08-11'], '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_12' => [['code' => null,     'identifiedAtDate' => '2025-08-11'], 'abc', ['needCode' => true,  'hasConfirmCode' => false]],

			'case_13' => [['code' => '',       'identifiedAtDate' => null],         '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_14' => [['code' => '',       'identifiedAtDate' => null],         '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_15' => [['code' => '',       'identifiedAtDate' => null],         'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_16' => [['code' => '',       'identifiedAtDate' => ''],           '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_17' => [['code' => '',       'identifiedAtDate' => ''],           '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_18' => [['code' => '',       'identifiedAtDate' => ''],           'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_19' => [['code' => '',       'identifiedAtDate' => '0'],          '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_20' => [['code' => '',       'identifiedAtDate' => '0'],          '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_21' => [['code' => '',       'identifiedAtDate' => '0'],          'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_22' => [['code' => '',       'identifiedAtDate' => '2025-08-11'], '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_23' => [['code' => '',       'identifiedAtDate' => '2025-08-11'], '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_24' => [['code' => '',       'identifiedAtDate' => '2025-08-11'], 'abc', ['needCode' => true,  'hasConfirmCode' => false]],

			'case_25' => [['code' => '0',      'identifiedAtDate' => null],         '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_26' => [['code' => '0',      'identifiedAtDate' => null],         '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_27' => [['code' => '0',      'identifiedAtDate' => null],         'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_28' => [['code' => '0',      'identifiedAtDate' => ''],           '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_29' => [['code' => '0',      'identifiedAtDate' => ''],           '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_30' => [['code' => '0',      'identifiedAtDate' => ''],           'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_31' => [['code' => '0',      'identifiedAtDate' => '0'],          '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_32' => [['code' => '0',      'identifiedAtDate' => '0'],          '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_33' => [['code' => '0',      'identifiedAtDate' => '0'],          'abc', ['needCode' => true,  'hasConfirmCode' => false]],
			'case_34' => [['code' => '0',      'identifiedAtDate' => '2025-08-11'], '',    ['needCode' => true,  'hasConfirmCode' => false]],
			'case_35' => [['code' => '0',      'identifiedAtDate' => '2025-08-11'], '0',   ['needCode' => true,  'hasConfirmCode' => false]],
			'case_36' => [['code' => '0',      'identifiedAtDate' => '2025-08-11'], 'abc', ['needCode' => true,  'hasConfirmCode' => false]],

			'case_37' => [['code' => '123456', 'identifiedAtDate' => null],         '',    ['needCode' => true,  'hasConfirmCode' => true]],
			'case_38' => [['code' => '123456', 'identifiedAtDate' => null],         '0',   ['needCode' => true,  'hasConfirmCode' => true]],
			'case_39' => [['code' => '123456', 'identifiedAtDate' => null],         'abc', ['needCode' => true,  'hasConfirmCode' => true]],
			'case_40' => [['code' => '123456', 'identifiedAtDate' => ''],           '',    ['needCode' => true,  'hasConfirmCode' => true]],
			'case_41' => [['code' => '123456', 'identifiedAtDate' => ''],           '0',   ['needCode' => true,  'hasConfirmCode' => true]],
			'case_42' => [['code' => '123456', 'identifiedAtDate' => ''],           'abc', ['needCode' => true,  'hasConfirmCode' => true]],
			'case_43' => [['code' => '123456', 'identifiedAtDate' => '0'],          '',    ['needCode' => true,  'hasConfirmCode' => true]],
			'case_44' => [['code' => '123456', 'identifiedAtDate' => '0'],          '0',   ['needCode' => true,  'hasConfirmCode' => true]],
			'case_45' => [['code' => '123456', 'identifiedAtDate' => '0'],          'abc', ['needCode' => true,  'hasConfirmCode' => true]],
			'case_46' => [['code' => '123456', 'identifiedAtDate' => '2025-08-11'], '',    ['needCode' => true,  'hasConfirmCode' => true]],
			'case_47' => [['code' => '123456', 'identifiedAtDate' => '2025-08-11'], '0',   ['needCode' => true,  'hasConfirmCode' => true]],
			'case_48' => [['code' => '123456', 'identifiedAtDate' => '2025-08-11'], 'abc', ['needCode' => false, 'hasConfirmCode' => true]],
		];
	}

	public function testRequestCodeDoesNotAcceptCallerControlledDestination(): void {
		$method = new \ReflectionMethod(EmailToken::class, 'requestCode');

		$this->assertCount(0, $method->getParameters());
	}

	public function testRequestCodeUsesServerSideAccountEmail(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('account@example.test');

		$userManager = $this->createMock(IUserManager::class);
		$userManager->expects($this->once())
			->method('get')
			->with('joao')
			->willReturn($user);

		$this->identifyService
			->method('getUserManager')
			->willReturn($userManager);

		$signRequest = new SignRequest();
		$signRequest->setDisplayName('John Doe');

		$signRequestMapper = $this->createMock(SignRequestMapper::class);
		$signRequestMapper->expects($this->atLeastOnce())->method('getById')
			->with(171)
			->willReturn($signRequest);

		$this->identifyService
			->method('getSignRequestMapper')
			->willReturn($signRequestMapper);

		$this->tokenService->expects($this->once())
			->method('sendCodeByEmail')
			->with('account@example.test', 'John Doe')
			->willReturn('hashed-code');

		$instance = $this->getClass();

		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'account',
			'identifierValue' => 'joao',
			'signRequestId' => 171,
		]);

		$instance->setEntity($identifyMethod);

		$this->identifyService->expects($this->once())
			->method('save')
			->with($identifyMethod);

		$instance->requestCode();

		$this->assertSame('hashed-code', $identifyMethod->getCode());
	}

	public function testRequestCodeFailsClosedWhenAccountHasNoEmail(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn(null);

		$userManager = $this->createMock(IUserManager::class);
		$userManager->expects($this->once())
			->method('get')
			->with('joao')
			->willReturn($user);

		$this->identifyService
			->method('getUserManager')
			->willReturn($userManager);

		$this->tokenService->expects($this->never())
			->method('sendCodeByEmail');

		$instance = $this->getClass();

		$instance->setEntity(
			(new IdentifyMethod())->fromParams([
				'identifierKey' => 'account',
				'identifierValue' => 'joao',
				'signRequestId' => 171,
			])
		);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Unable to send verification code.');

		$instance->requestCode();
	}

	public function testRequestCodeSendsCodeAndPersistsHash(): void {
		$signRequest = new SignRequest();
		$signRequest->setDisplayName('John Doe');
		$signRequestMapper = $this->createMock(SignRequestMapper::class);
		$signRequestMapper->expects($this->atLeastOnce())->method('getById')
			->with(171)
			->willReturn($signRequest);
		$this->identifyService->method('getSignRequestMapper')->willReturn($signRequestMapper);
		$this->tokenService->expects($this->once())
			->method('sendCodeByEmail')
			->with('valid@domain.coop', 'John Doe')
			->willReturn('hashed-code');

		$instance = $this->getClass();
		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'valid@domain.coop',
			'signRequestId' => 171,
		]);
		$instance->setEntity($identifyMethod);
		$this->identifyService->expects($this->once())
			->method('save')
			->with($identifyMethod);

		$instance->requestCode();

		$this->assertSame('hashed-code', $identifyMethod->getCode());
	}

	public function testRequestCodeOmitsDisplayNameWhenEqualToIdentifier(): void {
		$signRequest = new SignRequest();
		$signRequest->setDisplayName('valid@domain.coop');
		$signRequestMapper = $this->createMock(SignRequestMapper::class);
		$signRequestMapper->expects($this->atLeastOnce())->method('getById')
			->with(171)
			->willReturn($signRequest);
		$this->identifyService->method('getSignRequestMapper')->willReturn($signRequestMapper);
		$this->tokenService->expects($this->once())
			->method('sendCodeByEmail')
			->with('valid@domain.coop', '')
			->willReturn('hashed-code');

		$instance = $this->getClass();
		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'valid@domain.coop',
			'signRequestId' => 171,
		]);
		$instance->setEntity($identifyMethod);

		$instance->requestCode();

		$this->assertSame('hashed-code', $identifyMethod->getCode());
	}

	public function testValidateToSignWithValidCodeDoesNotThrow(): void {
		$hasher = $this->createMock(IHasher::class);
		$hasher->expects($this->atLeastOnce())->method('verify')
			->with('123456', 'hashed-code')
			->willReturn(true);
		$this->identifyService->method('getHasher')->willReturn($hasher);

		$instance = $this->getClass();
		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'valid@domain.coop',
			'code' => 'hashed-code',
		]);
		$instance->setEntity($identifyMethod);
		$instance->setCodeSentByUser('123456');

		$instance->validateToSign();

		$this->addToAssertionCount(1);
	}

	public function testValidateToSignWithWrongCodeThrows(): void {
		$hasher = $this->createMock(IHasher::class);
		$hasher->expects($this->atLeastOnce())->method('verify')
			->with('654321', 'hashed-code')
			->willReturn(false);
		$this->identifyService->method('getHasher')->willReturn($hasher);

		$instance = $this->getClass();
		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'valid@domain.coop',
			'code' => 'hashed-code',
		]);
		$instance->setEntity($identifyMethod);
		$instance->setCodeSentByUser('654321');

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(AbstractIdentifyMethod::CODE_INVALID_TOKEN);

		$instance->validateToSign();
	}

	public function testValidateToSignThrowsWhenCodeWasSentWithoutBeingRequested(): void {
		$instance = $this->getClass();
		$identifyMethod = (new IdentifyMethod())->fromParams([
			'identifierKey' => 'email',
			'identifierValue' => 'valid@domain.coop',
		]);
		$instance->setEntity($identifyMethod);
		$instance->setCodeSentByUser('123456');

		$this->expectException(LibresignException::class);
		$this->expectExceptionCode(AbstractIdentifyMethod::CODE_INVALID_TOKEN);

		$instance->validateToSign();
	}
}
