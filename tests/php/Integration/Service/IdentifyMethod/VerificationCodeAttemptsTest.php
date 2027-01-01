<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\IdentifyMethod;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\EmailToken;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\TokenService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IDBConnection;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A verification code is short, so what protects it is the limit of attempts.
 */
#[Group('DB')]
final class VerificationCodeAttemptsTest extends TestCase {
	private const string FIRST_CODE = '123456';
	private const string SECOND_CODE = '654321';
	private const string WRONG_CODE = '000000';

	private SignRequest $signRequest;
	private int $identifyMethodId;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$signRequest = new SignRequest();
		$signRequest->setFileId(0);
		$signRequest->setUuid('5e8c4b0e-1f0a-4c56-9a53-0f3f6f3c1a11');
		$signRequest->setDisplayName('Signer');
		$signRequest->setCreatedAt(new \DateTime());
		$this->signRequest = Server::get(SignRequestMapper::class)->insert($signRequest);

		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setSignRequestId($this->signRequest->getId());
		$identifyMethod->setIdentifierKey('email');
		$identifyMethod->setIdentifierValue('signer@test.coop');
		$identifyMethod->setMandatory(1);
		$identifyMethod->setCode(Server::get(IHasher::class)->hash(self::FIRST_CODE));
		$this->identifyMethodId = Server::get(IdentifyMethodMapper::class)->insert($identifyMethod)->getId();
	}

	#[\Override]
	public function tearDown(): void {
		Server::get(IdentifyMethodMapper::class)->deleteBySignRequestId($this->signRequest->getId());
		Server::get(SignRequestMapper::class)->delete($this->signRequest);
		parent::tearDown();
	}

	public static function wrongAttemptsBeforeTheRightCode(): array {
		return [
			'no mistake' => [0, true],
			'last attempt allowed' => [4, true],
			'limit reached' => [5, false],
			'above the limit' => [7, false],
		];
	}

	#[DataProvider('wrongAttemptsBeforeTheRightCode')]
	public function testRightCodeIsOnlyAcceptedWithinTheLimit(int $wrongAttempts, bool $accepted): void {
		$this->tryWrongCode($wrongAttempts);

		$this->assertSame($accepted, $this->isAccepted(self::FIRST_CODE));
	}

	public function testRightCodeClearsTheMistakes(): void {
		$this->tryWrongCode(4);
		$this->assertTrue($this->isAccepted(self::FIRST_CODE));
		$this->tryWrongCode(4);

		$this->assertTrue($this->isAccepted(self::FIRST_CODE));
	}

	public function testTimeAloneDoesNotAllowMoreAttemptsWithTheSameCode(): void {
		$this->tryWrongCode(5);
		$this->ageLastAttempt();

		$this->assertFalse($this->isAccepted(self::FIRST_CODE));
	}

	public function testNewCodeIsRefusedRightAfterTheLimit(): void {
		$this->tryWrongCode(5);

		try {
			$this->emailToken()->requestCode();
			$this->fail('A new code would give more attempts');
		} catch (LibresignException) {
			$this->assertFalse($this->isAccepted(self::SECOND_CODE));
		}
	}

	public function testNewCodeDoesNotGiveMoreAttemptsBeforeTheInterval(): void {
		$this->tryWrongCode(4);
		$this->emailToken()->requestCode();
		$this->tryWrongCode(1);

		$this->assertFalse($this->isAccepted(self::SECOND_CODE));
	}

	public function testNewCodeIsAcceptedAfterTheInterval(): void {
		$this->tryWrongCode(5);
		$this->ageLastAttempt();
		$this->emailToken()->requestCode();

		$this->assertTrue($this->isAccepted(self::SECOND_CODE));
	}

	private function tryWrongCode(int $times): void {
		for ($i = 0; $i < $times; $i++) {
			$this->assertFalse($this->isAccepted(self::WRONG_CODE));
		}
	}

	private function isAccepted(string $code): bool {
		$emailToken = $this->emailToken();
		$emailToken->setCodeSentByUser($code);
		try {
			$emailToken->validateToSign();
			return true;
		} catch (LibresignException) {
			return false;
		}
	}

	/** Every request loads the data again, as it happens in different requests. */
	private function emailToken(): EmailToken {
		$tokenService = $this->createStub(TokenService::class);
		$tokenService->method('sendCodeByEmail')->willReturn(Server::get(IHasher::class)->hash(self::SECOND_CODE));
		$emailToken = new EmailToken(Server::get(IdentifyService::class), $tokenService);
		$emailToken->setEntity((new IdentifyMethodMapper(Server::get(IDBConnection::class)))
			->getIdentifyMethodsFromSignRequestId($this->signRequest->getId())[0]);
		return $emailToken;
	}

	private function ageLastAttempt(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_identify_method')
			->set('code_attempt_at', $qb->createNamedParameter('2020-01-01 00:00:00'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->identifyMethodId)))
			->executeStatement();
	}
}
