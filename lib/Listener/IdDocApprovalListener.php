<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Listener;

use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Service\IdDoc\IdDocApprovalNotifier;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Not a NotificationModule: its messages use the mail and in-app transports
 * already registered by other modules, and each channel allows only one module.
 *
 * @template-implements IEventListener<Event>
 */
class IdDocApprovalListener implements IEventListener {
	public function __construct(
		private IdDocApprovalNotifier $notifier,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof SignedEvent) {
			return;
		}
		try {
			$this->notifier->notify($event->getLibreSignFile());
		} catch (\Exception $e) {
			// The signature is already committed; a notice must not fail it.
			$this->logger->warning('Unable to notify the approval of an identification document', [
				'exceptionType' => get_debug_type($e),
			]);
		}
	}
}
