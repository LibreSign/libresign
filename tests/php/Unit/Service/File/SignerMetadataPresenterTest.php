<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use OCA\Libresign\Service\File\SignerMetadataPresenter;
use OCA\Libresign\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignerMetadataPresenterTest extends TestCase {
	#[DataProvider('metadataOfOtherSigners')]
	public function testPresentsOnlyAllowedKeysToOthers(?array $metadata, bool $isRequester, array $expected): void {
		$this->assertSame($expected, SignerMetadataPresenter::present($metadata, false, $isRequester));
	}

	public static function metadataOfOtherSigners(): array {
		return [
			'no metadata' => [null, false, []],
			'empty metadata' => [[], true, []],
			'unknown keys are dropped for everyone else' => [['future-key' => 'x', 'certificate_info' => []], false, ['certificate_info' => []]],
			'unknown keys are dropped for the requester' => [['future-key' => 'x'], true, []],
			'location is visible to the requester' => [['geolocation' => ['status' => 'denied']], true, ['geolocation' => ['status' => 'denied']]],
			'location is hidden from everyone else' => [['geolocation' => ['status' => 'denied']], false, []],
		];
	}

	#[DataProvider('booleans')]
	public function testTheSignerGetsTheirOwnMetadataUnchanged(bool $isRequester): void {
		$metadata = ['remote-address' => '198.51.100.1', 'user-agent' => 'Browser'];
		$this->assertSame($metadata, SignerMetadataPresenter::present($metadata, true, $isRequester));
	}

	public static function booleans(): array {
		return ['also the requester' => [true], 'only signer' => [false]];
	}
}
