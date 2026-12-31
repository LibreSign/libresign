<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signature;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\Signature\TimestampOptionsFactory;
use OCA\Libresign\Tests\Unit\TestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\TimestampOptionsDto;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;

final class TimestampOptionsFactoryTest extends TestCase {
	private IAppConfig $appConfig;
	private TimestampOptionsFactory $factory;

	#[\Override]
	protected function setUp(): void {
		$this->appConfig = $this->getMockAppConfigWithReset();
		$policyService = $this->createMock(PolicyService::class);
		$policyService->method('resolve')->with(TsaPolicy::KEY)->willReturnCallback(
			fn (): ResolvedPolicy => (new ResolvedPolicy())->setEffectiveValue(
				$this->appConfig->getValueString(Application::APP_ID, TsaPolicy::SYSTEM_APP_CONFIG_KEY, ''),
			),
		);
		$this->factory = new TimestampOptionsFactory($policyService, $this->appConfig);
	}

	#[DataProvider('providerCreate')]
	public function testCreate(
		string $tsaUrl,
		string $authType,
		string $username,
		string $password,
		bool $expectNull,
		?string $expectedUrl,
		?string $expectedUsername,
		?string $expectedPassword,
	): void {
		$this->appConfig->setValueString(
			Application::APP_ID,
			TsaPolicy::SYSTEM_APP_CONFIG_KEY,
			TsaPolicyValue::encode([
				'url' => $tsaUrl,
				'policy_oid' => '',
				'auth_type' => $authType,
				'username' => $username,
			]),
		);
		$this->appConfig->setValueString('libresign', TsaPolicy::PASSWORD_APP_CONFIG_KEY, $password);

		$result = $this->factory->create();

		if ($expectNull) {
			$this->assertNull($result);
			return;
		}

		$this->assertInstanceOf(TimestampOptionsDto::class, $result);
		$this->assertSame($expectedUrl, $result->tsaUrl);
		$this->assertSame($expectedUsername, $result->username);
		$this->assertSame($expectedPassword, $result->password);
	}

	public static function providerCreate(): array {
		return [
			'no TSA URL returns null' => [
				'', 'none', '', '', true, null, null, null,
			],
			'TSA URL with no auth returns DTO without credentials' => [
				'http://tsa.example.com', 'none', 'ignored', 'ignored',
				false, 'http://tsa.example.com', null, null,
			],
			'TSA URL with basic auth returns DTO with credentials' => [
				'http://tsa.example.com', 'basic', 'alice', 's3cr3t',
				false, 'http://tsa.example.com', 'alice', 's3cr3t',
			],
			'basic auth with empty username and password returns null credentials in DTO' => [
				'http://tsa.example.com', 'basic', '', '',
				false, 'http://tsa.example.com', null, null,
			],
		];
	}

	#[DataProvider('providerTimestampPolicyOid')]
	public function testCreateAsksForTheConfiguredPolicy(string $configured, ?string $expected): void {
		$this->appConfig->setValueString(
			Application::APP_ID,
			TsaPolicy::SYSTEM_APP_CONFIG_KEY,
			json_encode([
				'url' => 'http://tsa.example.com',
				'policy_oid' => $configured,
			], JSON_THROW_ON_ERROR),
		);

		$result = $this->factory->create();

		$this->assertInstanceOf(TimestampOptionsDto::class, $result);
		$this->assertSame($expected, $result->policyOid);
	}

	public static function providerTimestampPolicyOid(): array {
		return [
			'the authority chooses when none is configured' => ['', null],
			'the configured one' => ['1.2.3.4.1', '1.2.3.4.1'],
			'an invalid one saved by an earlier version is ignored' => ['3.1', null],
		];
	}

	#[DataProvider('providerTimestampHashAlgorithm')]
	public function testCreateUsesTheConfiguredHashAlgorithm(string $configured, HashAlgorithm $expected): void {
		$this->appConfig->setValueString(
			Application::APP_ID,
			TsaPolicy::SYSTEM_APP_CONFIG_KEY,
			TsaPolicyValue::encode([
				'url' => 'http://tsa.example.com',
				'hash_algorithm' => $configured,
			]),
		);

		$result = $this->factory->create();

		$this->assertInstanceOf(TimestampOptionsDto::class, $result);
		$this->assertSame($expected, $result->hashAlgorithm);
	}

	public static function providerTimestampHashAlgorithm(): array {
		return [
			'SHA256 is the default' => ['SHA256', HashAlgorithm::Sha256],
			'SHA384 is used when configured' => ['SHA384', HashAlgorithm::Sha384],
			'SHA512 is used when configured' => ['SHA512', HashAlgorithm::Sha512],
			'an algorithm the policy does not offer falls back' => ['SHA1', HashAlgorithm::Sha256],
		];
	}
}
