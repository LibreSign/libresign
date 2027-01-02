<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Runtime;

use OC\AppFramework\Services\AppConfig as ScopedAppConfig;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\PermissionSet;
use OCA\Libresign\Db\PermissionSetBinding;
use OCA\Libresign\Db\PermissionSetBindingMapper;
use OCA\Libresign\Db\PermissionSetMapper;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Contract\IPolicySource;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\Policy\Provider\Confetti\ConfettiPolicy;
use OCA\Libresign\Service\Policy\Provider\CrlValidation\CrlValidationPolicy;
use OCA\Libresign\Service\Policy\Provider\DefaultUserFolder\DefaultUserFolderPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Envelope\EnvelopePolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Helper\SiblingPolicyEffectiveBoolReader;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Service\Policy\Provider\Reminder\ReminderPolicy;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureHashAlgorithm\SignatureHashAlgorithmPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerIpGeolocation\SignerIpGeolocationPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyManagedValue;
use OCA\Libresign\Service\Policy\Provider\ValidationAccess\ValidationAccessPolicy;
use OCA\Libresign\Service\Policy\Provider\Worker\SigningModePolicy;
use OCA\Libresign\Service\Policy\Provider\Worker\WorkerConfigPolicy;
use OCA\Libresign\Service\Policy\Runtime\DefaultPolicyResolver;
use OCA\Libresign\Service\Policy\Runtime\PolicyAppConfigValueReader;
use OCA\Libresign\Service\Policy\Runtime\PolicyRegistry;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Services\IAppConfig as ScopedIAppConfig;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig as CoreIAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;

final class PolicySourceTest extends TestCase {
	private ScopedIAppConfig $appConfig;
	private CoreIAppConfig $coreAppConfig;
	private IConfig&MockObject $config;
	private PermissionSetMapper&MockObject $permissionSetMapper;
	private PermissionSetBindingMapper&MockObject $bindingMapper;
	private IDBConnection&MockObject $db;
	private IL10N&MockObject $l10n;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private PolicyRegistry $registry;

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->coreAppConfig = self::getMockAppConfigWithReset();
		$this->coreAppConfig->deleteApp(Application::APP_ID);
		$this->appConfig = new ScopedAppConfig(
			$this->config,
			$this->coreAppConfig,
			Application::APP_ID,
		);
		$this->permissionSetMapper = $this->createMock(PermissionSetMapper::class);
		$this->bindingMapper = $this->createMock(PermissionSetBindingMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$container = $this->createMock(ContainerInterface::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->identifyMethodService->method('getIdentifyMethodsSettings')->willReturn([
			[
				'name' => 'account',
				'friendly_name' => 'Account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
			],
			[
				'name' => 'email',
				'friendly_name' => 'Email',
				'enabled' => false,
				'requirement' => 'required',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
			],
		]);
		$this->identifyMethodService->method('getFriendlyNamesMap')->willReturn([
			'account' => 'Account',
			'email' => 'Email',
		]);
		$this->identifyMethodService->method('getDefaultIdentifyMethodsPolicy')->willReturn([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => false,
				'requirement' => 'required',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		]);
		$coreAppConfig = $this->coreAppConfig;
		$l10n = $this->l10n;
		$identifyMethodService = $this->identifyMethodService;
		$siblingPolicyEffectiveBoolReader = $this->createMock(SiblingPolicyEffectiveBoolReader::class);
		$siblingPolicyEffectiveBoolReader->method('getEffectiveBool')->willReturn(false);
		$container
			->method('get')
			->willReturnCallback(static function (string $class) use ($identifyMethodService, $coreAppConfig, $l10n, $siblingPolicyEffectiveBoolReader): object {
				if ($class === IdentifyMethodsPolicy::class) {
					return new IdentifyMethodsPolicy($identifyMethodService);
				}
				if ($class === TsaPolicy::class) {
					return new TsaPolicy(new TsaPolicyManagedValue($coreAppConfig));
				}
				if ($class === SignatureTextPolicy::class) {
					return new SignatureTextPolicy($l10n);
				}
				if ($class === ValidationAccessPolicy::class) {
					return new ValidationAccessPolicy($siblingPolicyEffectiveBoolReader);
				}
				if (!\class_exists($class)) {
					throw new \RuntimeException('Unexpected provider class: ' . $class);
				}

				return new $class();
			});
		$this->registry = new PolicyRegistry($container, [
			ApprovalGroupsPolicy::class,
			CollectMetadataPolicy::class,
			ConfettiPolicy::class,
			CrlValidationPolicy::class,
			DefaultUserFolderPolicy::class,
			DocMdpPolicy::class,
			EnvelopePolicy::class,
			ExpirationRulesPolicy::class,
			FooterPolicy::class,
			IdentificationDocumentsPolicy::class,
			IdentifyMethodsPolicy::class,
			LegalInformationPolicy::class,
			ReminderPolicy::class,
			RequestSignGroupsPolicy::class,
			SignatureFlowPolicy::class,
			SignatureHashAlgorithmPolicy::class,
			SignatureTextPolicy::class,
			SignerGeolocationPolicy::class,
			SignerIpGeolocationPolicy::class,
			TsaPolicy::class,
			ValidationAccessPolicy::class,
			SigningModePolicy::class,
			WorkerConfigPolicy::class,
		]);
	}

	public function testLoadSystemPolicyReturnsForcedLayerWhenAppConfigIsSet(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'ordered_numeric');
		$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', '0');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('signature_flow');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame('ordered_numeric', $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame(['ordered_numeric'], $layer->getAllowedValues());
	}

	public function testLoadSystemPolicyReturnsInheritableLayerWhenAppConfigMatchesDefault(): void {
		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('signature_flow');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('none', $layer->getValue());
		$this->assertSame('system', $layer->getScope());
		$this->assertTrue($layer->isAllowChildOverride());
		$this->assertSame([], $layer->getAllowedValues());
	}

	public function testLoadGroupPoliciesReturnsBoundPermissionSetForActiveGroup(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => ['ordered_numeric'],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([77])
			->willReturn([$permissionSet]);

		$context = PolicyContext::fromUserId('john')
			->setGroups(['finance'])
			->setActiveGroupScope(new \OCA\Libresign\Service\Policy\Model\ActiveGroupScope('finance'));

		$source = $this->getSource();
		$layers = $source->loadGroupPolicies('signature_flow', $context);

		$this->assertCount(1, $layers);
		$this->assertSame('group', $layers[0]->getScope());
		$this->assertSame('ordered_numeric', $layers[0]->getValue());
		$this->assertFalse($layers[0]->isAllowChildOverride());
		$this->assertSame(['ordered_numeric'], $layers[0]->getAllowedValues());
	}

	public function testLoadGroupPoliciesHydratesSystemCreatedNotes(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([77])
			->willReturn([$permissionSet]);

		$context = PolicyContext::fromUserId('john')
			->setGroups(['finance'])
			->setActiveGroupScope(new \OCA\Libresign\Service\Policy\Model\ActiveGroupScope('finance'));

		$layers = $this->getSource()->loadGroupPolicies('signature_flow', $context);

		$this->assertCount(1, $layers);
		$this->assertTrue($layers[0]->isCreatedBySystemAdmin());
	}

