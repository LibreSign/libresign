<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\ValidateHelper;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\NotifyService;
use OCA\Libresign\Service\SignerIndexProvider;
use OCA\Libresign\Service\SignerNotificationPolicy;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotifyServiceTest extends TestCase {
	private const FILE_ID = 12;
	private const READY = 1;
	private const OTHER_READY = 2;
	private const DRAFT = 3;
	private const SIGNED = 4;
	private const ACCOUNT = 5;
	private const PHONE = 6;
	private const DRAFT_ACCOUNT = 7;

	/** @var string[] Identifiers of who was notified */
	private array $notified = [];
	private NotifyService $service;

	protected function setUp(): void {
		$signRequests = [
			self::READY => $this->signRequest(self::READY, SignRequestStatus::ABLE_TO_SIGN),
			self::OTHER_READY => $this->signRequest(self::OTHER_READY, SignRequestStatus::ABLE_TO_SIGN),
			self::DRAFT => $this->signRequest(self::DRAFT, SignRequestStatus::DRAFT),
			self::SIGNED => $this->signRequest(self::SIGNED, SignRequestStatus::SIGNED),
			self::ACCOUNT => $this->signRequest(self::ACCOUNT, SignRequestStatus::ABLE_TO_SIGN),
			self::PHONE => $this->signRequest(self::PHONE, SignRequestStatus::ABLE_TO_SIGN),
			self::DRAFT_ACCOUNT => $this->signRequest(self::DRAFT_ACCOUNT, SignRequestStatus::DRAFT),
		];
		$identifyMethods = [
			self::READY => ['email' => [$this->identifyMethod('email', 'ready@example.invalid')]],
			self::OTHER_READY => ['email' => [$this->identifyMethod('email', 'other@example.invalid')]],
			self::DRAFT => ['email' => [$this->identifyMethod('email', 'draft@example.invalid')]],
			self::SIGNED => ['email' => [$this->identifyMethod('email', 'signed@example.invalid')]],
			self::ACCOUNT => ['account' => [$this->identifyMethod('account', 'jane')]],
			self::PHONE => ['sms' => [$this->identifyMethod('sms', '+5521999999999')]],
			self::DRAFT_ACCOUNT => ['account' => [$this->identifyMethod('account', 'draftuser')]],
		];

		$signRequestMapper = $this->createStub(SignRequestMapper::class);
		$signRequestMapper->method('getByFileId')->willReturn(array_values($signRequests));
		$signRequestMapper->method('getByFileIdAndSignRequestId')
			->willReturnCallback(static fn (int $fileId, int $id): SignRequest => $signRequests[$id]);
		$identifyMethodService = $this->createStub(IdentifyMethodService::class);
		$identifyMethodService->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(static fn (int $id): array => $identifyMethods[$id]);
		$identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn($identifyMethods);
		$userSession = $this->createStub(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createStub(IUser::class));
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->service = new NotifyService(
			$this->createStub(ValidateHelper::class),
			$userSession,
			$signRequestMapper,
			$identifyMethodService,
			new SignerIndexProvider($identifyMethodService),
			new SignerNotificationPolicy(),
			$this->createStub(ITimeFactory::class),
			$this->createStub(IManager::class),
			$l10n,
		);
	}

	public static function selectedRecipients(): array {
		return [
			'one of the signers' => [
				[['email' => 'ready@example.invalid']],
				['ready@example.invalid'],
			],
			'two signers' => [
				[['email' => 'ready@example.invalid'], ['email' => 'other@example.invalid']],
				['ready@example.invalid', 'other@example.invalid'],
			],
			'an account by uid' => [
				[['uid' => 'jane']],
				['jane'],
			],
			'every identifier of the entry' => [
				[['email' => 'ready@example.invalid', 'uid' => 'jane', 'sms' => '+5521999999999']],
				['ready@example.invalid', 'jane', '+5521999999999'],
			],
		];
	}

	#[DataProvider('selectedRecipients')]
	public function testBulkNotifyReachesOnlyTheSelectedRecipients(array $signers, array $expected): void {
		$this->service->signers(self::FILE_ID, $signers);

		$this->assertSame($expected, $this->notified);
	}

	public static function refusedRecipients(): array {
		return [
			'nobody selected' => [[]],
			'signing order not reached yet' => [[['email' => 'draft@example.invalid']]],
			'already signed' => [[['email' => 'signed@example.invalid']]],
			'account that cannot sign now alongside a ready email' => [[['email' => 'ready@example.invalid', 'uid' => 'draftuser']]],
			'ready signer followed by one who cannot sign now' => [[['email' => 'ready@example.invalid'], ['email' => 'draft@example.invalid']]],
		];
	}

	#[DataProvider('refusedRecipients')]
	public function testRefusedBulkNotifyReachesNobody(array $signers): void {
		try {
			$this->service->signers(self::FILE_ID, $signers);
			$this->fail('The request must be refused');
		} catch (LibresignException) {
			$this->assertSame([], $this->notified);
		}
	}

	public function testNotifyOneSignerWhoCanSignNow(): void {
		$this->service->signer(self::FILE_ID, self::READY);

		$this->assertSame(['ready@example.invalid'], $this->notified);
	}

	public static function signersWhoCannotSignNow(): array {
		return [
			'signing order not reached yet' => [self::DRAFT],
			'already signed' => [self::SIGNED],
		];
	}

	#[DataProvider('signersWhoCannotSignNow')]
	public function testRefuseToNotifyOneSignerWhoCannotSignNow(int $signRequestId): void {
		try {
			$this->service->signer(self::FILE_ID, $signRequestId);
			$this->fail('The request must be refused');
		} catch (LibresignException) {
			$this->assertSame([], $this->notified);
		}
	}

	private function signRequest(int $id, SignRequestStatus $status): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId($id);
		$signRequest->setFileId(self::FILE_ID);
		$signRequest->setDisplayName('Signer ' . $id);
		$signRequest->setStatusEnum($status);
		if ($status === SignRequestStatus::SIGNED) {
			$signRequest->setSigned(new \DateTime());
		}
		return $signRequest;
	}

	private function identifyMethod(string $key, string $value): IIdentifyMethod {
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey($key);
		$entity->setIdentifierValue($value);
		$identifyMethod = $this->createStub(IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($entity);
		$identifyMethod->method('notify')->willReturnCallback(function () use ($value): bool {
			$this->notified[] = $value;
			return true;
		});
		return $identifyMethod;
	}
}
