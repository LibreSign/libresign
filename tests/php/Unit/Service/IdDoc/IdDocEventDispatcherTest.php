<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Service\IdDoc\IdDocEventDispatcher;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Notification\IdDocEventPayload;
use OCA\Libresign\Service\Notification\InAppChannel;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCA\Libresign\Service\NotificationDeliveryService;
use OCA\Libresign\Service\NotificationPreferenceResolver;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdDocEventDispatcherTest extends TestCase {
	#[DataProvider('recipients')]
	public function testDispatchesOnlyTheChannelsTheRecipientHasAndAllows(
		?string $uid,
		?string $email,
		array $expected,
		bool $emailOff = false,
		bool $inAppOff = false,
		bool $emailOffByAdmin = false,
	): void {
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setObject', 'setDateTime'] as $setter) {
			$notification->method($setter)->willReturnSelf();
		}
		$notification->expects($uid === null || $inAppOff ? $this->never() : $this->once())->method('setSubject')
			->with('identification_document_submitted', ['documentName' => 'rg.pdf'])->willReturnSelf();
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getDateTime')->willReturn(new \DateTime('2026-12-05T12:00:00Z'));
		$preferences = $this->createStub(NotificationPreferenceResolver::class);
		$preferences->method('isEmailNotificationDisabled')->willReturn($emailOff);
		$preferences->method('isInAppNotificationDisabled')->willReturn($inAppOff);
		$preferences->method('isEmailNotificationGloballyDisabled')->willReturn($emailOffByAdmin);
		$messages = [];
		$delivery = $this->createMock(NotificationDeliveryService::class);
		$delivery->method('dispatch')->willReturnCallback(function (NotificationMessage $message) use (&$messages): bool {
			$messages[] = $message;
			return true;
		});
		$document = new IdDocs();
		$document->setId(7);
		$file = new File();
		$file->setName('rg.pdf');
		$dispatcher = new IdDocEventDispatcher(
			$delivery, new MailChannel($this->createMock(MailService::class)),
			new InAppChannel($manager), $manager, $clock, $preferences,
		);

		$dispatcher->dispatch(IdDocEvent::Submitted, $document, $file, new SignRequest(), $uid, $email);

		$this->assertSame($expected, array_map(
			static fn (NotificationMessage $m): array => [$m->channel, $m->recipient], $messages,
		));
		foreach ($messages as $message) {
			$this->assertSame('id-doc-submitted:7', $message->sourceEventId);
			$this->assertSame('id_doc_submitted', $message->eventType);
			if ($message->channel === 'mail') {
				$this->assertEquals(new IdDocEventPayload($uid !== null, $uid), $message->payload);
			}
		}
	}

	public static function recipients(): array {
		return [
			'account with email' => ['aprov1', 'a@example.test', [['mail', 'a@example.test'], ['nextcloud', 'aprov1']]],
			'account without email' => ['aprov1', null, [['nextcloud', 'aprov1']]],
			'account with invalid email' => ['aprov1', 'nope', [['nextcloud', 'aprov1']]],
			'external signer' => [null, 'x@example.test', [['mail', 'x@example.test']]],
			'account that turned the email off' => ['aprov1', 'a@example.test', [['nextcloud', 'aprov1']], true],
			'account that turned the in-app notice off' => ['aprov1', 'a@example.test', [['mail', 'a@example.test']], false, true],
			'account that turned both off' => ['aprov1', 'a@example.test', [], true, true],
			'external signer with the email disabled by the administrator' => [null, 'x@example.test', [], false, false, true],
		];
	}
}
