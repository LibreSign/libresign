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
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\Notification\DataPayload;
use OCA\Libresign\Service\Notification\GatewayPayload;
use OCA\Libresign\Service\Notification\IdDocRejectionPayload;
use OCA\Libresign\Service\Notification\InAppPayload;
use OCA\Libresign\Service\Notification\MailPayload;
use OCA\Libresign\Service\Notification\NotificationEnvelopeCodec;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCA\Libresign\Service\SignRequest\SignerLanguageService;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

final class NotificationEnvelopeCodecTest extends TestCase {
	private function codec(): NotificationEnvelopeCodec {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => 'sealed:' . base64_encode($plain));
		$crypto->method('decrypt')->willReturnCallback(static fn (string $sealed): string => base64_decode(substr($sealed, 7), true));
		return new NotificationEnvelopeCodec($crypto, $this->createMock(IManager::class));
	}

	private function message(): NotificationMessage {
		$file = new File();
		$file->setId(31);
		$file->setUuid('synthetic-file');
		$file->setName('Contract');
		$file->setUserId('owner');
		$file->setNodeId(99);

		$request = new SignRequest();
		$request->setId(42);
		$request->setFileId(31);
		$request->setUuid('synthetic-signer');
		$request->setDisplayName('Signer');
		$request->setDescription('Please sign');
		$request->setParticipantRole('signer');

		return new NotificationMessage(
			'sign-request-write:synthetic', 'sign_request', 'mail', $file, $request,
			'signer@example.invalid', new MailPayload(firstNotification: true), 'mail',
		);
	}

	public function testRestoresEncryptedMailSnapshotWithoutReadingDeletedSigners(): void {
		$message = $this->message();
		$codec = $this->codec();
		$encrypted = $codec->encode($message);
		$this->assertStringNotContainsString('signer@example.invalid', $encrypted);
		$this->assertStringNotContainsString('Please sign', $encrypted);

		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc('sealed:' . base64_encode('signer@example.invalid'));
		$delivery->setMessageEnc($encrypted);
		$restored = $codec->decode($delivery);

		$this->assertSame('signer@example.invalid', $restored->recipient);
		$this->assertSame('Contract', $restored->file->getName());
		$this->assertSame('synthetic-signer', $restored->signRequest->getUuid());
		$this->assertSame('Please sign', $restored->signRequest->getDescription());
		$this->assertInstanceOf(MailPayload::class, $restored->payload);
		$this->assertTrue($restored->payload->firstNotification);
		$this->assertSame('mail', $restored->historyMethod);
	}

	private function roundTrip(NotificationMessage $message): NotificationMessage {
		$codec = $this->codec();
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc('sealed:' . base64_encode('signer@example.invalid'));
		$delivery->setMessageEnc($codec->encode($message));
		return $codec->decode($delivery);
	}

	public function testSignerLanguageSurvivesQueueHandoff(): void {
		$message = $this->message();
		$message->signRequest->setMetadata(['language' => 'de', 'private' => 'not queued']);

		$restored = $this->roundTrip($message);

		$this->assertSame(['language' => 'de'], $restored->signRequest->getMetadata());
		$l10n = $this->createMock(IL10N::class);
		$factory = $this->createMock(IFactory::class);
		$factory->method('languageExists')->with('libresign', 'de')->willReturn(true);
		$factory->expects($this->once())->method('get')->with('libresign', 'de')->willReturn($l10n);
		$service = new SignerLanguageService($factory, $this->createMock(SignRequestMapper::class));
		$this->assertSame($l10n, $service->getL10n($restored->signRequest));
	}

	public function testRequestWithoutLanguageKeepsDefaultAfterQueueHandoff(): void {
		$restored = $this->roundTrip($this->message());

		$this->assertNull($restored->signRequest->getMetadata());
		$factory = $this->createMock(IFactory::class);
		$factory->expects($this->never())->method('get');
		$service = new SignerLanguageService($factory, $this->createMock(SignRequestMapper::class));
		$this->assertNull($service->getL10n($restored->signRequest));
	}

	public function testRejectionEnvelopePreservesRecipientAccountForLocaleSelection(): void {
		$original = $this->message();
		$queued = new NotificationMessage(
			'id-doc-rejected:31', 'id_doc_rejected', 'mail', $original->file,
			$original->signRequest, 'signer@example.invalid',
			new IdDocRejectionPayload('Illegible <scan>', true, 'recipient-uid'),
		);
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('id_doc_rejected');
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc('sealed:' . base64_encode('signer@example.invalid'));
		$delivery->setMessageEnc($this->codec()->encode($queued));

		$restored = $this->codec()->decode($delivery);
		$this->assertInstanceOf(IdDocRejectionPayload::class, $restored->payload);
		$this->assertSame('Illegible <scan>', $restored->payload->reason);
		$this->assertTrue($restored->payload->accountSigner);
		$this->assertSame('recipient-uid', $restored->payload->recipientUserId);
	}

	public function testRejectionEnvelopeDoesNotIncludeUnrelatedRequestDescription(): void {
		$original = $this->message();
		$original->signRequest->setDescription(str_repeat('description ', 2000));
		$reason = str_repeat("\u{1F600}", 1024);
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('libresign');
		$notification->method('getUser')->willReturn('recipient');
		$notification->method('getObjectType')->willReturn('identificationDocument');
		$notification->method('getObjectId')->willReturn('31');
		$notification->method('getDateTime')->willReturn(new \DateTime('2026-11-10T12:00:00Z'));
		$notification->method('getSubject')->willReturn('identification_document_rejected');
		$notification->method('getSubjectParameters')->willReturn(['reason' => $reason, 'documentName' => 'Contract']);
		foreach ([
			'mail' => new IdDocRejectionPayload($reason, true, 'recipient'),
			'nextcloud' => new InAppPayload($notification),
		] as $channel => $payload) {
			$message = new NotificationMessage('id-doc-rejected:31', 'id_doc_rejected', $channel, $original->file, $original->signRequest, 'recipient', $payload);
			$encoded = $this->codec()->encode($message);
			$plain = json_decode(base64_decode(substr($encoded, 7), true), true, 32, JSON_THROW_ON_ERROR);
			$this->assertNull($plain['signRequest']['description']);
			$this->assertSame($reason, $channel === 'mail' ? $plain['payload']['reason'] : $plain['payload']['subjectParameters']['reason']);
		}
	}

	public function testRejectionEnvelopeAcceptsExistingQueuedPayloadWithoutRecipientAccount(): void {
		$original = $this->message();
		$queued = new NotificationMessage(
			'id-doc-rejected:31', 'id_doc_rejected', 'mail', $original->file,
			$original->signRequest, 'signer@example.invalid',
			new IdDocRejectionPayload('Expired document', false),
		);
		$codec = $this->codec();
		$encoded = $codec->encode($queued);
		$data = json_decode(base64_decode(substr($encoded, 7), true), true, 32, JSON_THROW_ON_ERROR);
		unset($data['payload']['recipientUserId']);

		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('id_doc_rejected');
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc('sealed:' . base64_encode('signer@example.invalid'));
		$delivery->setMessageEnc('sealed:' . base64_encode(json_encode($data, JSON_THROW_ON_ERROR)));

		$restored = $codec->decode($delivery);
		$this->assertInstanceOf(IdDocRejectionPayload::class, $restored->payload);
		$this->assertSame('Expired document', $restored->payload->reason);
		$this->assertNull($restored->payload->recipientUserId);
	}

	public function testRejectsNotificationForAnotherDeliveryIdentity(): void {
		$message = $this->message();
		$delivery = new NotificationDelivery();
		$delivery->setFileId(99);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('mail');
		$delivery->setRecipientEnc('sealed:' . base64_encode('signer@example.invalid'));
		$delivery->setMessageEnc($this->codec()->encode($message));

		$this->expectException(\UnexpectedValueException::class);
		$this->codec()->decode($delivery);
	}

	public function testUnavailableSnapshotDoesNotTriggerTransport(): void {
		$delivery = new NotificationDelivery();
		$this->expectException(\UnexpectedValueException::class);
		$this->codec()->decode($delivery);
	}

	public function testExternalTransportPayloadNeedsNoCoreCodecChanges(): void {
		$codec = $this->codec();
		$original = $this->message();
		$message = new NotificationMessage(
			$original->sourceEventId,
			$original->eventType,
			'third-party:chat',
			$original->file,
			$original->signRequest,
			'synthetic-recipient',
			new DataPayload(['text' => 'Please sign', 'metadata' => ['source' => 'third-party', 'priority' => 1]]),
		);
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('third-party:chat');
		$delivery->setRecipientEnc('sealed:' . base64_encode('synthetic-recipient'));
		$delivery->setMessageEnc($codec->encode($message));

		$decoded = $codec->decode($delivery);
		$this->assertInstanceOf(DataPayload::class, $decoded->payload);
		$this->assertSame('synthetic-recipient', $decoded->recipient);
		$this->assertSame(['text' => 'Please sign', 'metadata' => ['source' => 'third-party', 'priority' => 1]], $decoded->payload->data);
	}

	public function testExtensionPayloadRejectsObjectsAndExcessiveNesting(): void {
		$this->expectException(\InvalidArgumentException::class);
		new DataPayload(['unsafe' => new \stdClass()]);
	}

	public function testExtensionPayloadRejectsExcessiveNesting(): void {
		$value = 'deep';
		for ($depth = 0; $depth < 9; $depth++) {
			$value = ['next' => $value];
		}
		$this->expectException(\InvalidArgumentException::class);
		new DataPayload(['root' => $value]);
	}

	public function testGatewayParametersSurviveEncryptedQueueHandoff(): void {
		$original = $this->message();
		$options = [
			'body_parameters' => ['Synthetic document', 'https://example.invalid/sign'],
			'expected_body_parameter_count' => 2,
			'template_name' => 'synthetic_utility',
			'template_language' => 'pt_BR',
			'template_category' => 'UTILITY',
		];
		$message = new NotificationMessage(
			$original->sourceEventId, 'sign_request', 'gateway:whatsappbusiness',
			$original->file, $original->signRequest, '5511999990000',
			new GatewayPayload('whatsappbusiness', 'Original text', $options),
		);
		$codec = $this->codec();
		$sealed = $codec->encode($message);
		$this->assertStringNotContainsString('Synthetic document', $sealed);
		$this->assertStringNotContainsString('5511999990000', $sealed);
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('gateway:whatsappbusiness');
		$delivery->setRecipientEnc('sealed:' . base64_encode('5511999990000'));
		$delivery->setMessageEnc($sealed);
		$restored = $codec->decode($delivery);
		$this->assertInstanceOf(GatewayPayload::class, $restored->payload);
		$this->assertSame($options, $restored->payload->extra);
	}

	public function testUnexpectedGatewayOptionsAreRejectedBeforeDeliveryOrQueue(): void {
		$original = $this->message();
		$this->expectException(\InvalidArgumentException::class);
		new NotificationMessage(
			$original->sourceEventId, 'sign_request', 'gateway:whatsappbusiness',
			$original->file, $original->signRequest, '5511999990000',
			new GatewayPayload('whatsappbusiness', 'Text', ['code' => '123456']),
		);
	}

	public function testGatewayPayloadCanBeRestoredWithoutGatewayDependencies(): void {
		$message = $this->message();
		$gateway = new NotificationMessage(
			$message->sourceEventId, $message->eventType, 'gateway:sms',
			$message->file, $message->signRequest, '5550000', new GatewayPayload('sms', 'Please sign'),
		);
		$delivery = new NotificationDelivery();
		$delivery->setFileId(31);
		$delivery->setSignRequestId(42);
		$delivery->setEventType('sign_request');
		$delivery->setChannel('gateway:sms');
		$delivery->setRecipientEnc('sealed:' . base64_encode('5550000'));
		$delivery->setMessageEnc($this->codec()->encode($gateway));

		$restored = $this->codec()->decode($delivery);
		$this->assertInstanceOf(GatewayPayload::class, $restored->payload);
		$this->assertSame('sms', $restored->payload->gatewayName);
		$this->assertSame('Please sign', $restored->payload->body);
	}
}
