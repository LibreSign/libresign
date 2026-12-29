<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\SignerNotificationPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignerNotificationPolicyTest extends \OCA\Libresign\Tests\Unit\TestCase {
	public function testReturnsErrorWhenSignerWasNotAssociated(): void {
		$policy = new SignerNotificationPolicy();

		$error = $policy->getValidationError(['email' => 'person@example.com'], []);

		$this->assertSame('not_requested', $error['code']);
		$this->assertSame(['person@example.com'], $error['params']);
	}

	public function testReturnsNullWhenSignerIsAssociatedAndNotSigned(): void {
		$policy = new SignerNotificationPolicy();
		$signRequest = $this->makeSignRequest('Jane Doe', null);
		$index = ['email:person@example.com' => [$signRequest]];

		$error = $policy->getValidationError(['email' => 'person@example.com'], $index);

		$this->assertNull($error);
	}

	public function testReturnsErrorWhenSignerAlreadySigned(): void {
		$policy = new SignerNotificationPolicy();
		$signRequest = $this->makeSignRequest('Jane Doe', new \DateTime('now'));
		$index = ['account:jane' => [$signRequest]];

		$error = $policy->getValidationError(['account' => 'jane'], $index);

		$this->assertSame('already_signed', $error['code']);
		$this->assertSame(['Jane Doe'], $error['params']);
	}

	public static function providerStatus(): array {
		return [
			'able to sign' => [SignRequestStatus::ABLE_TO_SIGN, null],
			'observer' => [SignRequestStatus::OBSERVING, null],
			'signing order not reached yet' => [SignRequestStatus::DRAFT, 'not_waiting'],
			'rejected' => [SignRequestStatus::REJECTED, 'not_waiting'],
		];
	}

	#[DataProvider('providerStatus')]
	public function testOnlyParticipantsWaitingForTheDocumentCanBeNotified(SignRequestStatus $status, ?string $expectedCode): void {
		$policy = new SignerNotificationPolicy();
		$signRequest = $this->makeSignRequest('Jane Doe', null, $status);
		$index = ['email:person@example.com' => [$signRequest]];

		$error = $policy->getValidationError(['email' => 'person@example.com'], $index);

		$this->assertSame($expectedCode, $error['code'] ?? null);
	}

	private function makeSignRequest(string $displayName, ?\DateTime $signed, SignRequestStatus $status = SignRequestStatus::ABLE_TO_SIGN): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setDisplayName($displayName);
		$signRequest->setStatusEnum($status);
		if ($signed instanceof \DateTime) {
			$signRequest->setSigned($signed);
		}
		return $signRequest;
	}
}
