<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Notification;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Exception\MailTransportException;
use OCA\Libresign\Exception\NotificationPreparationException;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Notification\GatewayChannel;
use OCA\Libresign\Service\Notification\GatewayNotificationComposer;
use OCA\Libresign\Service\Notification\GatewayPayload;
use OCA\Libresign\Service\Notification\InAppChannel;
use OCA\Libresign\Service\Notification\InAppPayload;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\MailPayload;
use OCA\Libresign\Service\Notification\NotificationFailureClassifier;
use OCA\Libresign\Service\Notification\NotificationHistoryService;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCA\Libresign\Service\Notification\WhatsAppBusinessTemplateOptions;
use OCA\Libresign\Service\SignedCopy\SignedCopyLinkService;
use OCA\Libresign\Service\TwofactorGatewayService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class NotificationChannelsTest extends TestCase {
	private function request(): SignRequest {
		$request = new SignRequest();
		$request->setId(42);
		$request->setUuid('synthetic-request');
		$request->setDescription('Review document');
		return $request;
	}

	private function file(): File {
		$file = new File();
		$file->setId(31);
		$file->setName('Synthetic.pdf');
		$file->setUuid('synthetic-file');
		$file->setUserId('synthetic-owner');
		return $file;
	}

	public function testMailChannelUsesPreparedInitialTemplateWithoutChangingHistory(): void {
		$mail = $this->createMock(MailService::class);
		$request = $this->request();
		$file = $this->file();
		$mail->expects($this->once())->method('notifyUnsignedUser')
			->with($request, 'synthetic@example.invalid', 'Review document');
		$mail->expects($this->once())->method('notifySignDataUpdated')
			->with($request, 'synthetic@example.invalid', 'Review document');
		$channel = new MailChannel($mail, $this->createStub(SignedCopyLinkService::class));
		$channel->deliver(new NotificationMessage(
			'business-event', 'sign_request', 'mail', $file, $request,
			'synthetic@example.invalid', new MailPayload(firstNotification: true),
		));
		$channel->deliver(new NotificationMessage(
			'business-event-next', 'sign_request', 'mail', $file, $request,
			'synthetic@example.invalid', new MailPayload(firstNotification: false),
		));
	}

	public function testMailChannelDeliversSignedFileNotification(): void {
		$request = $this->request();
		$file = $this->file();
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())
			->method('notifySignedUser')
			->with($request, 'owner@example.invalid', $file, 'Document owner');

		$channel = new MailChannel($mail, $this->createStub(SignedCopyLinkService::class));
		$channel->deliver(new NotificationMessage(
			'signed-event', 'file_signed', 'mail', $file, $request,
			'owner@example.invalid', new MailPayload('Document owner'),
		));
	}

	public function testMailChannelDeliversCancellationNotification(): void {
		$request = $this->request();
		$file = $this->file();
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())
			->method('notifyCanceledRequest')
			->with($request, 'signer@example.invalid', $file);

		$channel = new MailChannel($mail, $this->createStub(SignedCopyLinkService::class));
		$channel->deliver(new NotificationMessage(
			'canceled-event', 'sign_request_canceled', 'mail', $file, $request,
			'signer@example.invalid', new MailPayload(),
		));
	}

	public function testMailChannelDeliversSignedCopyAsLinksOnly(): void {
		$request = new SignRequest();
		$file = $this->file();
		$links = [['name' => 'first.pdf', 'url' => 'https://cloud.example.com/p/signed-copy/token']];
		$linkService = $this->createMock(SignedCopyLinkService::class);
		$linkService->expects($this->once())
			->method('build')
			->with($file, [2, 3], 14)
			->willReturn($links);
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())
			->method('notifySignedCopy')
			->with($file, 'signer@example.invalid', '', $links, 14);

		$channel = new MailChannel($mail, $linkService);
		$channel->deliver(new NotificationMessage(
			'signed_copy:synthetic-file', 'signed_copy', 'mail', $file, $request,
			'signer@example.invalid', new MailPayload(signRequestIds: [2, 3], linkValidityDays: 14),
		));
	}

	public function testMailChannelWrapsTransientLinkBuildFailureInNotificationPreparationException(): void {
		$request = new SignRequest();
		$file = $this->file();
		$dbFailure = new \RuntimeException('temporary database failure');
		$linkService = $this->createMock(SignedCopyLinkService::class);
		$linkService->expects($this->once())
			->method('build')
			->willThrowException($dbFailure);
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->never())->method('notifySignedCopy');

		$channel = new MailChannel($mail, $linkService);
		try {
			$channel->deliver(new NotificationMessage(
				'signed_copy:synthetic-file', 'signed_copy', 'mail', $file, $request,
				'signer@example.invalid', new MailPayload(signRequestIds: [2], linkValidityDays: 14),
			));
			$this->fail('Expected NotificationPreparationException');
		} catch (NotificationPreparationException $e) {
			$this->assertSame($dbFailure, $e->getPrevious());
			[$state, ] = (new NotificationFailureClassifier())->classify($e);
			$this->assertSame(NotificationDeliveryState::TEMPORARY_FAILURE, $state);
		}
	}

	public function testMailChannelDoesNotWrapSignedCopyAccessDeniedException(): void {
		$request = new SignRequest();
		$file = $this->file();
		$linkService = $this->createMock(SignedCopyLinkService::class);
		$linkService->expects($this->once())
			->method('build')
			->willThrowException(new SignedCopyAccessDeniedException('revoked'));
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->never())->method('notifySignedCopy');

		$channel = new MailChannel($mail, $linkService);
		$this->expectException(SignedCopyAccessDeniedException::class);
		$channel->deliver(new NotificationMessage(
			'signed_copy:synthetic-file', 'signed_copy', 'mail', $file, $request,
			'signer@example.invalid', new MailPayload(signRequestIds: [2], linkValidityDays: 14),
		));
	}

	public function testMailChannelDoesNotWrapSmtpFailureFromNotifySignedCopy(): void {
		$request = new SignRequest();
		$file = $this->file();
		$linkService = $this->createStub(SignedCopyLinkService::class);
		$linkService->method('build')->willReturn([['name' => 'first.pdf', 'url' => 'https://cloud.example.com/p/signed-copy/token']]);
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())
			->method('notifySignedCopy')
			->willThrowException(new MailTransportException('SMTP dropped', NotificationDeliveryState::UNKNOWN, 'smtp_outcome_unknown'));

		$channel = new MailChannel($mail, $linkService);
		$this->expectException(MailTransportException::class);
		$channel->deliver(new NotificationMessage(
			'signed_copy:synthetic-file', 'signed_copy', 'mail', $file, $request,
			'signer@example.invalid', new MailPayload(signRequestIds: [2], linkValidityDays: 14),
		));
	}

	public function testGatewayChannelKeepsProviderAndRecipientSeparate(): void {
		// Test the real final integration bridge with a synthetic provider.
		$provider = new class {
			/** @var array{string, string, string}|null */
			public ?array $sent = null;
			public function send(string $gateway, string $recipient, string $body): void {
				$this->sent = [$gateway, $recipient, $body];
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($provider);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturn(true);
		$gateway = new TwofactorGatewayService($container, $appManager, $this->createStub(LoggerInterface::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $value, array $params = []): string => vsprintf($value, $params));
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://example.invalid/sign');
		$channel = new GatewayChannel($gateway);
		$mapper = $this->createMock(SignRequestMapper::class);
		$mapper->method('getByIdUncached')->willReturn(new SignRequest());
		$composer = new GatewayNotificationComposer(new NotificationHistoryService($mapper), $l10n, $url, new WhatsAppBusinessTemplateOptions($this->createStub(IAppConfig::class)));
		$body = $composer->compose('sign_request', $this->request(), $this->file(), 'sms');
		$this->assertTrue($channel->supports('gateway:sms'));
		$this->assertFalse($channel->supports('mail'));
		$channel->deliver(new NotificationMessage('business-event', 'sign_request', 'gateway:sms', $this->file(), $this->request(), '5550000000', new GatewayPayload('sms', $body)));
		$this->assertSame('sms', $provider->sent[0]);
		$this->assertSame('5550000000', $provider->sent[1]);
		$this->assertStringContainsString('Synthetic.pdf', $provider->sent[2]);
	}

	public function testInAppChannelOnlySendsAnAlreadyPreparedNotification(): void {
		$manager = $this->createMock(IManager::class);
		$notification = $this->createMock(INotification::class);
		$notification->expects($this->never())->method('setSubject');
		$manager->expects($this->once())->method('notify')->with($notification);
		$channel = new InAppChannel($manager);
		$channel->deliver(new NotificationMessage(
			'business-event', 'sign_request', 'nextcloud', $this->file(), $this->request(),
			'synthetic-owner', new InAppPayload($notification, ['file' => 'synthetic']),
		));
	}
}
