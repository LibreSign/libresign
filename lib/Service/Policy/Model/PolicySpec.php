<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Model;

use Closure;
use OCA\Libresign\Service\Policy\Contract\IPolicyDefinition;
use function in_array;
use function sprintf;

final class PolicySpec implements IPolicyDefinition {
	public const string RESOLUTION_MODE_RESOLVED = 'resolved';
	public const string RESOLUTION_MODE_VALUE_CHOICE = 'value_choice';
	/** For boolean permissions: among the groups of a user, a denial wins whatever their order */
	public const string RESOLUTION_MODE_DENY_WINS = 'deny_wins';
	public const string SCOPE_SYSTEM = 'system';
	public const string SCOPE_GROUP = 'group';
	public const string SCOPE_USER = 'user';
	public const string LIFECYCLE_RUNTIME = 'runtime';
	public const string LIFECYCLE_REQUEST_SNAPSHOT = 'request_snapshot';

	/** @var list<mixed>|Closure(PolicyContext): list<mixed> */
	private array|Closure $allowedValuesResolver;
	/** @var Closure(mixed): mixed|null */
	private ?Closure $normalizer;
	/** @var Closure(mixed, PolicyContext): void|null */
	private ?Closure $validator;
	/** @var Closure(mixed, PolicyContext): void|null */
	private ?Closure $persistenceValidator;
	/** @var Closure(array<string, mixed>, list<string>, PolicyContext): void|null */
	private ?Closure $compositeValidator;
	/** @var array<string, mixed>|Closure(PolicyContext): array<string, mixed> */
	private array|Closure $resolvedStateMetaResolver;
	/** @var Closure(PolicyContext, ?PolicyLayer): bool|null */
	private ?Closure $visibleGroupCountFilterResolver;
	/** @var Closure(PolicyContext, ?PolicyLayer, array<array-key, PolicyLayer>): bool|null */
	private ?Closure $groupPolicyManagerResolver;
	/** @var Closure(PolicyContext, ?PolicyLayer, PolicyLayer): bool|null */
	private ?Closure $systemCreatedGroupRuleEditorResolver;
	/** @var Closure(mixed, mixed, PolicyContext): void|null */
	private ?Closure $delegatedValidator;

	/**
	 * @param list<mixed>|Closure(PolicyContext): list<mixed> $allowedValues
	 * @param bool $supportsRequestOverride No default on purpose: every policy decides it, independently of $supportsUserPreference
	 * @param self::LIFECYCLE_* $requestLifecycle No default on purpose: every policy decides whether a sent request keeps its value
	 * @param Closure(mixed): mixed|null $normalizer
	 * @param Closure(mixed, PolicyContext): void|null $validator
	 * @param Closure(mixed, PolicyContext): void|null $persistenceValidator Extra checks applied only when a value is saved
	 * @param Closure(array<string, mixed>, list<string>, PolicyContext): void|null $compositeValidator Checks applied to the whole composite family before any key is saved
	 * @param array<string, mixed>|Closure(PolicyContext): array<string, mixed> $resolvedStateMeta
	 * @param Closure(mixed, mixed, PolicyContext): void|null $delegatedValueValidator
	 * @param Closure(PolicyContext, ?PolicyLayer): bool|null $visibleGroupCountFilter
	 * @param Closure(PolicyContext, ?PolicyLayer, array<array-key, PolicyLayer>): bool|null $groupPolicyManager
	 * @param Closure(PolicyContext, ?PolicyLayer, PolicyLayer): bool|null $systemCreatedGroupRuleEditor
	 * @param list<string> $supportedScopes
	 * @param list<string> $compositeChildren
	 * @param bool $retainDefaultInGroupChoices Keep valid defaults in delegated value-choice group options; false preserves sentinel semantics
	 */
	public function __construct(
		private string $key,
		private mixed $defaultSystemValue,
		array|Closure $allowedValues,
		private bool $supportsRequestOverride,
		private string $requestLifecycle,
		?Closure $normalizer = null,
		?Closure $validator = null,
		private ?string $appConfigKey = null,
		private string $resolutionMode = self::RESOLUTION_MODE_RESOLVED,
		private bool $supportsUserPreference = true,
		array|Closure $resolvedStateMeta = [],
		?Closure $visibleGroupCountFilter = null,
		?Closure $groupPolicyManager = null,
		?Closure $systemCreatedGroupRuleEditor = null,
		private bool $supportsGroupAdminDelegation = false,
		?Closure $delegatedValueValidator = null,
		private array $supportedScopes = [self::SCOPE_SYSTEM, self::SCOPE_GROUP, self::SCOPE_USER],
		private bool $backendOnly = false,
		private bool $helper = false,
		private ?string $parentPolicyKey = null,
		private array $compositeChildren = [],
		?Closure $persistenceValidator = null,
		?Closure $compositeValidator = null,
		private bool $retainDefaultInGroupChoices = false,
	) {
		$this->allowedValuesResolver = $allowedValues;
		$this->normalizer = $normalizer;
		$this->validator = $validator;
		$this->persistenceValidator = $persistenceValidator;
		$this->compositeValidator = $compositeValidator;
		$this->resolvedStateMetaResolver = $resolvedStateMeta;
		$this->visibleGroupCountFilterResolver = $visibleGroupCountFilter;
		$this->groupPolicyManagerResolver = $groupPolicyManager;
		$this->systemCreatedGroupRuleEditorResolver = $systemCreatedGroupRuleEditor;
		$this->delegatedValidator = $delegatedValueValidator;
	}

	#[\Override]
	public function key(): string {
		return $this->key;
	}

