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
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignerIdentityTest extends TestCase {
	/** @return array<string, array{string, string, ?string, ?string}> */
	public static function invitations(): array {
		return [
			'account invited by user id' => ['account', 'signer', 'signer@example.org', 'signer@example.org'],
			'account invited by address' => ['account', 'signer@example.org', 'signer@example.org', 'signer@example.org'],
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

		self::assertSame($expected, $this->identity($methods)->email([], $this->account($accountEmail), $this->signRequest()));
	}

	public function testARequestWithoutInvitationUsesTheAccount(): void {
		$methods = $this->createMock(IdentifyMethodService::class);
		$methods->method('getIdentifiedMethod')->willThrowException(new LibresignException('No invitation', 1));

		self::assertSame('signer@example.org', $this->identity($methods)->email([], $this->account('signer@example.org'), $this->signRequest()));
		self::assertSame('signer@example.org', $this->identity($methods)->email([], $this->account('signer@example.org'), null));
	}

	private function identity(IdentifyMethodService $methods): SignerIdentity {
		return new SignerIdentity($this->createMock(SubjectAlternativeNameService::class), $methods);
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
