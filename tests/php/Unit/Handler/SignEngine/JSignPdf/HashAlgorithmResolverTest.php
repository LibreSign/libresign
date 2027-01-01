<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Handler\SignEngine\JSignPdf;

use OCA\Libresign\Handler\SignEngine\JSignPdf\HashAlgorithmResolver;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureHashAlgorithm\SignatureHashAlgorithmPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class HashAlgorithmResolverTest extends TestCase {
	private PolicyService&MockObject $policyService;

	#[\Override]
	protected function setUp(): void {
		$this->policyService = $this->createMock(PolicyService::class);
	}

	private function getInstance(mixed $configuredAlgorithm, mixed $tsaSettings = null): HashAlgorithmResolver {
		$this->policyService
			->method('resolve')
			->willReturnCallback(function (string|\BackedEnum $policyKey) use ($configuredAlgorithm, $tsaSettings): ResolvedPolicy {
				$key = $policyKey instanceof \BackedEnum ? (string)$policyKey->value : $policyKey;

				return (new ResolvedPolicy())
					->setPolicyKey($key)
					->setEffectiveValue(match ($key) {
						SignatureHashAlgorithmPolicy::KEY => $configuredAlgorithm,
						TsaPolicy::KEY => $tsaSettings,
						default => null,
					});
			});

		return new HashAlgorithmResolver($this->policyService);
	}

	#[DataProvider('providerSignatureHashAlgorithm')]
	public function testForSignature(mixed $configuredAlgorithm, string $expected): void {
		$resolver = $this->getInstance($configuredAlgorithm);

		$this->assertSame($expected, $resolver->forSignature());
	}

	public static function providerSignatureHashAlgorithm(): array {
		return [
			'SHA1' => ['SHA1', 'SHA1'],
			'SHA256' => ['SHA256', 'SHA256'],
			'SHA384' => ['SHA384', 'SHA384'],
			'SHA512' => ['SHA512', 'SHA512'],
			'RIPEMD160' => ['RIPEMD160', 'RIPEMD160'],
			'an empty algorithm uses the default' => ['', 'SHA256'],
			'an unsupported algorithm uses the default' => ['XYZ', 'SHA256'],
			'an unset policy uses the default' => [null, 'SHA256'],
		];
	}

	#[DataProvider('providerTsaHashAlgorithm')]
	public function testForTsa(mixed $tsaSettings, string $expected): void {
		$resolver = $this->getInstance('SHA256', $tsaSettings);

		$this->assertSame($expected, $resolver->forTsa());
	}

	public static function providerTsaHashAlgorithm(): array {
		return [
			// JSignPdf spells the TSA algorithm with a hyphen, unlike --hash-algorithm.
			'SHA256 becomes SHA-256' => [['hash_algorithm' => 'SHA256'], 'SHA-256'],
			'SHA384 becomes SHA-384' => [['hash_algorithm' => 'SHA384'], 'SHA-384'],
			'SHA512 becomes SHA-512' => [['hash_algorithm' => 'SHA512'], 'SHA-512'],
			'settings are read from json' => ['{"url":"https://tsa.example.test/tsr","hash_algorithm":"SHA512"}', 'SHA-512'],
			'settings without the key use the default' => [['url' => 'https://tsa.example.test/tsr'], 'SHA-256'],
			'an unset policy uses the default' => [null, 'SHA-256'],
			'an algorithm the authorities reject is not used' => [['hash_algorithm' => 'SHA1'], 'SHA-256'],
		];
	}

	public function testTheTsaAlgorithmIsNotDerivedFromTheSignatureOne(): void {
		$resolver = $this->getInstance('SHA1', ['hash_algorithm' => 'SHA256']);

		// Sending the SHA1 of the signature to the timestamp authority is the
		// failure reported in #8145.
		$this->assertSame('SHA1', $resolver->forSignature());
		$this->assertSame('SHA-256', $resolver->forTsa());
	}
}