	#[\Override]
	public function resolutionMode(): string {
		return $this->resolutionMode;
	}

	#[\Override]
	public function retainDefaultInGroupChoices(): bool {
		return $this->retainDefaultInGroupChoices;
	}

	/** @return list<string> */
	#[\Override]
	public function supportedScopes(): array {
		return $this->supportedScopes;
	}

	#[\Override]
	public function supportsScope(string $scope): bool {
		return in_array($scope, $this->supportedScopes, true);
	}

	#[\Override]
	public function getAppConfigKey(): string {
		return $this->appConfigKey ?? $this->key;
	}

	#[\Override]
	public function getUserPreferenceKey(): string {
		return 'policy.' . $this->key;
	}

	#[\Override]
	public function isBackendOnly(): bool {
		return $this->backendOnly;
	}

	#[\Override]
	public function isHelper(): bool {
		return $this->helper;
	}

	#[\Override]
	public function parentPolicyKey(): ?string {
		return $this->parentPolicyKey;
	}

	/** @return list<string> */
	#[\Override]
	public function compositeChildren(): array {
		return $this->compositeChildren;
	}

	#[\Override]
	public function normalizeValue(mixed $rawValue): mixed {
		if ($this->normalizer instanceof Closure) {
			return ($this->normalizer)($rawValue);
		}

		return $rawValue;
	}

	#[\Override]
	public function validateValue(mixed $value, PolicyContext $context): void {
		if ($this->validator instanceof Closure) {
			($this->validator)($value, $context);
			return;
		}

		// Empty allowedValues means "no explicit restriction" for this policy key.
		if ($this->allowedValues($context) === []) {
			return;
		}

		if (!in_array($value, $this->allowedValues($context), true)) {
			throw new \InvalidArgumentException(sprintf('Invalid value for %s', $this->key));
		}
	}

	#[\Override]
	public function validateValueForPersistence(mixed $value, PolicyContext $context): void {
		$this->validateValue($value, $context);
		if ($this->persistenceValidator instanceof Closure) {
			($this->persistenceValidator)($value, $context);
		}
	}

	#[\Override]
	public function validateCompositeValuesForPersistence(array $normalizedValues, array $submittedKeys, PolicyContext $context): void {
		if ($this->compositeValidator instanceof Closure) {
			($this->compositeValidator)($normalizedValues, $submittedKeys, $context);
		}
	}

	#[\Override]
	public function allowedValues(PolicyContext $context): array {
		if ($this->allowedValuesResolver instanceof Closure) {
			return ($this->allowedValuesResolver)($context);
		}

		return $this->allowedValuesResolver;
	}

	#[\Override]
	public function defaultSystemValue(): mixed {
		return $this->defaultSystemValue;
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function resolvedStateMeta(PolicyContext $context): array {
		if ($this->resolvedStateMetaResolver instanceof Closure) {
			return ($this->resolvedStateMetaResolver)($context);
		}

		return $this->resolvedStateMetaResolver;
	}

	#[\Override]
	public function supportsUserPreference(): bool {
		return $this->supportsUserPreference;
	}

	#[\Override]
	public function supportsRequestOverride(): bool {
		return $this->supportsRequestOverride;
	}

	#[\Override]
	public function requestLifecycle(): string {
		return $this->requestLifecycle;
	}

	#[\Override]
	public function shouldFilterVisibleGroupCountsForActor(PolicyContext $context, ?PolicyLayer $systemPolicy): bool {
		if ($this->visibleGroupCountFilterResolver instanceof Closure) {
			return ($this->visibleGroupCountFilterResolver)($context, $systemPolicy);
		}

		if ($context->getActorRole()->canManageSystemPolicies) {
			return false;
		}

		return !$this->hasExplicitSystemGroupManagementDelegation($systemPolicy);
	}

	/** @param list<PolicyLayer> $groupLayers */
	#[\Override]
	public function canCurrentActorManageGroupPolicy(PolicyContext $context, ?PolicyLayer $systemPolicy, array $groupLayers): bool {
		if ($this->groupPolicyManagerResolver instanceof Closure) {
			return ($this->groupPolicyManagerResolver)($context, $systemPolicy, $groupLayers);
		}

		$actorRole = $context->getActorRole();
		if ($actorRole->canManageSystemPolicies) {
			return true;
		}

		if (!$actorRole->canManageGroupPolicies) {
			return false;
		}

		return $this->hasExplicitSystemGroupManagementDelegation($systemPolicy);
	}

	#[\Override]
	public function canCurrentActorEditSystemCreatedGroupPolicy(PolicyContext $context, ?PolicyLayer $systemPolicy, PolicyLayer $existingPolicy): bool {
		if ($this->systemCreatedGroupRuleEditorResolver instanceof Closure) {
			return ($this->systemCreatedGroupRuleEditorResolver)($context, $systemPolicy, $existingPolicy);
		}

		return true;
	}

	private function hasExplicitSystemGroupManagementDelegation(?PolicyLayer $systemPolicy): bool {
		return $systemPolicy instanceof PolicyLayer
			&& $systemPolicy->getScope() === 'global'
			&& $systemPolicy->isAllowChildOverride();
	}

	#[\Override]
	public function supportsGroupAdminDelegation(): bool {
		return $this->supportsGroupAdminDelegation;
	}

	#[\Override]
	public function validateGroupAdminDelegatedValue(
		mixed $proposedNormalizedValue,
		mixed $parentSeedNormalizedValue,
		PolicyContext $context,
	): void {
		if ($this->delegatedValidator instanceof Closure) {
			($this->delegatedValidator)($proposedNormalizedValue, $parentSeedNormalizedValue, $context);
		}
	}
}