	public function testLoadGroupPoliciesMarksDelegatedRequestSignOverrideAsBackedBySystemSeed(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(78);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(78);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			RequestSignGroupsPolicy::KEY . '__delegated_override' => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['board'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([78])
			->willReturn([$permissionSet]);

		$context = PolicyContext::fromUserId('ceo')
			->setGroups(['board'])
			->setActiveGroupScope(new \OCA\Libresign\Service\Policy\Model\ActiveGroupScope('board'));

		$layers = $this->getSource()->loadGroupPolicies(RequestSignGroupsPolicy::KEY, $context);

		$this->assertCount(1, $layers);
		$this->assertFalse($layers[0]->isCreatedBySystemAdmin());
		$this->assertTrue($layers[0]->isDelegatedFromSystemCreatedSeed());
	}

	public function testLoadUserPreferenceReturnsLayerFromUserConfig(): void {
		$this->config
			->expects($this->once())
			->method('getUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow', '')
			->willReturn('"parallel"');

		$source = $this->getSource();
		$layer = $source->loadUserPreference('signature_flow', PolicyContext::fromUserId('john'));

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('user', $layer->getScope());
		$this->assertSame('parallel', $layer->getValue());
	}

	public function testSaveUserPreferenceNormalizesAndPersistsUserConfigValue(): void {
		$this->config
			->expects($this->once())
			->method('setUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow', '"ordered_numeric"', null);

		$source = $this->getSource();
		$source->saveUserPreference('signature_flow', PolicyContext::fromUserId('john'), 'ordered_numeric');
	}

	public function testLoadUserPolicyReturnsExplicitAssignedLayerFromUserConfig(): void {
		$this->config
			->expects($this->once())
			->method('getUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow.assigned', '')
			->willReturn('{"value":"ordered_numeric","allowChildOverride":false}');

		$source = $this->getSource();
		$layer = $source->loadUserPolicy('signature_flow', PolicyContext::fromUserId('john'));

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('user_policy', $layer->getScope());
		$this->assertSame('ordered_numeric', $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame(['ordered_numeric'], $layer->getAllowedValues());
	}

	#[DataProvider('providerStoredUserPolicyPayloadCases')]
	public function testLoadUserPolicyConfigInterpretsStoredPayloads(
		string $storedPayload,
		?string $expectedValue,
		bool $expectedAllowChildOverride,
		array $expectedAllowedValues,
	): void {
		$this->config
			->expects($this->once())
			->method('getUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow.assigned', '')
			->willReturn($storedPayload);

		$layer = $this->getSource()->loadUserPolicyConfig('signature_flow', 'john');

		if ($expectedValue === null) {
			$this->assertNull($layer);
			return;
		}

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('user_policy', $layer->getScope());
		$this->assertSame($expectedValue, $layer->getValue());
		$this->assertSame($expectedAllowChildOverride, $layer->isAllowChildOverride());
		$this->assertSame($expectedAllowedValues, $layer->getAllowedValues());
	}

	/** @return array<string, array{0: string, 1: ?string, 2: bool, 3: array<int, string>}> */
	public static function providerStoredUserPolicyPayloadCases(): array {
		return [
			'allow_child_override_disabled' => [
				'{"value":"ordered_numeric","allowChildOverride":false}',
				'ordered_numeric',
				false,
				['ordered_numeric'],
			],
			'allow_child_override_enabled' => [
				'{"value":"ordered_numeric","allowChildOverride":true}',
				'ordered_numeric',
				true,
				[],
			],
			'missing_value' => [
				'{"allowChildOverride":true}',
				null,
				false,
				[],
			],
			'null_value' => [
				'{"value":null,"allowChildOverride":true}',
				null,
				false,
				[],
			],
			'invalid_json' => [
				'not-json',
				null,
				false,
				[],
			],
		];
	}

	public function testSaveUserPolicyPersistsAssignedUserPayload(): void {
		$this->config
			->expects($this->once())
			->method('setUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow.assigned', '{"value":"ordered_numeric","allowChildOverride":true}', null);

		$source = $this->getSource();
		$source->saveUserPolicy('signature_flow', PolicyContext::fromUserId('john'), 'ordered_numeric', true);
	}

	public function testLoadUserPolicyConfigReturnsNullWhenUserIdIsEmpty(): void {
		$this->config->expects($this->never())->method('getUserValue');

		$this->assertNull($this->getSource()->loadUserPolicyConfig('signature_flow', ''));
	}

	public function testListUserPoliciesByKeyReturnsMappedTargetsFromDatabase(): void {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(':p');

		$dbResult = $this->createMock(IResult::class);
		$dbResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['userid' => 'john', 'configvalue' => '{"value":"ordered_numeric","allowChildOverride":true}'],
			['userid' => '', 'configvalue' => '{"value":"parallel"}'],
			['userid' => 'mary', 'configvalue' => 'not-json'],
			false,
		);
		$dbResult->expects($this->once())->method('closeCursor');
		$qb->method('executeQuery')->willReturn($dbResult);

		$this->db->expects($this->once())->method('getQueryBuilder')->willReturn($qb);

		$result = $this->getSource()->listUserPoliciesByKey('signature_flow');

		$this->assertCount(1, $result);
		$this->assertSame('john', $result[0]['targetId']);
		$this->assertSame('user_policy', $result[0]['policy']->getScope());
		$this->assertSame('ordered_numeric', $result[0]['policy']->getValue());
		$this->assertTrue($result[0]['policy']->isAllowChildOverride());
		$this->assertSame([], $result[0]['policy']->getAllowedValues());
	}

	public function testClearUserPolicyDeletesAssignedUserConfig(): void {
		$this->config
			->expects($this->once())
			->method('deleteUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow.assigned');

		$source = $this->getSource();
		$source->clearUserPolicy('signature_flow', PolicyContext::fromUserId('john'));
	}

	public function testClearUserPreferenceDeletesUserConfig(): void {
		$this->config
			->expects($this->once())
			->method('deleteUserValue')
			->with('john', Application::APP_ID, 'policy.signature_flow');

		$source = $this->getSource();
		$source->clearUserPreference('signature_flow', PolicyContext::fromUserId('john'));
	}

	public function testListGroupPoliciesByKeyReturnsOnlyValidTargets(): void {
		$bindingOne = new PermissionSetBinding();
		$bindingOne->setPermissionSetId(11);
		$bindingOne->setTargetType('group');
		$bindingOne->setTargetId('finance');

		$bindingTwo = new PermissionSetBinding();
		$bindingTwo->setPermissionSetId(12);
		$bindingTwo->setTargetType('group');
		$bindingTwo->setTargetId('legal');

		$permissionSetOne = new PermissionSet();
		$permissionSetOne->setId(11);
		$permissionSetOne->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => ['ordered_numeric'],
			],
		]);

		$permissionSetTwo = new PermissionSet();
		$permissionSetTwo->setId(12);
		$permissionSetTwo->setPolicyJson([
			'signature_flow' => [
				'allowChildOverride' => true,
				'visibleToChild' => false,
				'allowedValues' => ['parallel'],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargetType')
			->with('group')
			->willReturn([$bindingOne, $bindingTwo]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([11, 12])
			->willReturn([$permissionSetOne, $permissionSetTwo]);

		$result = $this->getSource()->listGroupPoliciesByKey('signature_flow');

		$this->assertCount(1, $result);
		$this->assertSame('finance', $result[0]['targetId']);
		$this->assertSame('group', $result[0]['policy']->getScope());
		$this->assertSame('ordered_numeric', $result[0]['policy']->getValue());
		$this->assertFalse($result[0]['policy']->isAllowChildOverride());
		$this->assertSame(['ordered_numeric'], $result[0]['policy']->getAllowedValues());
	}

	public function testListGroupPoliciesByKeyForTargetsScopesBindingsToProvidedGroups(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(11);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(11);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => ['ordered_numeric'],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->bindingMapper
			->expects($this->never())
			->method('findByTargetType');

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([11])
			->willReturn([$permissionSet]);

		$result = $this->getSource()->listGroupPoliciesByKeyForTargets('signature_flow', ['finance', 'finance', '']);

		$this->assertCount(1, $result);
		$this->assertSame('finance', $result[0]['targetId']);
		$this->assertSame('ordered_numeric', $result[0]['policy']->getValue());
	}

	public function testSaveSystemPolicyPersistsAnEnforcedDefault(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'ordered_numeric');
		$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');

		$source = $this->getSource();
		$source->saveSystemPolicy('signature_flow', 'none');

		$this->assertStoredAppConfigString('policy.signature_flow.system', 'none');
		$this->assertStoredAppConfigString('policy.signature_flow.system.allow_child_override', '0');
	}

	public function testClearSystemPolicyDeletesStoredSystemConfig(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'ordered_numeric');
		$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');

		$source = $this->getSource();
		$source->clearSystemPolicy('signature_flow');

		$this->assertAppConfigMissing('policy.signature_flow.system');
		$this->assertAppConfigMissing('policy.signature_flow.system.allow_child_override');
	}

	public function testSaveSystemPolicyPersistsExplicitDefaultWhenAllowChildOverrideIsTrue(): void {
		$source = $this->getSource();
		$source->saveSystemPolicy('signature_flow', 'none', true);

		$this->assertStoredAppConfigString('policy.signature_flow.system', 'none');
		$this->assertStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');
	}

	public function testSaveSystemPolicyNormalizesAndPersistsAppConfigValue(): void {
		$source = $this->getSource();
		$source->saveSystemPolicy('signature_flow', 'ordered_numeric', true);

		$this->assertStoredAppConfigString('policy.signature_flow.system', 'ordered_numeric');
		$this->assertStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');
	}

	public function testSaveSystemPolicyKeepsIdentifyMethodsEqualToTheServiceDefaultAsAnExplicitRule(): void {
		$this->setStoredAppConfigArray(IdentifyMethodsPolicy::SYSTEM_APP_CONFIG_KEY, [
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'clickToSign' => ['enabled' => true],
				],
			],
			[
				'name' => 'email',
				'enabled' => false,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
			],
		]);

		$source = $this->getSource();
		$source->saveSystemPolicy(
			IdentifyMethodsPolicy::KEY,
			IdentifyMethodsPolicyValue::normalize([], $this->identifyMethodService),
			false,
		);

		$this->assertTrue($this->coreAppConfig->hasKey(Application::APP_ID, IdentifyMethodsPolicy::SYSTEM_APP_CONFIG_KEY));
		$this->assertStoredAppConfigString(IdentifyMethodsPolicy::SYSTEM_APP_CONFIG_KEY . '.allow_child_override', '0');
	}

	#[DataProvider('providerSaveSystemPolicyBusinessRules')]
	public function testSaveSystemPolicyBusinessRulesWithDataProvider(
		string $policyKey,
		string $inputValue,
		bool $allowChildOverride,
		string $expectedValue,
		string $expectedAppConfigKey,
		string $expectedAllowOverrideValue,
	): void {
		$source = $this->getSource();

		$source->saveSystemPolicy($policyKey, $inputValue, $allowChildOverride);

		$this->assertStoredAppConfigString($expectedAppConfigKey, $expectedValue);
		$this->assertStoredAppConfigString($expectedAppConfigKey . '.allow_child_override', $expectedAllowOverrideValue);
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: string, 4: string, 5: string}> */
	public static function providerSaveSystemPolicyBusinessRules(): array {
		return [
			'persists_explicit_default_when_override_disabled' => [
				SignatureFlowPolicy::KEY,
				'none',
				false,
				'none',
				'policy.signature_flow.system',
				'0',
			],
			'persists_explicit_default_when_override_enabled' => [
				SignatureFlowPolicy::KEY,
				'none',
				true,
				'none',
				'policy.signature_flow.system',
				'1',
			],
			'persists_json_semantically_equal_to_default' => [
				ApprovalGroupsPolicy::KEY,
				'[ "admin" ]',
				false,
				'["admin"]',
				ApprovalGroupsPolicy::SYSTEM_APP_CONFIG_KEY,
				'0',
			],
			'persists_when_value_differs_from_default' => [
				SignatureFlowPolicy::KEY,
				'ordered_numeric',
				false,
				'ordered_numeric',
				'policy.signature_flow.system',
				'0',
			],
		];
	}

	/**
	 * The stored system rule decides whether a lower layer that disagrees
	 * changes the effective value; checking the layer alone would not prove it.
	 */
	#[DataProvider('providerExplicitSystemRules')]
	public function testTheSystemRuleDecidesWhetherALowerLayerChangesTheEffectiveValue(
		?string $storedValue,
		?string $storedAllowChildOverride,
		string $conflictingScope,
		string $expectedEffectiveValue,
	): void {
		if ($storedValue !== null) {
			$this->setStoredAppConfigString('policy.signature_flow.system', $storedValue);
		}
		if ($storedAllowChildOverride !== null) {
			$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', $storedAllowChildOverride);
		}

		$this->assertSame(
			$expectedEffectiveValue,
			$this->resolveAgainstConflictingLayer(SignatureFlowPolicy::KEY, $conflictingScope, 'ordered_numeric'),
		);
	}

	/** @return iterable<string, array{0: ?string, 1: ?string, 2: string, 3: string}> */
	public static function providerExplicitSystemRules(): iterable {
		foreach (['group', 'user_policy'] as $conflictingScope) {
			yield "no explicit rule, $conflictingScope wins" => [null, null, $conflictingScope, 'ordered_numeric'];
			yield "explicit default enforced, $conflictingScope ignored" => ['none', '0', $conflictingScope, 'none'];
			yield "explicit default overridable, $conflictingScope wins" => ['none', '1', $conflictingScope, 'ordered_numeric'];
			yield "explicit value enforced, $conflictingScope ignored" => ['parallel', '0', $conflictingScope, 'parallel'];
			yield "explicit value overridable, $conflictingScope wins" => ['parallel', '1', $conflictingScope, 'ordered_numeric'];
			yield "legacy default without override flag, $conflictingScope wins" => ['none', null, $conflictingScope, 'ordered_numeric'];
		}
	}

	/**
	 * legal_information defaults to an empty string, which used to be read
	 * as "no explicit rule" even when the policy API stored it enforced.
	 */
	#[DataProvider('providerExplicitEmptyDefaultRules')]
	public function testAnEmptyDefaultIsEnforcedOnlyWhenStoredWithItsOverrideFlag(
		?string $storedValue,
		?string $storedAllowChildOverride,
		string $conflictingScope,
		string $expectedEffectiveValue,
	): void {
		if ($storedValue !== null) {
			$this->setStoredAppConfigString(LegalInformationPolicy::SYSTEM_APP_CONFIG_KEY, $storedValue);
		}
		if ($storedAllowChildOverride !== null) {
			$this->setStoredAppConfigString(LegalInformationPolicy::SYSTEM_APP_CONFIG_KEY . '.allow_child_override', $storedAllowChildOverride);
		}

		$this->assertSame(
			$expectedEffectiveValue,
			$this->resolveAgainstConflictingLayer(LegalInformationPolicy::KEY, $conflictingScope, 'Group text'),
		);
	}

	/** @return iterable<string, array{0: ?string, 1: ?string, 2: string, 3: string}> */
	public static function providerExplicitEmptyDefaultRules(): iterable {
		foreach (['group', 'user_policy'] as $conflictingScope) {
			yield "no explicit rule, $conflictingScope wins" => [null, null, $conflictingScope, 'Group text'];
			yield "empty default enforced, $conflictingScope ignored" => ['', '0', $conflictingScope, ''];
			yield "empty default overridable, $conflictingScope wins" => ['', '1', $conflictingScope, 'Group text'];
			yield "empty value written without override flag, $conflictingScope wins" => ['', null, $conflictingScope, 'Group text'];
			yield "explicit value enforced, $conflictingScope ignored" => ['Company text', '0', $conflictingScope, 'Company text'];
		}
	}

	public function testAnEnforcedEmptyDefaultSavedThroughTheSourceIsReadBackEnforced(): void {
		$source = $this->getSource();
		$source->saveSystemPolicy(LegalInformationPolicy::KEY, '', false);

		$layer = $source->loadSystemPolicy(LegalInformationPolicy::KEY);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame('', $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame([''], $layer->getAllowedValues());
	}

	public function testAnEnforcedDefaultSavedThroughTheSourceIsReadBackEnforced(): void {
		$source = $this->getSource();
		$source->saveSystemPolicy(SignatureFlowPolicy::KEY, 'none', false);

		$layer = $source->loadSystemPolicy(SignatureFlowPolicy::KEY);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame('none', $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame(['none'], $layer->getAllowedValues());
	}

	public function testALegacyDefaultWithoutOverrideFlagStaysOverridable(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'none');

		$layer = $this->getSource()->loadSystemPolicy(SignatureFlowPolicy::KEY);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertTrue($layer->isAllowChildOverride());
		$this->assertSame([], $layer->getAllowedValues());
	}

	public function testLoadSystemPolicyRespectsPersistedAllowChildOverride(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'ordered_numeric');
		$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('signature_flow');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('ordered_numeric', $layer->getValue());
		$this->assertSame('global', $layer->getScope());
		$this->assertTrue($layer->isAllowChildOverride());
		$this->assertSame([], $layer->getAllowedValues());
	}

	public function testLoadSystemPolicyTreatsPersistedDefaultAsExplicitWhenAllowChildOverrideIsSet(): void {
		$this->setStoredAppConfigString('policy.signature_flow.system', 'none');
		$this->setStoredAppConfigString('policy.signature_flow.system.allow_child_override', '1');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('signature_flow');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('none', $layer->getValue());
		$this->assertSame('global', $layer->getScope());
		$this->assertTrue($layer->isAllowChildOverride());
		$this->assertSame([], $layer->getAllowedValues());
	}

	public function testLoadSystemPolicyReturnsDocMdpLayerFromTypedIntConfig(): void {
		$this->setStoredAppConfigInt('docmdp_level', 2);
		$this->setStoredAppConfigString('docmdp_level.allow_child_override', '0');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy(DocMdpPolicy::KEY);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame(2, $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame([2], $layer->getAllowedValues());
	}

	public function testSaveSystemPolicyPersistsDocMdpLevelAsTypedInt(): void {
		$source = $this->getSource();
		$source->saveSystemPolicy(DocMdpPolicy::KEY, 2, false);

		$this->assertStoredAppConfigInt('docmdp_level', 2);
		$this->assertStoredAppConfigString('docmdp_level.allow_child_override', '0');
	}

	public function testLoadSystemPolicyNormalizesLegacyTypedArrayForGroupsRequestSign(): void {
		$this->setStoredAppConfigArray('groups_request_sign', ['finance', 'admin']);
		$this->setStoredAppConfigString('groups_request_sign.allow_child_override', '0');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('groups_request_sign');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame('{"allowGroups":["admin","finance"],"denyGroups":[]}', $layer->getValue());
		$this->assertFalse($layer->isAllowChildOverride());
		$this->assertSame(['{"allowGroups":["admin","finance"],"denyGroups":[]}'], $layer->getAllowedValues());
	}

	#[DataProvider('provideLegacyIdentificationDocumentsBoolean')]
	public function testLoadSystemPolicyNormalizesLegacyTypedBooleanForIdentificationDocuments(bool $storedValue, bool $expectedEnabled): void {
		// Pre-refactor installs (and the Nextcloud provisioning API) can still
		// store this key as a plain boolean toggle. The current policy default
		// is an array ({enabled, approvers}), so reading it must not probe the
		// array getter against a boolean value stored under the previous
		// policy's type, and the administrator's actual true/false intent must
		// survive the read, not be silently reset to disabled.
		$this->setStoredAppConfigBool(IdentificationDocumentsPolicy::SYSTEM_APP_CONFIG_KEY, $storedValue);

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy(IdentificationDocumentsPolicy::KEY);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('global', $layer->getScope());
		$this->assertSame(['enabled' => $expectedEnabled, 'approvers' => ['admin']], $layer->getValue());
	}

	public static function provideLegacyIdentificationDocumentsBoolean(): array {
		return [
			'legacy true stays enabled' => [true, true],
			'legacy false stays disabled' => [false, false],
		];
	}

	public function testLoadSystemPolicyTreatsEmptyStoredValueAsNoExplicitSystemValue(): void {
		// Simulate a state where the policy key exists in appconfig but with
		// an empty string value – as can happen when the value is written
		// directly (bypassing the policy API) or via a legacy migration path.
		$this->setStoredAppConfigString('groups_request_sign', '');

		$source = $this->getSource();
		$layer = $source->loadSystemPolicy('groups_request_sign');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		// Must be treated as if no explicit system value was set:
		$this->assertSame('system', $layer->getScope());
		$this->assertSame('{"allowGroups":["admin"],"denyGroups":[]}', $layer->getValue());
		$this->assertTrue($layer->isAllowChildOverride());
	}

	public function testLoadGroupPolicyConfigReturnsBoundPolicyLayer(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'parallel',
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getById')
			->with(77)
			->willReturn($permissionSet);

		$source = $this->getSource();
		$layer = $source->loadGroupPolicyConfig('signature_flow', 'finance');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('group', $layer->getScope());
		$this->assertSame('parallel', $layer->getValue());
		$this->assertTrue($layer->isAllowChildOverride());
		$this->assertFalse($layer->isCreatedBySystemAdmin());
	}

	public function testLoadGroupPolicyConfigMapsLegacyCreatorScopeToSystemAdminFlag(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'parallel',
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getById')
			->with(77)
			->willReturn($permissionSet);

		$source = $this->getSource();
		$layer = $source->loadGroupPolicyConfig('signature_flow', 'finance');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertTrue($layer->isCreatedBySystemAdmin());
	}

	public function testLoadGroupPolicyConfigUsesDelegatedRequestSignOverrideWhenSystemSeedExists(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			RequestSignGroupsPolicy::KEY . '__delegated_override' => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				]),
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				])],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getById')
			->with(77)
			->willReturn($permissionSet);

		$layer = $this->getSource()->loadGroupPolicyConfig(RequestSignGroupsPolicy::KEY, 'board');

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame(
			RequestSignGroupsPolicyValue::encode([
				'allowGroups' => ['board'],
				'denyGroups' => ['board'],
			]),
			$layer->getValue(),
		);
		$this->assertFalse($layer->isCreatedBySystemAdmin());
	}

	public function testListGroupPoliciesByKeyUsesDelegatedRequestSignOverrideOnlyOncePerTarget(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(88);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(88);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			RequestSignGroupsPolicy::KEY . '__delegated_override' => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargetType')
			->with('group')
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([88])
			->willReturn([$permissionSet]);

		$result = $this->getSource()->listGroupPoliciesByKey(RequestSignGroupsPolicy::KEY);

		$this->assertCount(1, $result);
		$this->assertSame('board', $result[0]['targetId']);
		$this->assertSame(
			RequestSignGroupsPolicyValue::encode([
				'allowGroups' => ['board'],
				'denyGroups' => ['board'],
			]),
			$result[0]['policy']->getValue(),
		);
	}

	public function testSaveGroupPolicyStoresDelegatedRequestSignOverrideWithoutOverwritingSystemSeed(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(99);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(99);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(99)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(RequestSignGroupsPolicy::KEY, $policyJson);
				$this->assertArrayHasKey(RequestSignGroupsPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame(
					RequestSignGroupsPolicyValue::encode([
						'allowGroups' => ['board'],
						'denyGroups' => [],
					]),
					$policyJson[RequestSignGroupsPolicy::KEY]['defaultValue'] ?? null,
				);
				$this->assertSame(
					RequestSignGroupsPolicyValue::encode([
						'allowGroups' => ['board'],
						'denyGroups' => ['board'],
					]),
					$policyJson[RequestSignGroupsPolicy::KEY . '__delegated_override']['defaultValue'] ?? null,
				);
				$this->assertFalse($policyJson[RequestSignGroupsPolicy::KEY . '__delegated_override']['createdBySystemAdmin'] ?? true);
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy(
			RequestSignGroupsPolicy::KEY,
			'board',
			RequestSignGroupsPolicyValue::encode([
				'allowGroups' => ['board'],
				'denyGroups' => ['board'],
			]),
			false,
			false,
		);
	}

	public function testClearGroupPolicyPreservesSystemSeedWhenRemovingDelegatedRequestSignOverride(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(109);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(109);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			RequestSignGroupsPolicy::KEY . '__delegated_override' => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				]),
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => ['board'],
				])],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(109)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(RequestSignGroupsPolicy::KEY, $policyJson);
				$this->assertArrayNotHasKey(RequestSignGroupsPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame(
					RequestSignGroupsPolicyValue::encode([
						'allowGroups' => ['board'],
						'denyGroups' => [],
					]),
					$policyJson[RequestSignGroupsPolicy::KEY]['defaultValue'] ?? null,
				);
				return true;
			}));

		$this->bindingMapper->expects($this->never())->method('delete');
		$this->permissionSetMapper->expects($this->never())->method('delete');

		$source = $this->getSource();
		$source->clearGroupPolicy(RequestSignGroupsPolicy::KEY, 'board', true);
	}

	public function testSaveGroupPolicyStoresDelegatedIdentifyMethodsOverrideWithoutDestroyingSystemSeed(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(111);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$systemSeed = IdentifyMethodsPolicyValue::normalize([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => true,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		], $this->identifyMethodService);
		$groupOverride = IdentifyMethodsPolicyValue::normalize([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => false,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		], $this->identifyMethodService);

		$permissionSet = new PermissionSet();
		$permissionSet->setId(111);
		$permissionSet->setPolicyJson([
			IdentifyMethodsPolicy::KEY => [
				'defaultValue' => $systemSeed,
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(111)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet) use ($systemSeed, $groupOverride): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(IdentifyMethodsPolicy::KEY, $policyJson);
				$this->assertArrayHasKey(IdentifyMethodsPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame($systemSeed, $policyJson[IdentifyMethodsPolicy::KEY]['defaultValue'] ?? null);
				$this->assertSame($groupOverride, $policyJson[IdentifyMethodsPolicy::KEY . '__delegated_override']['defaultValue'] ?? null);
				$this->assertFalse($policyJson[IdentifyMethodsPolicy::KEY . '__delegated_override']['createdBySystemAdmin'] ?? true);
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy(
			IdentifyMethodsPolicy::KEY,
			'board',
			[
				[
					'name' => 'account',
					'enabled' => true,
					'requirement' => 'required',
					'signatureMethods' => [
						'password' => ['enabled' => true],
					],
					'signatureMethodEnabled' => 'password',
				],
				[
					'name' => 'email',
					'enabled' => false,
					'requirement' => 'optional',
					'signatureMethods' => [
						'emailToken' => ['enabled' => true],
					],
					'signatureMethodEnabled' => 'emailToken',
				],
			],
			false,
			false,
		);
	}

	public function testClearGroupPolicyPreservesSystemIdentifyMethodsSeedWhenRemovingDelegatedOverride(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(112);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$systemSeed = IdentifyMethodsPolicyValue::normalize([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => true,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		], $this->identifyMethodService);
		$groupOverride = IdentifyMethodsPolicyValue::normalize([
			[
				'name' => 'account',
				'enabled' => true,
				'requirement' => 'required',
				'signatureMethods' => [
					'password' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'password',
			],
			[
				'name' => 'email',
				'enabled' => false,
				'requirement' => 'optional',
				'signatureMethods' => [
					'emailToken' => ['enabled' => true],
				],
				'signatureMethodEnabled' => 'emailToken',
			],
		], $this->identifyMethodService);

		$permissionSet = new PermissionSet();
		$permissionSet->setId(112);
		$permissionSet->setPolicyJson([
			IdentifyMethodsPolicy::KEY => [
				'defaultValue' => $systemSeed,
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			IdentifyMethodsPolicy::KEY . '__delegated_override' => [
				'defaultValue' => $groupOverride,
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [$groupOverride],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(112)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet) use ($systemSeed): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(IdentifyMethodsPolicy::KEY, $policyJson);
				$this->assertArrayNotHasKey(IdentifyMethodsPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame($systemSeed, $policyJson[IdentifyMethodsPolicy::KEY]['defaultValue'] ?? null);
				return true;
			}));

		$this->bindingMapper->expects($this->never())->method('delete');
		$this->permissionSetMapper->expects($this->never())->method('delete');

		$source = $this->getSource();
		$source->clearGroupPolicy(IdentifyMethodsPolicy::KEY, 'board', true);
	}

	public function testSaveGroupPolicyStoresDelegatedSignatureStampOverrideWithoutDestroyingSystemSeed(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(113);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$systemSeed = '{"template":"Signed with LibreSign","template_font_size":9.8,"signature_font_size":20,"signature_width":350,"signature_height":100,"background_type":"default","render_mode":"default"}';
		$groupOverride = '{"template":"Board approval","template_font_size":10,"signature_font_size":18,"signature_width":280,"signature_height":90,"background_type":"custom","render_mode":"graphic"}';

		$permissionSet = new PermissionSet();
		$permissionSet->setId(113);
		$permissionSet->setPolicyJson([
			SignatureTextPolicy::KEY => [
				'defaultValue' => $systemSeed,
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(113)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet) use ($systemSeed, $groupOverride): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(SignatureTextPolicy::KEY, $policyJson);
				$this->assertArrayHasKey(SignatureTextPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame($systemSeed, $policyJson[SignatureTextPolicy::KEY]['defaultValue'] ?? null);
				$this->assertSame($groupOverride, $policyJson[SignatureTextPolicy::KEY . '__delegated_override']['defaultValue'] ?? null);
				$this->assertFalse($policyJson[SignatureTextPolicy::KEY . '__delegated_override']['allowChildOverride'] ?? true);
				$this->assertFalse($policyJson[SignatureTextPolicy::KEY . '__delegated_override']['createdBySystemAdmin'] ?? true);
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy(
			SignatureTextPolicy::KEY,
			'board',
			$groupOverride,
			false,
			false,
		);
	}

	public function testClearGroupPolicyPreservesSystemSignatureStampSeedWhenRemovingDelegatedOverride(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(114);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$systemSeed = '{"template":"Signed with LibreSign","template_font_size":9.8,"signature_font_size":20,"signature_width":350,"signature_height":100,"background_type":"default","render_mode":"default"}';
		$groupOverride = '{"template":"Board approval","template_font_size":10,"signature_font_size":18,"signature_width":280,"signature_height":90,"background_type":"custom","render_mode":"graphic"}';

		$permissionSet = new PermissionSet();
		$permissionSet->setId(114);
		$permissionSet->setPolicyJson([
			SignatureTextPolicy::KEY => [
				'defaultValue' => $systemSeed,
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
			SignatureTextPolicy::KEY . '__delegated_override' => [
				'defaultValue' => $groupOverride,
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [$groupOverride],
				'createdBySystemAdmin' => false,
				'createdByActorScope' => 'group',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(114)
			->willReturn($permissionSet);

		$this->permissionSetMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (PermissionSet $updatedPermissionSet) use ($systemSeed): bool {
				$policyJson = $updatedPermissionSet->getDecodedPolicyJson();
				$this->assertArrayHasKey(SignatureTextPolicy::KEY, $policyJson);
				$this->assertArrayNotHasKey(SignatureTextPolicy::KEY . '__delegated_override', $policyJson);
				$this->assertSame($systemSeed, $policyJson[SignatureTextPolicy::KEY]['defaultValue'] ?? null);
				return true;
			}));

		$this->bindingMapper->expects($this->never())->method('delete');
		$this->permissionSetMapper->expects($this->never())->method('delete');

		$source = $this->getSource();
		$source->clearGroupPolicy(SignatureTextPolicy::KEY, 'board', true);
	}

	public function testSaveGroupPolicyThrowsWhenDelegatedOverrideHasEmptyDenyGroups(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(110);
		$binding->setTargetType('group');
		$binding->setTargetId('board');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(110);
		$permissionSet->setPolicyJson([
			RequestSignGroupsPolicy::KEY => [
				'defaultValue' => RequestSignGroupsPolicyValue::encode([
					'allowGroups' => ['board'],
					'denyGroups' => [],
				]),
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'board')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(110)
			->willReturn($permissionSet);

		$this->permissionSetMapper->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Add a deny rule to override it');

		$source = $this->getSource();
		$source->saveGroupPolicy(
			RequestSignGroupsPolicy::KEY,
			'board',
			RequestSignGroupsPolicyValue::encode([
				'allowGroups' => ['board'],
				'denyGroups' => [],
			]),
			false,
			false,
		);
	}

	public function testSaveGroupPolicyCreatesPermissionSetAndBinding(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willThrowException(new DoesNotExistException('missing'));

		$this->permissionSetMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSet $permissionSet): bool {
				$this->assertSame('group', $permissionSet->getScopeType());
				$this->assertSame('group:finance', $permissionSet->getName());
				$this->assertSame([
					'signature_flow' => [
						'defaultValue' => 'ordered_numeric',
						'allowChildOverride' => false,
						'visibleToChild' => true,
						'allowedValues' => ['ordered_numeric'],
						'createdBySystemAdmin' => false,
						'createdByActorScope' => 'group',
					],
				], $permissionSet->getDecodedPolicyJson());
				return true;
			}))
			->willReturnCallback(static function (PermissionSet $permissionSet): PermissionSet {
				$permissionSet->setId(77);
				return $permissionSet;
			});

		$this->bindingMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSetBinding $binding): bool {
				$this->assertSame(77, $binding->getPermissionSetId());
				$this->assertSame('group', $binding->getTargetType());
				$this->assertSame('finance', $binding->getTargetId());
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy('signature_flow', 'finance', 'ordered_numeric', false);
	}

	public function testSaveGroupPolicyCreatesDocMdpPermissionSetWithNormalizedLevel(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willThrowException(new DoesNotExistException('missing'));

		$this->permissionSetMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSet $permissionSet): bool {
				$this->assertSame('group', $permissionSet->getScopeType());
				$this->assertSame('group:finance', $permissionSet->getName());
				$this->assertSame([
					'docmdp' => [
						'defaultValue' => 3,
						'allowChildOverride' => false,
						'visibleToChild' => true,
						'allowedValues' => [3],
						'createdBySystemAdmin' => false,
						'createdByActorScope' => 'group',
					],
				], $permissionSet->getDecodedPolicyJson());
				return true;
			}))
			->willReturnCallback(static function (PermissionSet $permissionSet): PermissionSet {
				$permissionSet->setId(91);
				return $permissionSet;
			});

		$this->bindingMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSetBinding $binding): bool {
				$this->assertSame(91, $binding->getPermissionSetId());
				$this->assertSame('group', $binding->getTargetType());
				$this->assertSame('finance', $binding->getTargetId());
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy(DocMdpPolicy::KEY, 'finance', 3, false);
	}

	public function testSaveGroupPolicyMarksSystemAdminAsCreator(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willThrowException(new DoesNotExistException('missing'));

		$this->permissionSetMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSet $permissionSet): bool {
				$this->assertTrue($permissionSet->getDecodedPolicyJson()['signature_flow']['createdBySystemAdmin'] ?? null);
				$this->assertSame('system', $permissionSet->getDecodedPolicyJson()['signature_flow']['createdByActorScope'] ?? null);
				return true;
			}))
			->willReturnCallback(static function (PermissionSet $permissionSet): PermissionSet {
				$permissionSet->setId(101);
				return $permissionSet;
			});

		$this->bindingMapper
			->expects($this->once())
			->method('insert')
			->with($this->callback(function (PermissionSetBinding $binding): bool {
				$this->assertSame(101, $binding->getPermissionSetId());
				$this->assertSame('group', $binding->getTargetType());
				$this->assertSame('finance', $binding->getTargetId());
				return true;
			}));

		$source = $this->getSource();
		$source->saveGroupPolicy('signature_flow', 'finance', 'ordered_numeric', false, true);
	}

	public function testClearGroupPolicyDeletesBindingAndPermissionSetWhenItIsTheLastPolicy(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'parallel',
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('getByTarget')
			->with('group', 'finance')
			->willReturn($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('getByIdForUpdate')
			->with(77)
			->willReturn($permissionSet);

		$this->bindingMapper
			->expects($this->once())
			->method('delete')
			->with($binding);

		$this->permissionSetMapper
			->expects($this->once())
			->method('delete')
			->with($permissionSet);

		$source = $this->getSource();
		$source->clearGroupPolicy('signature_flow', 'finance');
	}

	public function testLoadRequestOverrideReturnsLayerFromContext(): void {
		$source = $this->getSource();
		$context = PolicyContext::fromUserId('john')
			->setRequestOverrides(['signature_flow' => 'ordered_numeric']);

		$layer = $source->loadRequestOverride('signature_flow', $context);

		$this->assertInstanceOf(PolicyLayer::class, $layer);
		$this->assertSame('request', $layer->getScope());
		$this->assertSame('ordered_numeric', $layer->getValue());
	}

	public function testLoadRequestOverridePrefersSubmittedValueOverStoredValue(): void {
		$source = $this->getSource();
		$context = PolicyContext::fromUserId('john')
			->setStoredRequestOverrides(['signature_flow' => 'parallel']);

		$this->assertSame('parallel', $source->loadRequestOverride('signature_flow', $context)?->getValue());
		$this->assertTrue($context->isStoredRequestOverride('signature_flow'));

		$context->setRequestOverrides(['signature_flow' => 'ordered_numeric']);

		$this->assertSame('ordered_numeric', $source->loadRequestOverride('signature_flow', $context)?->getValue());
		$this->assertFalse($context->isStoredRequestOverride('signature_flow'));
	}

	public function testLoadCirclePoliciesReturnsEmptyArray(): void {
		$this->assertSame([], $this->getSource()->loadCirclePolicies('signature_flow', PolicyContext::fromUserId('john')));
	}

	public function testLoadAllGroupPoliciesBuildsLayersForAllPoliciesWithSingleQueryPair(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => ['ordered_numeric'],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([77])
			->willReturn([$permissionSet]);

		$context = PolicyContext::fromUserId('john')
			->setGroups(['finance'])
			->setActiveGroupScope(new \OCA\Libresign\Service\Policy\Model\ActiveGroupScope('finance'));

		$source = $this->getSource();
		$result = $source->loadAllGroupPolicies(['signature_flow', 'docmdp', 'footer_template'], $context);

		$this->assertArrayHasKey('signature_flow', $result);
		$this->assertArrayHasKey('docmdp', $result);
		$this->assertArrayHasKey('footer_template', $result);

		$this->assertCount(1, $result['signature_flow']);
		$this->assertSame('ordered_numeric', $result['signature_flow'][0]->getValue());
		$this->assertSame('group', $result['signature_flow'][0]->getScope());

		$this->assertSame([], $result['docmdp']);
		$this->assertSame([], $result['footer_template']);
	}

	public function testLoadAllGroupPoliciesHydratesSystemCreatedNotes(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(77);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(77);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => true,
				'visibleToChild' => true,
				'allowedValues' => [],
				'createdBySystemAdmin' => true,
				'createdByActorScope' => 'system',
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([77])
			->willReturn([$permissionSet]);

		$context = PolicyContext::fromUserId('john')
			->setGroups(['finance'])
			->setActiveGroupScope(new \OCA\Libresign\Service\Policy\Model\ActiveGroupScope('finance'));

		$result = $this->getSource()->loadAllGroupPolicies(['signature_flow'], $context);

		$this->assertCount(1, $result['signature_flow']);
		$this->assertTrue($result['signature_flow'][0]->isCreatedBySystemAdmin());
	}

	public function testLoadAllGroupPoliciesReturnsEmptyArraysWhenContextHasNoGroups(): void {
		$this->bindingMapper->expects($this->never())->method('findByTargets');
		$this->permissionSetMapper->expects($this->never())->method('findByIds');

		$policyKeys = ['signature_flow', 'docmdp'];
		$result = $this->getSource()->loadAllGroupPolicies($policyKeys, PolicyContext::fromUserId('john'));

		$this->assertSame(['signature_flow' => [], 'docmdp' => []], $result);
	}

	public function testLoadAllUserPreferencesReturnsEmptyArrayWhenContextHasNoUser(): void {
		$this->db->expects($this->never())->method('getQueryBuilder');

		$result = $this->getSource()->loadAllUserPreferences(['signature_flow'], new PolicyContext());

		$this->assertSame([], $result);
	}

	public function testLoadAllUserPreferencesReturnsMappedLayersFromDatabase(): void {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(':p');

		$dbResult = $this->createMock(IResult::class);
		$dbResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow', 'configvalue' => '"parallel"'],
			false,
		);
		$dbResult->expects($this->once())->method('closeCursor');
		$qb->method('executeQuery')->willReturn($dbResult);

		$this->db->expects($this->once())->method('getQueryBuilder')->willReturn($qb);

		$source = $this->getSource();
		$result = $source->loadAllUserPreferences(
			['signature_flow', 'docmdp'],
			PolicyContext::fromUserId('john'),
		);

		$this->assertArrayHasKey('signature_flow', $result);
		$this->assertArrayNotHasKey('docmdp', $result);
		$this->assertSame('user', $result['signature_flow']->getScope());
		$this->assertSame('parallel', $result['signature_flow']->getValue());
	}

	public function testLoadAllUserPoliciesReturnsEmptyArrayWhenContextHasNoUser(): void {
		$this->db->expects($this->never())->method('getQueryBuilder');

		$this->assertSame([], $this->getSource()->loadAllUserPolicies(['signature_flow'], new PolicyContext()));
	}

	#[DataProvider('providerStoredUserPolicyPayloadCases')]
	public function testLoadAllUserPoliciesInterpretsStoredPayloads(
		string $storedPayload,
		?string $expectedValue,
		bool $expectedAllowChildOverride,
		array $expectedAllowedValues,
	): void {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('groupBy')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(':p');

		$dbResult = $this->createMock(IResult::class);
		$dbResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow.assigned', 'configvalue' => $storedPayload],
			false,
		);
		$dbResult->expects($this->once())->method('closeCursor');
		$qb->method('executeQuery')->willReturn($dbResult);

		$this->db->expects($this->once())->method('getQueryBuilder')->willReturn($qb);

		$result = $this->getSource()->loadAllUserPolicies(
			['signature_flow'],
			PolicyContext::fromUserId('john'),
		);

		if ($expectedValue === null) {
			$this->assertSame([], $result);
			return;
		}

		$this->assertArrayHasKey('signature_flow', $result);
		$this->assertSame('user_policy', $result['signature_flow']->getScope());
		$this->assertSame($expectedValue, $result['signature_flow']->getValue());
		$this->assertSame($expectedAllowChildOverride, $result['signature_flow']->isAllowChildOverride());
		$this->assertSame($expectedAllowedValues, $result['signature_flow']->getAllowedValues());
	}

	public function testLoadAllRuleCountsReturnsZeroCountsWhenNoBindingsExist(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('findByTargetType')
			->with('group')
			->willReturn([]);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$userCountsQuery = $this->createMock(IQueryBuilder::class);
		$userCountsQuery->method('select')->willReturnSelf();
		$userCountsQuery->method('selectDistinct')->willReturnSelf();
		$userCountsQuery->method('from')->willReturnSelf();
		$userCountsQuery->method('where')->willReturnSelf();
		$userCountsQuery->method('andWhere')->willReturnSelf();
		$userCountsQuery->method('expr')->willReturn($expr);
		$userCountsQuery->method('createNamedParameter')->willReturn(':p');

		$userCountsResult = $this->createMock(IResult::class);
		$userCountsResult->method('fetchAssociative')->willReturn(false);
		$userCountsResult->expects($this->once())->method('closeCursor');
		$userCountsQuery->method('executeQuery')->willReturn($userCountsResult);

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturn(false);
		$systemConfigResult->expects($this->once())->method('closeCursor');
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->expects($this->exactly(2))
			->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls($userCountsQuery, $systemConfigQuery);

		$result = $this->getSource()->loadAllRuleCounts();

		$this->assertArrayHasKey('signature_flow', $result);
		$this->assertSame(0, $result['signature_flow']['groupCount']);
		$this->assertSame(0, $result['signature_flow']['userCount']);
	}

	public function testLoadRuleCountsCountsFilteredGroupAndUserRules(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(42);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(42);
		$permissionSet->setPolicyJson([
			'signature_flow' => [
				'defaultValue' => 'ordered_numeric',
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => ['ordered_numeric'],
			],
			'docmdp' => [
				'defaultValue' => null,
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [],
			],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([42])
			->willReturn([$permissionSet]);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('selectDistinct')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(':p');

		$dbResult = $this->createMock(IResult::class);
		$dbResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow.assigned', 'userid' => 'john'],
			['configkey' => 'policy.signature_flow.assigned', 'userid' => 'jane'],
			false,
		);
		$dbResult->expects($this->once())->method('closeCursor');
		$qb->method('executeQuery')->willReturn($dbResult);

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturn(false);
		$systemConfigResult->expects($this->once())->method('closeCursor');
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->expects($this->exactly(2))
			->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls($qb, $systemConfigQuery);

		$result = $this->getSource()->loadRuleCounts(['', 'finance', 'finance'], ['', 'john', 'john']);

		$this->assertArrayHasKey('signature_flow', $result);
		$this->assertSame(1, $result['signature_flow']['groupCount']);
		$this->assertSame(2, $result['signature_flow']['userCount']);

		$this->assertArrayHasKey('docmdp', $result);
		$this->assertSame(0, $result['docmdp']['groupCount']);
		$this->assertSame(0, $result['docmdp']['userCount']);
	}

	public function testLoadRuleCountsCountsExplicitSystemRuleWhenUserListIsEmpty(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('findByTargets')
			->with('group', ['finance'])
			->willReturn([]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([])
			->willReturn([]);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow.system', 'configvalue' => 'parallel'],
			false,
		);
		$systemConfigResult->expects($this->once())->method('closeCursor');
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->expects($this->once())
			->method('getQueryBuilder')
			->willReturn($systemConfigQuery);

		$result = $this->getSource()->loadRuleCounts(['finance'], []);

		$this->assertSame(0, $result['signature_flow']['groupCount']);
		$this->assertSame(0, $result['signature_flow']['userCount']);
		$this->assertSame(1, $result['signature_flow']['everyoneCount']);
	}

	public function testLoadAllRuleCountsAggregatesGroupAndUserCounts(): void {
		$binding = new PermissionSetBinding();
		$binding->setPermissionSetId(10);
		$binding->setTargetType('group');
		$binding->setTargetId('finance');

		$permissionSet = new PermissionSet();
		$permissionSet->setId(10);
		$permissionSet->setPolicyJson([
			'signature_flow' => ['defaultValue' => 'ordered_numeric', 'allowChildOverride' => false, 'visibleToChild' => true, 'allowedValues' => ['ordered_numeric']],
		]);

		$this->bindingMapper
			->expects($this->once())
			->method('findByTargetType')
			->with('group')
			->willReturn([$binding]);

		$this->permissionSetMapper
			->expects($this->once())
			->method('findByIds')
			->with([10])
			->willReturn([$permissionSet]);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$userCountsQuery = $this->createMock(IQueryBuilder::class);
		$userCountsQuery->method('select')->willReturnSelf();
		$userCountsQuery->method('selectDistinct')->willReturnSelf();
		$userCountsQuery->method('from')->willReturnSelf();
		$userCountsQuery->method('where')->willReturnSelf();
		$userCountsQuery->method('andWhere')->willReturnSelf();
		$userCountsQuery->method('expr')->willReturn($expr);
		$userCountsQuery->method('createNamedParameter')->willReturn(':p');

		$userCountsResult = $this->createMock(IResult::class);
		$userCountsResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow.assigned', 'userid' => 'john'],
			['configkey' => 'policy.signature_flow.assigned', 'userid' => 'jane'],
			['configkey' => 'policy.signature_flow.assigned', 'userid' => 'mary'],
			false,
		);
		$userCountsResult->expects($this->once())->method('closeCursor');
		$userCountsQuery->method('executeQuery')->willReturn($userCountsResult);

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturn(false);
		$systemConfigResult->expects($this->once())->method('closeCursor');
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->expects($this->exactly(2))
			->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls($userCountsQuery, $systemConfigQuery);

		$result = $this->getSource()->loadAllRuleCounts();

		$this->assertSame(1, $result['signature_flow']['groupCount']);
		$this->assertSame(3, $result['signature_flow']['userCount']);
		$this->assertSame(0, $result['docmdp']['groupCount']);
		$this->assertSame(0, $result['docmdp']['userCount']);
	}

	public function testLoadAllRuleCountsCountsExplicitSystemRuleEvenWhenValueMatchesDefault(): void {
		$this->bindingMapper
			->expects($this->once())
			->method('findByTargetType')
			->with('group')
			->willReturn([]);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$userCountsQuery = $this->createMock(IQueryBuilder::class);
		$userCountsQuery->method('select')->willReturnSelf();
		$userCountsQuery->method('selectDistinct')->willReturnSelf();
		$userCountsQuery->method('from')->willReturnSelf();
		$userCountsQuery->method('where')->willReturnSelf();
		$userCountsQuery->method('andWhere')->willReturnSelf();
		$userCountsQuery->method('expr')->willReturn($expr);
		$userCountsQuery->method('createNamedParameter')->willReturn(':p');

		$userCountsResult = $this->createMock(IResult::class);
		$userCountsResult->method('fetchAssociative')->willReturn(false);
		$userCountsResult->expects($this->once())->method('closeCursor');
		$userCountsQuery->method('executeQuery')->willReturn($userCountsResult);

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(
			['configkey' => 'policy.signature_flow.system', 'configvalue' => 'none'],
			false,
		);
		$systemConfigResult->expects($this->once())->method('closeCursor');
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->expects($this->exactly(2))
			->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls($userCountsQuery, $systemConfigQuery);

		$result = $this->getSource()->loadAllRuleCounts();

		$this->assertSame(1, $result['signature_flow']['everyoneCount']);
	}

	private function resolveAgainstConflictingLayer(string $policyKey, string $conflictingScope, string $conflictingValue): mixed {
		$conflictingLayer = (new PolicyLayer())
			->setScope($conflictingScope === 'group' ? 'group' : 'user')
			->setValue($conflictingValue)
			->setAllowChildOverride(true)
			->setVisibleToChild(true);

		$source = $this->createMock(IPolicySource::class);
		$source->method('loadSystemPolicy')->willReturn($this->getSource()->loadSystemPolicy($policyKey));
		$source->method('loadGroupPolicies')->willReturn($conflictingScope === 'group' ? [$conflictingLayer] : []);
		$source->method('loadUserPolicy')->willReturn($conflictingScope === 'user_policy' ? $conflictingLayer : null);

		return (new DefaultPolicyResolver($source))->resolve(
			$this->registry->get($policyKey),
			PolicyContext::fromUserId('john'),
		)->getEffectiveValue();
	}

	private function setStoredAppConfigString(string $key, string $value): void {
		$this->coreAppConfig->setValueString(Application::APP_ID, $key, $value);
	}

	private function setStoredAppConfigInt(string $key, int $value): void {
		$this->coreAppConfig->setValueInt(Application::APP_ID, $key, $value);
	}

	private function setStoredAppConfigArray(string $key, array $value): void {
		$this->coreAppConfig->setValueArray(Application::APP_ID, $key, $value);
	}

	private function setStoredAppConfigBool(string $key, bool $value): void {
		$this->coreAppConfig->setValueBool(Application::APP_ID, $key, $value);
	}

	private function assertStoredAppConfigString(string $key, string $expectedValue): void {
		$this->assertSame($expectedValue, $this->coreAppConfig->getValueString(Application::APP_ID, $key, ''));
	}

	private function assertStoredAppConfigInt(string $key, int $expectedValue): void {
		$this->assertSame($expectedValue, $this->coreAppConfig->getValueInt(Application::APP_ID, $key, -1));
	}

	private function assertAppConfigMissing(string $key): void {
		$this->assertFalse($this->coreAppConfig->hasKey(Application::APP_ID, $key));
	}

	/**
	 * @param array<string, list<string>> $groupRules group id => policy keys with an explicit rule
	 * @param array<string, list<string>> $userRules user id => policy keys with an assigned rule
	 * @param array<string, int> $expectedGroupCounts
	 * @param array<string, int> $expectedUserCounts
	 */
	#[DataProvider('providerCompositeRuleCounts')]
	public function testLoadAllRuleCountsCountsCompositeChildRulesOncePerTargetForParent(
		array $groupRules,
		array $userRules,
		array $expectedGroupCounts,
		array $expectedUserCounts,
	): void {
		$bindings = [];
		$permissionSets = [];
		$permissionSetId = 1;
		foreach ($groupRules as $groupId => $policyKeys) {
			$binding = new PermissionSetBinding();
			$binding->setPermissionSetId($permissionSetId);
			$binding->setTargetType('group');
			$binding->setTargetId($groupId);
			$bindings[] = $binding;

			$permissionSet = new PermissionSet();
			$permissionSet->setId($permissionSetId);
			$permissionSet->setPolicyJson(array_fill_keys($policyKeys, [
				'defaultValue' => 1,
				'allowChildOverride' => false,
				'visibleToChild' => true,
				'allowedValues' => [],
			]));
			$permissionSets[] = $permissionSet;
			$permissionSetId++;
		}

		$this->bindingMapper->expects($this->atLeastOnce())->method('findByTargetType')->with('group')->willReturn($bindings);
		$this->permissionSetMapper->method('findByIds')->willReturn($permissionSets);

		$userRows = [];
		foreach ($userRules as $userId => $policyKeys) {
			foreach ($policyKeys as $policyKey) {
				$userRows[] = ['configkey' => 'policy.' . $policyKey . '.assigned', 'userid' => $userId];
			}
		}
		$this->mockRuleCountQueries($userRows);

		$result = $this->getSource()->loadAllRuleCounts();

		foreach ($expectedGroupCounts as $policyKey => $expectedCount) {
			$this->assertSame($expectedCount, $result[$policyKey]['groupCount'], $policyKey . ' groupCount');
		}
		foreach ($expectedUserCounts as $policyKey => $expectedCount) {
			$this->assertSame($expectedCount, $result[$policyKey]['userCount'], $policyKey . ' userCount');
		}
	}

	public static function providerCompositeRuleCounts(): array {
		return [
			'parent and child in different targets' => [
				'groupRules' => ['finance' => ['maximum_validity'], 'legal' => ['renewal_interval']],
				'userRules' => ['john' => ['maximum_validity'], 'jane' => ['renewal_interval']],
				'expectedGroupCounts' => ['maximum_validity' => 2, 'renewal_interval' => 1],
				'expectedUserCounts' => ['maximum_validity' => 2, 'renewal_interval' => 1],
			],
			'parent and child in the same target' => [
				'groupRules' => ['finance' => ['maximum_validity', 'renewal_interval']],
				'userRules' => ['john' => ['maximum_validity', 'renewal_interval']],
				'expectedGroupCounts' => ['maximum_validity' => 1, 'renewal_interval' => 1],
				'expectedUserCounts' => ['maximum_validity' => 1, 'renewal_interval' => 1],
			],
			'child only' => [
				'groupRules' => ['legal' => ['renewal_interval']],
				'userRules' => ['jane' => ['renewal_interval']],
				'expectedGroupCounts' => ['maximum_validity' => 1, 'renewal_interval' => 1],
				'expectedUserCounts' => ['maximum_validity' => 1, 'renewal_interval' => 1],
			],
			'collect metadata alone does not create a signature stamp rule' => [
				'groupRules' => ['finance' => ['collect_metadata']],
				'userRules' => ['john' => ['collect_metadata']],
				'expectedGroupCounts' => ['signature_stamp' => 0, 'collect_metadata' => 1],
				'expectedUserCounts' => ['signature_stamp' => 0, 'collect_metadata' => 1],
			],
		];
	}

	/**
	 * @param list<array{configkey: string, userid: string}> $userRows
	 */
	private function mockRuleCountQueries(array $userRows): void {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');
		$expr->method('in')->willReturn('1=1');
		$expr->method('neq')->willReturn('1=1');

		$userCountsQuery = $this->createMock(IQueryBuilder::class);
		$userCountsQuery->method('selectDistinct')->willReturnSelf();
		$userCountsQuery->method('from')->willReturnSelf();
		$userCountsQuery->method('where')->willReturnSelf();
		$userCountsQuery->method('andWhere')->willReturnSelf();
		$userCountsQuery->method('expr')->willReturn($expr);
		$userCountsQuery->method('createNamedParameter')->willReturn(':p');

		$userCountsResult = $this->createMock(IResult::class);
		$userCountsResult->method('fetchAssociative')->willReturnOnConsecutiveCalls(...[...$userRows, false]);
		$userCountsQuery->method('executeQuery')->willReturn($userCountsResult);

		$systemConfigQuery = $this->createMock(IQueryBuilder::class);
		$systemConfigQuery->method('select')->willReturnSelf();
		$systemConfigQuery->method('from')->willReturnSelf();
		$systemConfigQuery->method('where')->willReturnSelf();
		$systemConfigQuery->method('andWhere')->willReturnSelf();
		$systemConfigQuery->method('expr')->willReturn($expr);
		$systemConfigQuery->method('createNamedParameter')->willReturn(':p');

		$systemConfigResult = $this->createMock(IResult::class);
		$systemConfigResult->method('fetchAssociative')->willReturn(false);
		$systemConfigQuery->method('executeQuery')->willReturn($systemConfigResult);

		$this->db->method('getQueryBuilder')->willReturnOnConsecutiveCalls($userCountsQuery, $systemConfigQuery);
	}

	private function getSource(): PolicySource {
		return new PolicySource(
			$this->appConfig,
			new PolicyAppConfigValueReader($this->coreAppConfig),
			$this->permissionSetMapper,
			$this->bindingMapper,
			$this->registry,
			$this->db,
			$this->l10n,
		);
	}
}
