<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signature;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignerIdentityTest extends TestCase {
	/** @return array<string, array{string, string, ?string, ?string}> */
	public static function invitations(): array {
		return [
			'account invited by user id' => ['account', 'signer', 'signer@example.org', 'signer@example.org'],
			'account invited by address' => ['account', 'signer@example.org', 'signer@example.org', 'signer@example.org'],
			'mixed-case account address' => ['account', 'Signer@Example.org', 'signer@example.org', 'signer@example.org'],
			'user id typed in another case' => ['account', 'Signer', 'signer@example.org', 'signer@example.org'],
			'another account' => ['account', 'someone', 'signer@example.org', null],
			'address of the account' => ['email', 'signer@example.org', 'signer@example.org', 'signer@example.org'],
			'email invitation that holds the user id' => ['email', 'signer', 'signer@example.org', 'signer@example.org'],
			'address of someone else' => ['email', 'invited@example.org', 'signer@example.org', 'invited@example.org'],
			'account without address' => ['email', 'invited@example.org', '', 'invited@example.org'],
			'nobody logged in' => ['email', 'invited@example.org', null, 'invited@example.org'],
			'phone' => ['sms', '+5521999999999', 'signer@example.org', null],
			'messenger' => ['telegram', '@signer', 'signer@example.org', null],
		];
	}

	#[DataProvider('invitations')]
	public function testTheEmailBelongsToTheInvitedSigner(string $methodName, string $invitedIdentity, ?string $accountEmail, ?string $expected): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue($invitedIdentity);
		$method = $this->createMock(IIdentifyMethod::class);
		$method->method('getName')->willReturn($methodName);
		$method->method('getEntity')->willReturn($entity);
		$methods = $this->createMock(IdentifyMethodService::class);
		$methods->method('getIdentifiedMethod')->with(171)->willReturn($method);

		self::assertSame($expected, $this->identity($methods, $accountEmail)->email([], $this->account($accountEmail), $this->signRequest()));
	}

	/** Nextcloud finds accounts by system address only, while the account reports its primary one. */
	public function testAnAccountInvitedByItsPrimaryEmailKeepsIt(): void {
		$identity = $this->identity($this->accountInvitation('primary@example.org'), 'primary@example.org', 'system@example.org');

		self::assertSame('primary@example.org', $identity->email([], $this->account('primary@example.org'), $this->signRequest()));
	}

	public function testASharedEmailDoesNotIdentifyTheAccount(): void {
		$identity = $this->identity($this->accountInvitation('shared@example.org'), 'shared@example.org', owners: 2);

		self::assertNull($identity->email([], $this->account('shared@example.org'), $this->signRequest()));
	}

	private function accountInvitation(string $identifier): IdentifyMethodService {
		$entity = new IdentifyMethod();
		$entity->setIdentifierValue($identifier);
		$method = $this->createMock(IIdentifyMethod::class);
		$method->method('getName')->willReturn('account');
		$method->method('getEntity')->willReturn($entity);
		$methods = $this->createMock(IdentifyMethodService::class);
		$methods->method('getIdentifiedMethod')->with(171)->willReturn($method);
		return $methods;
	}

	public function testARequestWithoutInvitationUsesTheAccount(): void {
		$methods = $this->createMock(IdentifyMethodService::class);
		$methods->method('getIdentifiedMethod')->willThrowException(new LibresignException('No invitation', 1));

		self::assertSame('signer@example.org', $this->identity($methods)->email([], $this->account('signer@example.org'), $this->signRequest()));
		self::assertSame('signer@example.org', $this->identity($methods)->email([], $this->account('signer@example.org'), null));
	}

	private function identity(IdentifyMethodService $methods, ?string $email = null, ?string $systemEmail = null, int $owners = 1): SignerIdentity {
		$systemEmail ??= $email;
		$users = $this->createMock(IUserManager::class);
		$users->method('search')->willReturn([]);
		$users->method('get')->willReturnCallback(fn (string $id): ?IUser => strtolower($id) === 'signer' ? $this->account($email) : null);
		$users->method('getByEmail')->willReturnCallback(fn (string $address): array => strtolower($address) === $systemEmail ? array_fill(0, $owners, $this->account($email)) : []);
		return new SignerIdentity($this->createMock(SubjectAlternativeNameService::class), $methods, new AccountResolver($users));
	}

	private function account(?string $email): ?IUser {
		if ($email === null) {
			return null;
		}
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('signer');
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	private function signRequest(): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId(171);
		return $signRequest;
	}
}
