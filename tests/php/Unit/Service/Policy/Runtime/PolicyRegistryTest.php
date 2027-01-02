<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy\Runtime;

use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Service\Policy\Contract\IPolicyDefinition;
use OCA\Libresign\Service\Policy\Contract\IPolicyDefinitionProvider;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Worker\SigningModePolicy;
use OCA\Libresign\Service\Policy\Provider\Worker\WorkerConfigPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicyRegistry;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class PolicyRegistryTest extends TestCase {
	public function testRegistryReturnsSignatureFlowDefinition(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->atLeastOnce())->method('get')->with(SignatureFlowPolicy::class)->willReturn(new SignatureFlowPolicy());
		$registry = new PolicyRegistry($container, [SignatureFlowPolicy::class]);
		$definition = $registry->get(SignatureFlowPolicy::KEY);

		$this->assertSame(SignatureFlowPolicy::KEY, $definition->key());
		$this->assertSame('none', $definition->defaultSystemValue());
		$this->assertSame(['none', 'parallel', 'ordered_numeric'], $definition->allowedValues(new PolicyContext()));
		$this->assertSame('ordered_numeric', $definition->normalizeValue('ordered_numeric'));
	}

	public function testRegistryReturnsDocMdpDefinition(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->atLeastOnce())->method('get')->with(DocMdpPolicy::class)->willReturn(new DocMdpPolicy());
		$registry = new PolicyRegistry($container, [DocMdpPolicy::class]);
		$definition = $registry->get(DocMdpPolicy::KEY);

		$this->assertSame(DocMdpPolicy::KEY, $definition->key());
		$this->assertSame(0, $definition->defaultSystemValue());
		$this->assertSame([0, 1, 2, 3], $definition->allowedValues(new PolicyContext()));
		$this->assertSame(2, $definition->normalizeValue(2));
	}

	public function testRegistryReturnsFooterDefinition(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->atLeastOnce())->method('get')->with(FooterPolicy::class)->willReturn(new FooterPolicy());
		$registry = new PolicyRegistry($container, [FooterPolicy::class]);
		$definition = $registry->get(FooterPolicy::KEY);
		$defaultTemplate = (string)file_get_contents(FooterHandler::DEFAULT_TEMPLATE_PATH);

		$this->assertSame(FooterPolicy::KEY, $definition->key());
		$this->assertSame(
			FooterPolicyValue::encode(FooterPolicyValue::defaults()),
			$definition->defaultSystemValue(),
		);
		$this->assertSame(
			['defaultSystemValue' => FooterPolicyValue::encode(FooterPolicyValue::defaults($defaultTemplate), $defaultTemplate)],
			$definition->resolvedStateMeta(new PolicyContext()),
		);
		$this->assertSame([], $definition->allowedValues(new PolicyContext()));
		$this->assertSame(
			FooterPolicyValue::encode([
				'enabled' => false,
				'writeQrcodeOnFooter' => true,
				'validationSite' => '',
				'customizeFooterTemplate' => false,
			]),
			$definition->normalizeValue('0'),
		);
	}

	#[DataProvider('templatePolicyValues')]
	public function testTemplatePoliciesRejectDisallowedOperationsBeforePersistence(string $key, string $value): void {
		$definition = $key === FooterPolicy::KEY
			? (new FooterPolicy())->get($key)
			: (new SignatureTextPolicy($this->createStub(IL10N::class)))->get($key);
		$this->expectException(\InvalidArgumentException::class);
		$definition->validateValueForPersistence($definition->normalizeValue($value), new PolicyContext());
	}

	/** @return array<string, array{string, string}> */
	public static function templatePolicyValues(): array {
		return [
			'footer' => [FooterPolicy::KEY, FooterPolicyValue::encode([
				...FooterPolicyValue::defaults(),
				'customizeFooterTemplate' => true,
				'footerTemplate' => '{% if false %}{{ range(1, 3) }}{% endif %}',
			])],
			'signature stamp' => [SignatureTextPolicy::KEY, SignatureTextPolicyValue::encode([
				...SignatureTextPolicyValue::DEFAULTS,
				'template' => '{{ 8 is constant("PHP_INT_SIZE") }}',
			])],
		];
	}

	public function testFooterPolicyAcceptsSafeTemplateBeforePersistence(): void {
		$definition = (new FooterPolicy())->get(FooterPolicy::KEY);
		$value = FooterPolicyValue::encode([
			...FooterPolicyValue::defaults(),
			'customizeFooterTemplate' => true,
			'footerTemplate' => '{% apply upper %}signed{% endapply %}',
		]);
		$definition->validateValueForPersistence($definition->normalizeValue($value), new PolicyContext());
		$this->addToAssertionCount(1);
	}

	public function testRegistryReturnsRequestSignGroupsDefinition(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->atLeastOnce())->method('get')->with(RequestSignGroupsPolicy::class)->willReturn(new RequestSignGroupsPolicy());
		$registry = new PolicyRegistry($container, [RequestSignGroupsPolicy::class]);
		$definition = $registry->get(RequestSignGroupsPolicy::KEY);

		$this->assertSame(RequestSignGroupsPolicy::KEY, $definition->key());
		$this->assertSame(
			RequestSignGroupsPolicyValue::encode([
				'allowGroups' => RequestSignGroupsPolicyValue::DEFAULT_ALLOW_GROUPS,
				'denyGroups' => RequestSignGroupsPolicyValue::DEFAULT_DENY_GROUPS,
			]),
			$definition->defaultSystemValue(),
		);
		$this->assertSame(
			'{"allowGroups":["admin","finance"],"denyGroups":[]}',
			$definition->normalizeValue([
				'allowGroups' => ['finance', 'admin'],
				'denyGroups' => [],
			]),
		);
	}

	public function testRegistryReturnsApprovalGroupsDefinition(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->atLeastOnce())->method('get')->with(ApprovalGroupsPolicy::class)->willReturn(new ApprovalGroupsPolicy());
		$registry = new PolicyRegistry($container, [ApprovalGroupsPolicy::class]);
		$definition = $registry->get(ApprovalGroupsPolicy::KEY);

		$this->assertSame(ApprovalGroupsPolicy::KEY, $definition->key());
		$this->assertSame(
			ApprovalGroupsPolicyValue::encode(ApprovalGroupsPolicyValue::DEFAULT_GROUPS),
			$definition->defaultSystemValue(),
		);
		$this->assertSame('["admin","finance"]', $definition->normalizeValue(['finance', 'admin']));
	}

	public function testRegistryResolvesWorkerPoliciesAndKeepsHelperRelationship(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $class): object => match ($class) {
			SigningModePolicy::class => new SigningModePolicy(),
			WorkerConfigPolicy::class => new WorkerConfigPolicy(),
			default => throw new \RuntimeException('Unexpected provider class: ' . $class),
		});
		$registry = new PolicyRegistry($container, [SigningModePolicy::class, WorkerConfigPolicy::class]);

		$signingMode = $registry->get(SigningModePolicy::KEY_SIGNING_MODE);
		$workerConfig = $registry->get(WorkerConfigPolicy::KEY);

		$this->assertSame(['system'], $signingMode->supportedScopes());
		$this->assertSame([WorkerConfigPolicy::KEY], $signingMode->compositeChildren());
		$this->assertTrue($workerConfig->isHelper());
		$this->assertSame(SigningModePolicy::KEY_SIGNING_MODE, $workerConfig->parentPolicyKey());
	}

	public function testRegistryDoesNotResolveRemovedSignatureBackgroundHelper(): void {
		$container = $this->createStub(ContainerInterface::class);
		$registry = new PolicyRegistry($container);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Unknown policy key: signature_background_type');

		$registry->get('signature_background_type');
	}

	public function testRegistryThrowsForUnknownPolicy(): void {
		$this->expectException(\InvalidArgumentException::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(SignatureFlowPolicy::class)->willReturn(new SignatureFlowPolicy());
		$registry = new PolicyRegistry($container, [SignatureFlowPolicy::class]);
		$registry->get('unknown_policy');
	}

	public function testRegistryCachesDefinitionAfterFirstLookup(): void {
		$provider = new CountingPolicyDefinitionProvider();
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())
			->method('get')
			->with(SignatureFlowPolicy::class)
			->willReturn($provider);
		$registry = new PolicyRegistry($container, [SignatureFlowPolicy::class]);

		$first = $registry->get(SignatureFlowPolicy::KEY);
		$second = $registry->get(SignatureFlowPolicy::KEY);

		$this->assertSame($first, $second);
		$this->assertSame(1, $provider->calls);
	}

	public function testRegistryDoesNotResolveProvidersDuringConstruction(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');

		new PolicyRegistry($container, [SignatureFlowPolicy::class]);
	}
}

final class CountingPolicyDefinitionProvider implements IPolicyDefinitionProvider {
	public int $calls = 0;

	public function keys(): array {
		return [SignatureFlowPolicy::KEY];
	}

	public function get(string|\BackedEnum $policyKey): IPolicyDefinition {
		++$this->calls;

		return new PolicySpec(
			key: SignatureFlowPolicy::KEY,
			defaultSystemValue: 'none',
			allowedValues: ['none', 'parallel', 'ordered_numeric'],
			supportsRequestOverride: true,
			requestLifecycle: PolicySpec::LIFECYCLE_REQUEST_SNAPSHOT,
		);
	}
}
