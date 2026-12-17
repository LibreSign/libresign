<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod;

use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\AbstractIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCP\IL10N;
use OCP\Security\IHasher;
use PHPUnit\Framework\TestCase;

final class AbstractIdentifyMethodTest extends TestCase {
	public function testGetDefaultSettingsUsesFriendlyNameGetter(): void {
		$identifyService = $this->createMock(IdentifyService::class);

		$method = new class($identifyService) extends AbstractIdentifyMethod {
			#[\Override]
			public function getFriendlyName(): string {
				return 'Telegram';
			}
		};

		$settings = $method->getDefaultSettings();

		self::assertSame('Telegram', $settings['friendly_name']);
	}

	public function testInspectionChecksTheCodeOnlyWhenOneWasSent(): void {
		$method = $this->methodWithStoredCode('123456');

		$method->inspectCode();
		$method->setCodeSentByUser('000000');

		$this->expectException(LibresignException::class);
		$method->inspectCode();
	}

	public function testSigningChecksTheCodeEvenWhenNoneWasSent(): void {
		$method = $this->methodWithStoredCode('123456');

		$this->expectException(LibresignException::class);
		$method->signCode();
	}

	public function testSigningDoesNotCheckAgainACodeThatWasSent(): void {
		$method = $this->methodWithStoredCode('123456');
		$method->setCodeSentByUser('000000');

		$method->signCode();

		$this->addToAssertionCount(1);
	}

	private function methodWithStoredCode(string $storedCode): AbstractIdentifyMethod {
		$hasher = $this->createMock(IHasher::class);
		$hasher->method('verify')->willReturnCallback(static fn (string $sent, string $stored): bool => $stored === 'hash:' . $sent);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$identifyService = $this->createMock(IdentifyService::class);
		$identifyService->method('getHasher')->willReturn($hasher);
		$identifyService->method('getL10n')->willReturn($l10n);
		$method = new class($identifyService) extends AbstractIdentifyMethod {
			public function inspectCode(): void {
				$this->throwIfSentCodeIsInvalid();
			}

			public function signCode(): void {
				$this->throwIfNoCodeWasChecked();
			}
		};
		$entity = new IdentifyMethod();
		$entity->setCode('hash:' . $storedCode);
		$method->setEntity($entity);
		return $method;
	}
}
