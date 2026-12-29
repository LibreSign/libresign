<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\SignedFileUpdate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignedFileUpdateTest extends TestCase {
	private const string PREVIOUS = "%PDF-1.7\nprevious revision";
	private const string SIGNED = "%PDF-1.7\nprevious revision\nincremental signature";

	private static function update(): SignedFileUpdate {
		return new SignedFileUpdate(7, 'owner', strlen(self::PREVIOUS), hash('sha256', self::PREVIOUS), hash('sha256', self::SIGNED));
	}

	public function testThePreviousRevisionIsRecoveredFromTheRecordedUpdate(): void {
		self::assertSame(self::PREVIOUS, self::update()->previousContent(self::SIGNED));
	}

	/** @return array<string, array{string}> */
	public static function contentsThatAreNotTheRecordedUpdate(): array {
		return [
			'previous revision' => [self::PREVIOUS],
			'other signed content' => [self::SIGNED . "\nanother signature"],
			'content with another prefix' => ["%PDF-1.7\nchanged revision\nincremental signature"],
		];
	}

	#[DataProvider('contentsThatAreNotTheRecordedUpdate')]
	public function testNoPreviousRevisionIsRecoveredFromOtherContent(string $content): void {
		self::assertNull(self::update()->previousContent($content));
	}

	public function testAStoredUpdateIsRestoredExactly(): void {
		$stored = json_decode(json_encode(self::update(), JSON_THROW_ON_ERROR), true, 4, JSON_THROW_ON_ERROR);

		self::assertEquals(self::update(), SignedFileUpdate::fromArray($stored));
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function invalidStoredUpdates(): array {
		$valid = self::update()->jsonSerialize();
		return [
			'node as text' => [array_merge($valid, ['nodeId' => '7'])],
			'missing owner' => [array_diff_key($valid, ['ownerUid' => true])],
			'invalid previous hash' => [array_merge($valid, ['previousSha256' => 'abc'])],
			'empty previous revision' => [array_merge($valid, ['previousLength' => 0])],
		];
	}

	/** @param array<string, mixed> $stored */
	#[DataProvider('invalidStoredUpdates')]
	public function testAnInvalidStoredUpdateIsRejected(array $stored): void {
		$this->expectException(\Exception::class);

		SignedFileUpdate::fromArray($stored);
	}
}
