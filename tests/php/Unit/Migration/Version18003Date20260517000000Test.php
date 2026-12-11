<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Migration\Version18003Date20260517000000;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Worker\WorkerConfigPolicy;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class Version18003Date20260517000000Test extends TestCase {
	private const string LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY = 'signature_text';
	private const string LEGACY_SIGNATURE_TEXT_TEMPLATE_KEY = 'signature_text_template';
	private const string LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY = 'template_font_size';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY = 'signature_width';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY = 'signature_height';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY = 'signature_font_size';
	private const string LEGACY_SIGNATURE_TEXT_BACKGROUND_TYPE_KEY = 'signature_background_type';
	private const string LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY = 'signature_render_mode';

	private IAppConfig&MockObject $appConfig;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	public function testMigratesLegacyFooterSettingsIntoStructuredPayload(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}
				$map = [
					'add_footer' => '1',
					'write_qrcode_on_footer' => '0',
					'validation_site' => 'https://validator.example/base/',
					'footer_template_is_default' => '0',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					'template_font_size' => '',
					'signature_width' => '',
					'signature_height' => '',
					'signature_font_size' => '',
					'signature_render_mode' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'identify_methods' => '',
					'policy.worker_config.system' => '',
				];
				return $map[$key] ?? $default;
			});

		$deletedKeys = [];

		$this->appConfig
			->expects($this->atLeastOnce())
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deletedKeys): void {
				$deletedKeys[] = [$app, $key];
			});

		$this->appConfig
			->expects($this->atLeastOnce())
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value): bool {
				if ($key === 'add_footer') {
					TestCase::assertSame(Application::APP_ID, $app);
					TestCase::assertSame(
						FooterPolicyValue::encode([
							'enabled' => true,
							'writeQrcodeOnFooter' => false,
							'validationSite' => 'https://validator.example/base/',
							'customizeFooterTemplate' => true,
						]),
						$value,
					);
				}

				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertContains([Application::APP_ID, 'add_footer'], $deletedKeys);
	}

	public function testMigratesLegacyTsaSettingsIntoCanonicalPolicyAndDeletesLegacyKeys(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					'template_font_size' => '',
					'signature_width' => '',
					'signature_height' => '',
					'signature_font_size' => '',
					'signature_render_mode' => '',
					'identify_methods' => '',
					TsaPolicy::SYSTEM_APP_CONFIG_KEY => '',
					'tsa_url' => 'https://freetsa.org/tsr',
					'tsa_policy_oid' => '1.2.840.113549.1.9.16.1.4',
					'tsa_auth_type' => 'basic',
					'tsa_username' => 'tsa-user',
				];

				return $map[$key] ?? $default;
			});

		$deletedKeys = [];
		$savedStrings = [];

		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deletedKeys): void {
				$deletedKeys[] = [$app, $key];
			});

		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[] = [$app, $key, $value];
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		$expectedTsaPayload = TsaPolicyValue::encode([
			'url' => 'https://freetsa.org/tsr',
			'policy_oid' => '1.2.840.113549.1.9.16.1.4',
			'auth_type' => 'basic',
			'username' => 'tsa-user',
		]);

		self::assertContains([Application::APP_ID, TsaPolicy::SYSTEM_APP_CONFIG_KEY, $expectedTsaPayload], $savedStrings);
		self::assertContains([Application::APP_ID, 'tsa_url'], $deletedKeys);
		self::assertContains([Application::APP_ID, 'tsa_policy_oid'], $deletedKeys);
		self::assertContains([Application::APP_ID, 'tsa_auth_type'], $deletedKeys);
		self::assertContains([Application::APP_ID, 'tsa_username'], $deletedKeys);
	}

	public function testReadsLegacyBooleanWhenAddFooterHasTypedBoolValue(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				if ($key === 'add_footer') {
					throw new AppConfigTypeConflictException('bool stored');
				}

				if ($key === 'write_qrcode_on_footer') {
					return '1';
				}

				if ($key === 'validation_site') {
					return '';
				}

				if ($key === 'footer_template_is_default') {
					return '1';
				}

				if ($key === 'docmdp_level' || $key === 'identify_methods') {
					return '';
				}

				if ($key === 'policy.signature_flow.system' || $key === 'signature_flow') {
					return '';
				}

				if ($key === 'collect_metadata' || $key === 'identification_documents') {
					return '';
				}

				if (in_array($key, ['template_font_size', 'signature_width', 'signature_height', 'signature_font_size', 'signature_render_mode'], true)) {
					return '';
				}

				if ($key === 'groups_request_sign') {
					return '';
				}

				return $default;
			});

		$this->appConfig
			->expects($this->once())
			->method('getValueBool')
			->with(Application::APP_ID, 'add_footer', true)
			->willReturn(false);

		$deletedKeys = [];

		$this->appConfig
			->expects($this->atLeastOnce())
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deletedKeys): void {
				$deletedKeys[] = [$app, $key];
			});

		$this->appConfig
			->expects($this->atLeastOnce())
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value): bool {
				if ($key === 'add_footer') {
					TestCase::assertSame(Application::APP_ID, $app);
					TestCase::assertSame(
						FooterPolicyValue::encode([
							'enabled' => false,
							'writeQrcodeOnFooter' => true,
							'validationSite' => '',
							'customizeFooterTemplate' => false,
						]),
						$value,
					);
				}

				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertContains([Application::APP_ID, 'add_footer'], $deletedKeys);
	}

	public function testMigratesGroupsRequestSignFromTypedArrayToCanonicalString(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				if ($key === 'groups_request_sign') {
					throw new AppConfigTypeConflictException('array stored');
				}

				return '';
			});

		$this->appConfig
			->expects($this->once())
			->method('getValueArray')
			->with(Application::APP_ID, 'groups_request_sign', ['admin'])
			->willReturn(['finance', 'admin']);

		$deletedKeys = [];
		$this->appConfig
			->expects($this->atLeastOnce())
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deletedKeys): void {
				$deletedKeys[] = [$app, $key];
			});

		$this->appConfig
			->expects($this->atLeastOnce())
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value): bool {
				if ($key === 'groups_request_sign') {
					TestCase::assertSame('{"allowGroups":["admin","finance"],"denyGroups":[]}', $value);
				}

				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertContains([Application::APP_ID, 'groups_request_sign'], $deletedKeys);
	}

	public function testMigratesSignatureTextFloatSettingsFromLegacyStrings(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}
				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '11.5',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '350',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '100.25',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '18',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => 'default',
					'identify_methods' => '',
				];
				return $map[$key] ?? $default;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedStrings = [];
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertArrayHasKey(self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY, $savedStrings);
		$decoded = json_decode($savedStrings[self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY], true);
		self::assertIsArray($decoded);
		self::assertSame(11.5, $decoded['template_font_size']);
		self::assertEquals(350.0, $decoded['signature_width']);
		self::assertSame(100.25, $decoded['signature_height']);
		self::assertEquals(18.0, $decoded['signature_font_size']);
		self::assertContains([Application::APP_ID, self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY], $deleted);
		self::assertContains([Application::APP_ID, self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY], $deleted);
		self::assertContains([Application::APP_ID, self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY], $deleted);
		self::assertContains([Application::APP_ID, self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY], $deleted);
		self::assertArrayNotHasKey(self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY, $savedStrings);
	}

	public function testNormalizesSignatureTextRenderModeToCanonicalPolicyValue(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}
				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => 'GRAPHIC_AND_DESCRIPTION',
					'identify_methods' => '',
				];
				return $map[$key] ?? $default;
			});

		$deleted = [];

		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$renderModeWasNormalized = false;
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$renderModeWasNormalized): bool {
				if ($key === self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY) {
					TestCase::assertSame(Application::APP_ID, $app);
					$decoded = json_decode($value, true);
					TestCase::assertIsArray($decoded);
					TestCase::assertSame('default', $decoded['render_mode'] ?? null);
					$renderModeWasNormalized = true;
				}
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertTrue($renderModeWasNormalized);
		self::assertContains([Application::APP_ID, self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY], $deleted);
	}

	public function testMigratesPendingBooleanPoliciesFromLegacyStrings(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}
				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '1',
					'identification_documents' => 'false',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '',
				];
				return $map[$key] ?? $default;
			});

		$savedBools = [];
		$this->appConfig
			->method('setValueBool')
			->willReturnCallback(static function (string $app, string $key, bool $value) use (&$savedBools): bool {
				$savedBools[$key] = $value;
				return true;
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame(true, $savedBools['collect_metadata']);
		self::assertSame([
			'enabled' => false,
			'approvers' => ['admin'],
		], $savedArrays['identification_documents']);
		self::assertContains([Application::APP_ID, 'collect_metadata'], $deleted);
		self::assertContains([Application::APP_ID, 'approval_group'], $deleted);
	}

	public function testMigratesLegacySignatureFlowKeyToSystemPolicyKey(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}
				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '2',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '',
				];
				return $map[$key] ?? $default;
			});

		$savedStrings = [];
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[$key] = $value;
				return true;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame('ordered_numeric', $savedStrings['policy.signature_flow.system']);
		self::assertContains([Application::APP_ID, 'signature_flow'], $deleted);
	}

	public function testMigratesExpirationRulesFromStringToInt(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '',
					ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => '600',
					ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => '300',
					ExpirationRulesPolicy::KEY_EXPIRY_IN_DAYS => '0',
				];

				return $map[$key] ?? $default;
			});

		$savedInts = [];
		$this->appConfig
			->method('setValueInt')
			->willReturnCallback(static function (string $app, string $key, int $value) use (&$savedInts): bool {
				$savedInts[$key] = $value;
				return true;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame(600, $savedInts[ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY]);
		self::assertSame(300, $savedInts[ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL]);
		self::assertSame(ExpirationRulesPolicy::DEFAULT_EXPIRY_IN_DAYS, $savedInts[ExpirationRulesPolicy::KEY_EXPIRY_IN_DAYS]);
		self::assertContains([Application::APP_ID, ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY], $deleted);
		self::assertContains([Application::APP_ID, ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL], $deleted);
		self::assertContains([Application::APP_ID, ExpirationRulesPolicy::KEY_EXPIRY_IN_DAYS], $deleted);
	}

	public function testMigratesIdentifyMethodsStringToCanonicalArrayPayload(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '[{"name":"email","enabled":true,"mandatory":true,"signatureMethods":["emailToken"],"signatureMethodEnabled":["emailToken"]}]',
				];

				return $map[$key] ?? $default;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'factors' => [
				[
					'name' => 'email',
					'enabled' => true,
					'signatureMethods' => [
						'emailToken' => ['enabled' => false],
					],
					'signatureMethodEnabled' => 'emailToken',
				],
			],
		], $savedArrays['identify_methods']);
		self::assertContains([Application::APP_ID, 'identify_methods'], $deleted);
	}

	public function testSkipsIdentifyMethodsMigrationWhenPayloadIsInvalidJson(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => 'invalid-json',
				];

				return $map[$key] ?? $default;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertArrayNotHasKey('identify_methods', $savedArrays);
		self::assertNotContains([Application::APP_ID, 'identify_methods'], $deleted);
	}

	public function testMigratesIdentifyMethodsLegacyStringList(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '["email","sms"]',
				];

				return $map[$key] ?? $default;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'factors' => [
				[
					'name' => 'email',
					'enabled' => true,
					'signatureMethods' => [],
				],
				[
					'name' => 'sms',
					'enabled' => true,
					'signatureMethods' => [],
				],
			],
		], $savedArrays['identify_methods']);
		self::assertContains([Application::APP_ID, 'identify_methods'], $deleted);
	}

	public function testMigratesIdentifyMethodsLegacyObjectWithFactorsAndSharedMinimum(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '{"minimumTotalVerifiedFactors":"2","factors":[{"name":"email","signatureMethods":["emailToken"]},{"name":"sms","enabled":false,"signatureMethods":["smsToken"]}]}',
				];

				return $map[$key] ?? $default;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'factors' => [
				[
					'name' => 'email',
					'enabled' => true,
					'signatureMethods' => [
						'emailToken' => ['enabled' => false],
					],
					'minimumTotalVerifiedFactors' => 2,
				],
				[
					'name' => 'sms',
					'enabled' => false,
					'signatureMethods' => [
						'smsToken' => ['enabled' => false],
					],
					'minimumTotalVerifiedFactors' => 2,
				],
			],
		], $savedArrays['identify_methods']);
		self::assertContains([Application::APP_ID, 'identify_methods'], $deleted);
	}

	public function testMigratesIdentifyMethodsLegacyObjectWithFactorsAndSignatureMethodEnabledList(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => '',
					'identify_methods' => '{"factors":[{"name":"email","signatureMethods":["emailToken"],"signatureMethodEnabled":["emailToken"]}]}',
				];

				return $map[$key] ?? $default;
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'factors' => [
				[
					'name' => 'email',
					'enabled' => true,
					'signatureMethods' => [
						'emailToken' => ['enabled' => false],
					],
					'signatureMethodEnabled' => 'emailToken',
				],
			],
		], $savedArrays['identify_methods']);
	}

	public function testDoesNotRewriteIdentifyMethodsWhenStoredAsTypedArray(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				if ($key === 'identify_methods') {
					throw new AppConfigTypeConflictException('array stored');
				}

				return '';
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$savedArrays = [];
		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$savedArrays): bool {
				$savedArrays[$key] = $value;
				return true;
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertArrayNotHasKey('identify_methods', $savedArrays);
		self::assertNotContains([Application::APP_ID, 'identify_methods'], $deleted);
	}

	/**
	 * Regression test for production data: dimensions (signature_width=351, signature_height=101,
	 * template_font_size=9.9, signature_font_size=20) stored as typed float (type 16) by a
	 * previous migration must not be silently replaced by defaults.
	 */
	public function testPreservesSignatureTextFloatDimensionsAlreadyTypedAsFloat(): void {
		$floatValues = [
			self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY => 9.9,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY => 351.0,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY => 101.0,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY => 20.0,
		];

		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default) use ($floatValues): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				if (array_key_exists($key, $floatValues)) {
					throw new AppConfigTypeConflictException('stored as float');
				}

				$map = [
					self::LEGACY_SIGNATURE_TEXT_TEMPLATE_KEY => 'Assinado com LibreSign',
					self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY => 'SIGNAME_AND_DESCRIPTION',
					self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY => '',
					self::LEGACY_SIGNATURE_TEXT_BACKGROUND_TYPE_KEY => '',
					'add_footer' => '',
					'write_qrcode_on_footer' => '',
					'validation_site' => '',
					'footer_template_is_default' => '',
					'collect_metadata' => '',
					'identification_documents' => '',
					'docmdp_level' => '',
					'groups_request_sign' => '',
					'policy.signature_flow.system' => '',
					'signature_flow' => '',
					'identify_methods' => '',
					'policy.worker_config.system' => '',
					'worker_config' => '',
				];

				return $map[$key] ?? $default;
			});

		$this->appConfig
			->method('getValueFloat')
			->willReturnCallback(static fn (string $app, string $key, float $default): float => $floatValues[$key] ?? $default);

		$savedStrings = [];
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[$key] = $value;
				return true;
			});

		$this->appConfig->method('deleteKey')->willReturnCallback(static fn (): null => null);

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertArrayHasKey(self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY, $savedStrings);
		$decoded = json_decode($savedStrings[self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY], true);
		self::assertIsArray($decoded);

		// Values from the production dump must be preserved, not replaced with defaults
		self::assertSame(9.9, $decoded['template_font_size']);
		self::assertSame(351.0, (float)$decoded['signature_width']);
		self::assertSame(101.0, (float)$decoded['signature_height']);
		self::assertSame(20.0, (float)$decoded['signature_font_size']);

		// Non-canonical render_mode must be normalised to 'default'
		self::assertSame('default', $decoded['render_mode']);
	}

	public function testMigratesLegacyWorkerSettingsToCanonicalWorkerConfigKey(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'worker_config' => '',
					'policy.worker_config.system' => '',
					'worker_type' => 'external',
					'parallel_workers' => '18',
				];

				return $map[$key] ?? '';
			});

		$savedStrings = [];
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[$key] = $value;
				return true;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertArrayHasKey(WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY, $savedStrings);
		self::assertSame(
			'{"worker_type":"external","parallel_workers":18}',
			$savedStrings[WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY],
		);
		self::assertContains([Application::APP_ID, 'worker_type'], $deleted);
		self::assertContains([Application::APP_ID, 'parallel_workers'], $deleted);
		self::assertContains([Application::APP_ID, 'policy.worker_config.system'], $deleted);
	}

	public function testMigratesLegacyConsolidatedWorkerKeyToCanonicalKey(): void {
		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default): string {
				if ($app !== Application::APP_ID) {
					return $default;
				}

				$map = [
					'worker_config' => '',
					'policy.worker_config.system' => '{"worker_type":"local","parallel_workers":7}',
					'worker_type' => '',
					'parallel_workers' => '',
				];

				return $map[$key] ?? '';
			});

		$savedStrings = [];
		$this->appConfig
			->method('setValueString')
			->willReturnCallback(static function (string $app, string $key, string $value) use (&$savedStrings): bool {
				$savedStrings[$key] = $value;
				return true;
			});

		$deleted = [];
		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$deleted): void {
				$deleted[] = [$app, $key];
			});

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame(
			'{"worker_type":"local","parallel_workers":7}',
			$savedStrings[WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY],
		);
		self::assertContains([Application::APP_ID, 'policy.worker_config.system'], $deleted);
	}

	public function testMigratesTypedBooleanIdentificationDocumentsWithoutLosingConfiguration(): void {
		$config = [
			'identification_documents' => true,
			'approval_group' => ['legal', 'admin'],
		];

		$this->configureTypedAppConfigState($config);

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'enabled' => true,
			'approvers' => ['legal', 'admin'],
		], $config['identification_documents']);
		self::assertArrayNotHasKey('approval_group', $config);
		self::assertArrayNotHasKey('migration_18003_identification_documents_backup', $config);
	}

	public function testPreservesStructuredIdentificationDocumentsStoredAsString(): void {
		$config = [
			'identification_documents' => '{"enabled":true,"approvers":["legal","admin"]}',
			'approval_group' => ['legacy'],
		];

		$this->configureTypedAppConfigState($config);

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'enabled' => true,
			'approvers' => ['legal', 'admin'],
		], $config['identification_documents']);
		self::assertArrayNotHasKey('approval_group', $config);
		self::assertArrayNotHasKey('migration_18003_identification_documents_backup', $config);
	}

	public function testResumesIdentificationDocumentsConversionFromBackup(): void {
		$config = [
			'migration_18003_identification_documents_backup' => [
				'enabled' => true,
				'approvers' => ['legal'],
			],
			'approval_group' => ['legal'],
		];

		$this->configureTypedAppConfigState($config);

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'enabled' => true,
			'approvers' => ['legal'],
		], $config['identification_documents']);
		self::assertArrayNotHasKey('approval_group', $config);
		self::assertArrayNotHasKey('migration_18003_identification_documents_backup', $config);
	}

	public function testDoesNotOverwriteUnexpectedIdentificationDocumentsValue(): void {
		$config = [
			'identification_documents' => ['legacy' => 'unexpected'],
			'approval_group' => ['legal'],
		];

		$this->configureTypedAppConfigState($config);

		$migration = new Version18003Date20260517000000($this->appConfig);

		try {
			$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);
			self::fail('Expected migration to reject an unknown identification_documents format');
		} catch (\UnexpectedValueException) {
			self::assertSame(['legacy' => 'unexpected'], $config['identification_documents']);
			self::assertSame(['legal'], $config['approval_group']);
			self::assertArrayNotHasKey('migration_18003_identification_documents_backup', $config);
		}
	}

	public function testIdentificationDocumentsConversionIsIdempotent(): void {
		$config = [
			'identification_documents' => [
				'enabled' => false,
				'approvers' => ['reviewers'],
			],
			'approval_group' => ['legacy'],
			'migration_18003_identification_documents_backup' => [
				'enabled' => true,
				'approvers' => ['stale'],
			],
		];

		$this->configureTypedAppConfigState($config);

		$migration = new Version18003Date20260517000000($this->appConfig);
		$migration->preSchemaChange($this->createMock(IOutput::class), static fn (): null => null, []);

		self::assertSame([
			'enabled' => false,
			'approvers' => ['reviewers'],
		], $config['identification_documents']);
		self::assertArrayNotHasKey('approval_group', $config);
		self::assertArrayNotHasKey('migration_18003_identification_documents_backup', $config);
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function configureTypedAppConfigState(array &$config): void {
		$this->appConfig
			->method('getAllValues')
			->willReturnCallback(static function (string $app) use (&$config): array {
				return $app === Application::APP_ID ? $config : [];
			});

		$this->appConfig
			->method('getValueString')
			->willReturnCallback(static function (string $app, string $key, string $default) use (&$config): string {
				if ($app !== Application::APP_ID || !array_key_exists($key, $config)) {
					return $default;
				}

				if (!is_string($config[$key])) {
					throw new AppConfigTypeConflictException('value is not stored as string');
				}

				return $config[$key];
			});

		$this->appConfig
			->method('getValueBool')
			->willReturnCallback(static function (string $app, string $key, bool $default) use (&$config): bool {
				if ($app !== Application::APP_ID || !array_key_exists($key, $config)) {
					return $default;
				}

				if (!is_bool($config[$key])) {
					throw new AppConfigTypeConflictException('value is not stored as bool');
				}

				return $config[$key];
			});

		$this->appConfig
			->method('getValueArray')
			->willReturnCallback(static function (string $app, string $key, array $default) use (&$config): array {
				if ($app !== Application::APP_ID || !array_key_exists($key, $config)) {
					return $default;
				}

				if (!is_array($config[$key])) {
					throw new AppConfigTypeConflictException('value is not stored as array');
				}

				return $config[$key];
			});

		$this->appConfig
			->method('setValueArray')
			->willReturnCallback(static function (string $app, string $key, array $value) use (&$config): bool {
				if ($app !== Application::APP_ID) {
					return false;
				}

				if (array_key_exists($key, $config) && !is_array($config[$key])) {
					throw new AppConfigTypeConflictException('conflict between array and existing type');
				}

				$config[$key] = $value;
				return true;
			});

		$this->appConfig
			->method('deleteKey')
			->willReturnCallback(static function (string $app, string $key) use (&$config): void {
				if ($app === Application::APP_ID) {
					unset($config[$key]);
				}
			});
	}

}
