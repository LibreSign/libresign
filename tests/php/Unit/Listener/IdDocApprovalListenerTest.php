<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Listener;

use OCA\Libresign\Db\File;
use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Listener\IdDocApprovalListener;
use OCA\Libresign\Service\IdDoc\IdDocApprovalNotifier;
use OCA\Libresign\Tests\Unit\TestCase;
use Psr\Log\LoggerInterface;

final class IdDocApprovalListenerTest extends TestCase {
	public function testNotifiesAboutTheSignedFile(): void {
		$file = new File();
		$event = $this->createMock(SignedEvent::class);
		$event->method('getLibreSignFile')->willReturn($file);
		$notifier = $this->createMock(IdDocApprovalNotifier::class);
		$notifier->expects($this->once())->method('notify')->with($file);

		(new IdDocApprovalListener($notifier, $this->createMock(LoggerInterface::class)))->handle($event);
	}

	public function testNotificationFailureDoesNotFailTheCommittedSignature(): void {
		$event = $this->createMock(SignedEvent::class);
		$event->method('getLibreSignFile')->willReturn(new File());
		$notifier = $this->createMock(IdDocApprovalNotifier::class);
		$notifier->method('notify')->willThrowException(new \RuntimeException('SMTP down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new IdDocApprovalListener($notifier, $logger))->handle($event);
	}
}
