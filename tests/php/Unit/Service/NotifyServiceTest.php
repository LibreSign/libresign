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
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\NotifyService;
use OCA\Libresign\Service\SignerIndexProvider;
use OCA\Libresign\Service\SignerNotificationPolicy;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotifyServiceTest extends TestCase {
	private SigningRequestValidator $validator;
	private SignRequestMapper $requests;
	private IdentifyMethodService $identifiers;
	private SignerIndexProvider $index;
	private NotifyService $service;

	protected function setUp(): void {
		$this->validator = $this->createMock(SigningRequestValidator::class);
		$this->requests = $this->createMock(SignRequestMapper::class);
		$this->identifiers = $this->createMock(IdentifyMethodService::class);
		$this->index = $this->createMock(SignerIndexProvider::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $message, array $params = []): string => vsprintf($message, $params));
		$this->service = new NotifyService(
			$this->validator, $this->createStub(FileInputValidator::class),
			$this->createStub(IdentityDocumentValidator::class), $session,
			$this->requests, $this->identifiers, $this->index,
			new SignerNotificationPolicy(),
			$this->createStub(ITimeFactory::class), $this->createStub(IManager::class), $l10n,
		);
	}

	private function request(int $status = 1): SignRequest {
		$request = new SignRequest();
		$request->setId(23);
		$request->setFileId(12);
		$request->setStatus($status);
		return $request;
	}

	public function testAuthorizationPrecedesSignerLookup(): void {
		$this->validator->method('iRequestedSignThisFile')
			->willThrowException(new LibresignException('not authorized'));
		$this->requests->expects($this->never())->method('getByFileIdAndSignRequestId');
		$this->expectException(LibresignException::class);
		$this->service->signer(12, 23);
	}

	public function testCompletedOrDraftRequestsCannotReceiveManualReminders(): void {
		foreach ([SignRequestStatus::SIGNED, SignRequestStatus::REJECTED, SignRequestStatus::DRAFT] as $status) {
			$requests = $this->createMock(SignRequestMapper::class);
			$requests->method('getByFileIdAndSignRequestId')->willReturn($this->request($status->value));
			$identifiers = $this->createMock(IdentifyMethodService::class);
			$identifiers->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');
			$service = $this->serviceFor($requests, $identifiers);
			try {
				$service->signer(12, 23);
				$this->fail('A completed or draft request must not be notified');
			} catch (LibresignException $e) {
				$this->assertStringContainsString('not waiting', $e->getMessage());
			}
		}
	}

	private function serviceFor(SignRequestMapper $mapper, IdentifyMethodService $identifiers): NotifyService {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $message): string => $message);
		return new NotifyService(
			$this->createStub(SigningRequestValidator::class),
			$this->createStub(FileInputValidator::class),
			$this->createStub(IdentityDocumentValidator::class),
			$session, $mapper, $identifiers, $this->createStub(SignerIndexProvider::class),
			$this->createStub(SignerNotificationPolicy::class),
			$this->createStub(ITimeFactory::class), $this->createStub(IManager::class), $l10n,
		);
	}

	public function testBulkNotifyOnlySelectedRecipient(): void {
		$request = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$this->requests->method('getByFileId')->willReturn([$request]);
		$this->index->method('build')->willReturn(['email:selected@example.invalid' => [$request]]);
		$first = new IdentifyMethod();
		$first->setIdentifierKey('email');
		$first->setIdentifierValue('selected@example.invalid');
		$other = new IdentifyMethod();
		$other->setIdentifierKey('email');
		$other->setIdentifierValue('other@example.invalid');
		$selected = $this->createMock(IIdentifyMethod::class);
		$selected->method('getEntity')->willReturn($first);
		$selected->expects($this->once())->method('notify')->with($this->callback(
			static fn (string $eventId): bool => str_starts_with($eventId, 'manual:')
		))->willReturn(true);
		$unselected = $this->createMock(IIdentifyMethod::class);
		$unselected->method('getEntity')->willReturn($other);
		$unselected->expects($this->never())->method('notify');
		$this->identifiers->method('getIdentifyMethodsFromSignRequestId')->willReturn([
			'email' => [$selected, $unselected],
		]);
		$this->service->signers(12, [['email' => 'selected@example.invalid']]);
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function phoneOnlyEntries(): array {
		return [
			'sign request ID' => [['signRequestId' => 24]],
			'sign request ID sent as text' => [['signRequestId' => '24']],
			'sign request ID with a leading zero' => [['signRequestId' => '024']],
			'sign request ID takes precedence over the email' => [['signRequestId' => 24, 'email' => 'other@example.invalid']],
		];
	}

	#[DataProvider('phoneOnlyEntries')]
	public function testBulkNotifyReachesASignerIdentifiedOnlyByPhone(array $entry): void {
		$byEmail = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$byPhone = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$byPhone->setId(24);
		$this->requests->method('getByFileId')->willReturn([$byEmail, $byPhone]);
		$this->index->method('build')->willReturn([
			'signRequestId:23' => [$byEmail],
			'email:other@example.invalid' => [$byEmail],
			'signRequestId:24' => [$byPhone],
			'sms:+5521999999999' => [$byPhone],
		]);
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('sms');
		$entity->setIdentifierValue('+5521999999999');
		$sms = $this->createMock(IIdentifyMethod::class);
		$sms->method('getEntity')->willReturn($entity);
		$sms->expects($this->once())->method('notify')->willReturn(true);
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('email');
		$entity->setIdentifierValue('other@example.invalid');
		$email = $this->createMock(IIdentifyMethod::class);
		$email->method('getEntity')->willReturn($entity);
		$email->expects($this->never())->method('notify');
		$this->identifiers->method('getIdentifyMethodsFromSignRequestId')->willReturnMap([
			[23, ['email' => [$email]]],
			[24, ['sms' => [$sms]]],
		]);

		$this->service->signers(12, [$entry]);
	}

	public function testBulkNotifyUsesEveryIdentifierOfTheEntry(): void {
		$requests = [];
		$methods = [];
		$index = [];
		foreach ([23 => ['email', 'able@example.invalid'], 24 => ['sms', '+5521999999999'], 25 => ['account', 'alex']] as $id => [$key, $value]) {
			$request = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
			$request->setId($id);
			$requests[] = $request;
			$index[$key . ':' . $value] = [$request];
			$entity = new IdentifyMethod();
			$entity->setIdentifierKey($key);
			$entity->setIdentifierValue($value);
			$method = $this->createMock(IIdentifyMethod::class);
			$method->method('getEntity')->willReturn($entity);
			$method->expects($this->once())->method('notify')->willReturn(true);
			$methods[] = [$id, [$key => [$method]]];
		}
		$this->requests->method('getByFileId')->willReturn($requests);
		$this->index->method('build')->willReturn($index);
		$this->identifiers->method('getIdentifyMethodsFromSignRequestId')->willReturnMap($methods);

		$this->service->signers(12, [['email' => 'able@example.invalid', 'sms' => '+5521999999999', 'uid' => 'alex']]);
	}

	public static function blockedRecipients(): array {
		return [
			'draft by UID alongside a ready email' => [SignRequestStatus::DRAFT, ['email' => 'able@example.invalid', 'uid' => 'draftuser']],
			'draft by email' => [SignRequestStatus::DRAFT, ['email' => 'alex@example.invalid']],
			'rejected by email' => [SignRequestStatus::REJECTED, ['email' => 'alex@example.invalid']],
			'draft by sign request ID' => [SignRequestStatus::DRAFT, ['signRequestId' => 24]],
		];
	}

	#[DataProvider('blockedRecipients')]
	public function testBulkNotifyChecksEveryRecipientBeforeSending(SignRequestStatus $status, array $entry): void {
		$ready = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$blocked = $this->request($status->value);
		$blocked->setId(24);
		$blocked->setDisplayName('Alex');
		$this->requests->method('getByFileId')->willReturn([$ready, $blocked]);
		$this->index->method('build')->willReturn([
			'email:able@example.invalid' => [$ready],
			'account:draftuser' => [$blocked],
			'signRequestId:24' => [$blocked],
			'email:alex@example.invalid' => [$blocked],
		]);
		$this->identifiers->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('This participant is not waiting for a notification');
		$this->service->signers(12, [$entry]);
	}

	public function testBlockedSecondRecipientPreventsBothNotifications(): void {
		$ready = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$blocked = $this->request(SignRequestStatus::DRAFT->value);
		$blocked->setId(24);
		$this->requests->method('getByFileId')->willReturn([$ready, $blocked]);
		$this->index->method('build')->willReturn([
			'email:able@example.invalid' => [$ready],
			'email:alex@example.invalid' => [$blocked],
		]);
		$methods = [];
		foreach ([23 => 'able@example.invalid', 24 => 'alex@example.invalid'] as $id => $email) {
			$entity = new IdentifyMethod();
			$entity->setIdentifierKey('email');
			$entity->setIdentifierValue($email);
			$method = $this->createMock(IIdentifyMethod::class);
			$method->method('getEntity')->willReturn($entity);
			$method->expects($this->never())->method('notify');
			$methods[$id] = ['email' => [$method]];
		}
		$this->identifiers->method('getIdentifyMethodsFromSignRequestId')->willReturnCallback(
			static fn (int $id): array => $methods[$id],
		);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('This participant is not waiting for a notification');
		$this->service->signers(12, [['email' => 'able@example.invalid'], ['email' => 'alex@example.invalid']]);
	}

	public function testSignRequestIdOfAnotherFileBlocksTheWholeBatch(): void {
		$ready = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$this->requests->method('getByFileId')->with(12)->willReturn([$ready]);
		$this->index->method('build')->with([$ready])->willReturn(['signRequestId:23' => [$ready]]);
		$this->identifiers->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->expectException(LibresignException::class);
		$this->service->signers(12, [['signRequestId' => 23], ['signRequestId' => 99]]);
	}

	/** @return array<string, array{mixed}> */
	public static function invalidSignRequestIds(): array {
		return [
			'boolean' => [true],
			'decimal' => [1.0],
			'text' => ['1abc'],
			'empty text' => [''],
			'list' => [[1]],
		];
	}

	#[DataProvider('invalidSignRequestIds')]
	public function testInvalidSignRequestIdDoesNotFallBackToAnotherSelector(mixed $signRequestId): void {
		$ready = $this->request(SignRequestStatus::ABLE_TO_SIGN->value);
		$ready->setId(1);
		$this->requests->method('getByFileId')->willReturn([$ready]);
		$this->index->method('build')->willReturn([
			'signRequestId:1' => [$ready],
			'email:able@example.invalid' => [$ready],
		]);
		$this->identifiers->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');

		$this->expectException(LibresignException::class);
		$this->service->signers(12, [['signRequestId' => $signRequestId, 'email' => 'able@example.invalid']]);
	}

	public function testInvalidManualRequestIdDoesNotNotify(): void {
		$this->requests->method('getByFileIdAndSignRequestId')
			->willReturn($this->request(SignRequestStatus::ABLE_TO_SIGN->value));
		$this->identifiers->expects($this->never())->method('getIdentifyMethodsFromSignRequestId');
		$this->expectException(LibresignException::class);
		$this->service->signer(12, 23, 'invalid');
	}

	public function testManualRequestIdIsReusedForTheSameAttempt(): void {
		$this->requests->method('getByFileIdAndSignRequestId')
			->willReturn($this->request(SignRequestStatus::ABLE_TO_SIGN->value));
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey('email');
		$entity->setIdentifierValue('synthetic@example.invalid');
		$method = $this->createMock(IIdentifyMethod::class);
		$method->method('getEntity')->willReturn($entity);
		$method->expects($this->once())->method('notify')
			->with('manual:' . str_repeat('a', 32))->willReturn(true);
		$this->identifiers->method('getIdentifyMethodsFromSignRequestId')->willReturn(['email' => [$method]]);
		$this->service->signer(12, 23, str_repeat('a', 32));
	}

	public function testEmptyBulkRequestCannotNotifyEveryone(): void {
		$this->requests->expects($this->never())->method('getByFileId');
		$this->expectException(LibresignException::class);
		$this->service->signers(12, []);
	}
}
