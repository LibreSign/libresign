<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Provider\SignedCopyMail;

use OCA\Libresign\Service\Policy\Provider\SignedCopyMail\SignedCopyMailPolicyValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignedCopyMailPolicyValueTest extends TestCase {
	#[DataProvider('normalizeCases')]
	public function testNormalize(mixed $rawValue, array $expected): void {
		$this->assertSame($expected, SignedCopyMailPolicyValue::normalize($rawValue));
	}

	public static function normalizeCases(): array {
		return [
			'missing value is disabled' => [
				null,
				['enabled' => false, 'link_validity_days' => 30],
			],
			'invalid json is disabled' => [
				'{not json',
				['enabled' => false, 'link_validity_days' => 30],
			],
			'stored json is decoded' => [
				'{"enabled":true,"link_validity_days":7}',
				['enabled' => true, 'link_validity_days' => 7],
			],
			'validity below the minimum is raised' => [
				['enabled' => true, 'link_validity_days' => 0],
				['enabled' => true, 'link_validity_days' => 1],
			],
			'validity above the maximum is lowered' => [
				['enabled' => true, 'link_validity_days' => 4000],
				['enabled' => true, 'link_validity_days' => 365],
			],
			'invalid validity falls back to the default' => [
				['enabled' => true, 'link_validity_days' => 'soon'],
				['enabled' => true, 'link_validity_days' => 30],
			],
			'removed archive addresses are ignored' => [
				['enabled' => true, 'archive_addresses' => ['archive@example.com']],
				['enabled' => true, 'link_validity_days' => 30],
			],
			'unknown enabled value is disabled' => [
				['enabled' => 'maybe'],
				['enabled' => false, 'link_validity_days' => 30],
			],
		];
	}
}
