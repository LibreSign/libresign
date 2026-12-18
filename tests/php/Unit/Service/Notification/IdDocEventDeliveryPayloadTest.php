<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Notification;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Notification\IdDocEventPayload;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\NotificationEnvelopeCodec;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdDocEventDeliveryPayloadTest extends TestCase {
	private function message(IdDocEvent $event): NotificationMessage {
		$file = new File();
		$file->setId(31);
		$file->setUuid('synthetic-file');
		$file->setName('rg.pdf');
		$file->setUserId('owner');
		$request = new SignRequest();
		$request->setId(42);
		$request->setFileId(31);
		$request->setUuid('synthetic-request');
		$request->setDisplayName('Signer');
		$request->setDescription('Private description');
		$request->setParticipantRole('signer');
		return new NotificationMessage(
			'event:7', $event->value, 'mail', $file, $request,
			'someone@example.test', new IdDocEventPayload(true, 'someone'),
		);
	}

	public static function events(): array {
		return ['submitted' => [IdDocEvent::Submitted], 'approved' => [IdDocEvent::Approved]];
	}

	#[DataProvider('events')]
	public function testQueuedMessageIsRestoredWithoutTheDescription(IdDocEvent $event): void {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => base64_encode($plain));
		$crypto->method('decrypt')->willReturnCallback(static fn (string $sealed): string => base64_decode($sealed, true));
		$codec = new NotificationEnvelopeCodec($crypto, $this->createMock(IManager::class));
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType($event->value);
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc(base64_encode('someone@example.test'));
		$delivery->setMessageEnc($codec->encode($this->message($event)));

		$restored = $codec->decode($delivery);

		$this->assertEquals(new IdDocEventPayload(true, 'someone'), $restored->payload);
		$this->assertNull($restored->signRequest->getDescription());
	}

	#[DataProvider('events')]
	public function testMailChannelSendsTheEventEmail(IdDocEvent $event): void {
		$message = $this->message($event);
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())->method('notifyIdentificationDocumentEvent')->with(
			$event, $message->signRequest, 'someone@example.test', $message->file, true, 'someone',
		);
		(new MailChannel($mail))->deliver($message);
	}
}
