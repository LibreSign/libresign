<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Activity;

use OCA\Libresign\Activity\Settings\FileSigned;
use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class FileSignedTest extends TestCase {
	private Stub $l10nMock;
	private \PHPUnit\Framework\MockObject\MockObject $signingRequestValidatorMock;
	private \PHPUnit\Framework\MockObject\MockObject $userSessionMock;

	protected function setUp(): void {
		$this->l10nMock = $this->createStub(IL10N::class);
		$this->signingRequestValidatorMock = $this->createMock(SigningRequestValidator::class);
		$this->userSessionMock = $this->createMock(IUserSession::class);
	}

	private function getClass(): FileSigned {
		return new FileSigned(
			$this->l10nMock,
			$this->signingRequestValidatorMock,
			$this->userSessionMock
		);
	}

	public function testGetIdentifier(): void {
		$this->assertSame(SignedEvent::FILE_SIGNED, $this->getClass()->getIdentifier());
	}

	public function testCanChangeNotificationSuccess(): void {
		$userMock = $this->createMock(IUser::class);
		$this->userSessionMock->method('getUser')->willReturn($userMock);
		$this->signingRequestValidatorMock->expects($this->atLeastOnce())->method('canRequestSign')->with($userMock);

		$this->assertTrue($this->getClass()->canChangeNotification());
	}

	public function testCanChangeNotificationFailure(): void {
		$userMock = $this->createStub(IUser::class);
		$this->userSessionMock->method('getUser')->willReturn($userMock);
		$this->signingRequestValidatorMock->method('canRequestSign')
			->willThrowException(new LibresignException());

		$this->assertFalse($this->getClass()->canChangeNotification());
	}

	public function testCanChangeMailSuccess(): void {
		$userMock = $this->createMock(IUser::class);
		$this->userSessionMock->method('getUser')->willReturn($userMock);
		$this->signingRequestValidatorMock->expects($this->atLeastOnce())->method('canRequestSign')->with($userMock);

		$this->assertTrue($this->getClass()->canChangeMail());
	}

	public function testCanChangeMailFailure(): void {
		$userMock = $this->createStub(IUser::class);
		$this->userSessionMock->method('getUser')->willReturn($userMock);
		$this->signingRequestValidatorMock->method('canRequestSign')
			->willThrowException(new LibresignException());

		$this->assertFalse($this->getClass()->canChangeMail());
	}
}
