<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\Account;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class AccountTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IdentifyService&MockObject $identifyService;
	private IUserManager&MockObject $userManager;
	private IUserSession&MockObject $userSession;
	private IURLGenerator&Stub $urlGenerator;
	private LoggerInterface&Stub $logger;

	#[\Override]
	protected function setUp(): void {
		$this->identifyService = $this->createMock(IdentifyService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->urlGenerator = $this->createStub(IURLGenerator::class);
		$this->logger = $this->createStub(LoggerInterface::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
		$this->identifyService->method('getL10n')->willReturn($l10n);
		$this->identifyService->method('getAppConfig')->willReturn($this->getMockAppConfig());
	}

	private function getClass(): Account {
		return new Account(
			$this->identifyService,
			new AccountResolver($this->userManager),
			$this->userSession,
			$this->urlGenerator,
			$this->logger,
		);
	}

	public function testValidateToRequestThrowsWhenUserNotFound(): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('nonexistent_user');

		// Mock userManager to return null for get()/getByEmail()/search()
		$this->userManager->expects($this->atLeastOnce())->method('get')->with('nonexistent_user')->willReturn(null);
		$this->userManager->expects($this->atLeastOnce())->method('getByEmail')->with('nonexistent_user')->willReturn([]);
		$this->userManager->expects($this->atLeastOnce())->method('search')->with('nonexistent_user')->willReturn([]);

		$account = $this->getClass();
		$account->setEntity($entity);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessageMatches('/.*Invalid user.*/');

		$account->validateToRequest();
	}

	public function testValidateToRequestThrowsWhenEmailMatchesMultipleAccounts(): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('shared@example.com');

		$first = $this->createMock(IUser::class);
		$first->method('getUID')->willReturn('signer1');
		$second = $this->createMock(IUser::class);
		$second->method('getUID')->willReturn('signer2');

		$this->userManager->expects($this->atLeastOnce())->method('get')->with('shared@example.com')->willReturn(null);
		$this->userManager->expects($this->atLeastOnce())->method('getByEmail')->with('shared@example.com')->willReturn([$first, $second]);

		$account = $this->getClass();
		$account->setEntity($entity);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessageMatches('/.*Invalid user.*/');

		$account->validateToRequest();
	}

	/** @return array<string, array{string, ?string, list<string>, string, bool}> */
	public static function accountOwnershipCases(): array {
		return [
			'same uid' => ['alice', 'alice', [], 'alice', true],
			'uid of another account' => ['alice', 'alice', [], 'bob', false],
			'uid that differs only by case' => ['Alice', 'Alice', [], 'alice', false],
			'unique email of the account' => ['alice@example.org', null, ['alice'], 'alice', true],
			'unique email of another account' => ['alice@example.org', null, ['alice'], 'bob', false],
			'email shared by two accounts' => ['shared@example.org', null, ['alice', 'bob'], 'alice', false],
			'unique email that the backend also accepts as uid' => ['alice@example.org', 'alice', ['alice'], 'alice', true],
			'shared email that the backend also accepts as uid' => ['shared@example.org', 'alice', ['alice', 'bob'], 'alice', false],
			'uid of an account that is the email of another' => ['bob@example.org', 'bob@example.org', ['bob'], 'bob', false],
			'account whose uid is the email of another' => ['bob@example.org', 'bob@example.org', ['bob'], 'bob@example.org', true],
			'unknown account' => ['ghost@example.org', null, [], 'alice', false],
		];
	}

	/** @param list<string> $accountIdsWithEmail */
	#[DataProvider('accountOwnershipCases')]
	public function testBelongsToTheResolvedAccountOnly(
		string $identifier,
		?string $accountId,
		array $accountIdsWithEmail,
		string $candidateId,
		bool $expected,
	): void {
		$this->userManager->expects($this->atLeastOnce())->method('get')->with($identifier)
			->willReturn($accountId === null ? null : $this->userWithId($accountId));
		$this->userManager->method('getByEmail')->with($identifier)
			->willReturn(array_map($this->userWithId(...), $accountIdsWithEmail));
		$this->userManager->method('search')->with($identifier)->willReturn([]);
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue($identifier);
		$account = $this->getClass();
		$account->setEntity($entity);

		self::assertSame($expected, $account->belongsTo($this->userWithId($candidateId)));
	}

	private function userWithId(string $userId): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		return $user;
	}

	public function testAuthenticatedUserIsTheSignerRejectsUidThatDiffersOnlyByCase(): void {
		$signer = $this->createMock(IUser::class);
		$signer->method('getUID')->willReturn('Alice');

		$session = $this->createMock(IUser::class);
		$session->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($session);

		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('Alice');
		$entity->setSignRequestId(1);

		$account = $this->getClass();
		$account->setEntity($entity);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessageMatches('/.*Invalid user.*/');

		$method = new \ReflectionMethod(Account::class, 'authenticatedUserIsTheSigner');
		$method->invoke($account, $signer);
	}

	public function testValidateToRequestDoesNotResolveCaseVariantUidFromSearch(): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('Alice');

		$caseVariant = $this->createMock(IUser::class);
		$caseVariant->method('getUID')->willReturn('alice');

		$this->userManager->expects($this->atLeastOnce())->method('get')->with('Alice')->willReturn(null);
		$this->userManager->expects($this->atLeastOnce())->method('getByEmail')->with('Alice')->willReturn([]);
		$this->userManager->expects($this->atLeastOnce())->method('search')->with('Alice')->willReturn([$caseVariant]);

		$account = $this->getClass();
		$account->setEntity($entity);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessageMatches('/.*Invalid user.*/');

		$account->validateToRequest();
	}

	public function testAuthenticatedUserIsTheSignerRejectsSharedEmailDifferentUid(): void {
		$signer = $this->createMock(IUser::class);
		$signer->method('getUID')->willReturn('signer1');
		$signer->method('getEMailAddress')->willReturn('shared@example.com');

		$session = $this->createMock(IUser::class);
		$session->method('getUID')->willReturn('signer2');
		$session->method('getEMailAddress')->willReturn('shared@example.com');
		$this->userSession->method('getUser')->willReturn($session);

		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('signer1');
		$entity->setSignRequestId(1);

		$account = $this->getClass();
		$account->setEntity($entity);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessageMatches('/.*Invalid user.*/');

		$method = new \ReflectionMethod(Account::class, 'authenticatedUserIsTheSigner');
		$method->invoke($account, $signer);
	}

	#[DataProvider('providerValidateToRequestEmailToken')]
	public function testValidateToRequestWithEmailToken(string $userEmail, ?string $expectedException, ?string $expectedMessage): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('valid_user');

		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn($userEmail);

		// Mock userManager to return user directly (found by username/id)
		$this->userManager->expects($this->atLeastOnce())->method('get')->with('valid_user')->willReturn($user);
		$this->userManager->method('getByEmail')->willReturn([]);

		$signatureMethod = $this->createSignatureMethod(ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN, true);
		$account = $this->createAccountWithMockSignatureMethods([$signatureMethod]);
		$account->setEntity($entity);

		if ($expectedException) {
			$this->expectException($expectedException);
			if ($expectedMessage) {
				$this->expectExceptionMessage($expectedMessage);
			}
		}

		$account->validateToRequest();

		if (!$expectedException) {
			$this->assertTrue(true);
		}
	}

	public static function providerValidateToRequestEmailToken(): array {
		return [
			'Valid email' => [
				'userEmail' => 'user@example.com',
				'expectedException' => null,
				'expectedMessage' => null,
			],
			'Empty email' => [
				'userEmail' => '',
				'expectedException' => LibresignException::class,
				'expectedMessage' => 'Signer without valid email address',
			],
			'Invalid email' => [
				'userEmail' => 'invalid-email',
				'expectedException' => LibresignException::class,
				'expectedMessage' => 'Signer without valid email address',
			],
		];
	}

	#[DataProvider('providerValidateToRequestSuccess')]
	public function testValidateToRequestSuccess(array $signatureMethods): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue('valid_user');

		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('user@example.com');

		// Mock userManager to return user directly (found by username/id)
		$this->userManager->expects($this->atLeastOnce())->method('get')->with('valid_user')->willReturn($user);
		$this->userManager->method('getByEmail')->willReturn([]);

		$signatureMethodMocks = [];
		foreach ($signatureMethods as $methodConfig) {
			$signatureMethodMocks[] = $this->createSignatureMethod($methodConfig['name'], $methodConfig['enabled']);
		}

		$account = $this->createAccountWithMockSignatureMethods($signatureMethodMocks);
		$account->setEntity($entity);

		$account->validateToRequest();

		$this->assertTrue(true);
	}

	public static function providerValidateToRequestSuccess(): array {
		return [
			'No signature methods' => [
				'signatureMethods' => [],
			],
			'Email token method disabled' => [
				'signatureMethods' => [
					['name' => ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN, 'enabled' => false],
				],
			],
			'Click to sign enabled' => [
				'signatureMethods' => [
					['name' => ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN, 'enabled' => true],
				],
			],
		];
	}

	public function testGetSettingsDisablesAccountWhenAnotherMethodIsEnabled(): void {
		$this->identifyService
			->expects($this->exactly(2))
			->method('getSavedSettings')
			->willReturn([
				[
					'name' => 'email',
					'enabled' => true,
					'mandatory' => true,
					'signatureMethods' => [
						'emailToken' => ['enabled' => true],
					],
				],
			]);

		$settings = $this->getClass()->getSettings();

		$this->assertFalse($settings['enabled']);
	}

	private function createSignatureMethod(string $name, bool $enabled): ISignatureMethod {
		return new class($name, $enabled) implements ISignatureMethod {
			public function __construct(
				private string $name,
				private bool $enabled,
			) {
			}

			public function getName(): string {
				return $this->name;
			}

			public function enable(): void {
				$this->enabled = true;
			}

			public function isEnabled(): bool {
				return $this->enabled;
			}

			public function toArray(): array {
				return ['name' => $this->name, 'enabled' => $this->enabled];
			}
		};
	}

	private function createAccountWithMockSignatureMethods(array $signatureMethods): Account {
		return new class($this->identifyService, new AccountResolver($this->userManager), $this->userSession, $this->urlGenerator, $this->logger, $signatureMethods) extends Account {
			public function __construct(
				IdentifyService $identifyService,
				AccountResolver $accountResolver,
				IUserSession $userSession,
				IURLGenerator $urlGenerator,
				LoggerInterface $logger,
				private array $mockSignatureMethods,
			) {
				parent::__construct(
					$identifyService,
					$accountResolver,
					$userSession,
					$urlGenerator,
					$logger,
				);
			}

			public function getSignatureMethods(): array {
				return $this->mockSignatureMethods;
			}
		};
	}
}
