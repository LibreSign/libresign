<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Notification;

use OCA\Libresign\Notification\IdDocEventNotificationParser;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdDocEventNotificationParserTest extends TestCase {
	#[DataProvider('subjects')]
	public function testPreparesTextAndLink(string $subject, string $link): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => $route . '?' . http_build_query($parameters),
		);
		$notification = $this->createMock(INotification::class);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['documentName' => 'rg.pdf']);
		$notification->expects($this->once())->method('setParsedSubject')->with($this->logicalNot($this->isEmpty()));
		$notification->expects($this->once())->method('setParsedMessage')->with($this->stringContains('rg.pdf'));
		$notification->expects($this->once())->method('setLink')->with($link);

		(new IdDocEventNotificationParser($urls))->parse($notification, $l10n);
	}

	public static function subjects(): array {
		return [
			'approver goes to the approval list' => [
				'identification_document_submitted', 'libresign.page.indexFPath?path=docs%2Fid-docs%2Fvalidation',
			],
			'signer goes back to signing' => [
				'identification_document_approved', 'libresign.page.indexF?',
			],
		];
	}
}
