<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Activity;

use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\Activity\IManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// Resolves services that would stay bound to this test's app config in later tests.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IdDocSettingsTest extends TestCase {
	/** An event without a registered setting would silently ignore the person's choice. */
	#[DataProvider('events')]
	public function testEachEventCanBeTurnedOffPerChannel(IdDocEvent $event): void {
		$setting = Server::get(IManager::class)->getSettingById($event->activityType());

		$this->assertTrue($setting->canChangeMail());
		$this->assertTrue($setting->canChangeNotification());
		$this->assertTrue($setting->isDefaultEnabledMail());
		$this->assertTrue($setting->isDefaultEnabledNotification());
	}

	/** @return array<string, array{IdDocEvent}> */
	public static function events(): array {
		return array_column(array_map(
			static fn (IdDocEvent $event): array => [$event->value, [$event]],
			IdDocEvent::cases(),
		), 1, 0);
	}
}
