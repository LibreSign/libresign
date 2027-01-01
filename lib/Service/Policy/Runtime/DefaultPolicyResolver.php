<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy\Runtime;

use OCA\Libresign\Service\Policy\Contract\IPolicyDefinition;
use OCA\Libresign\Service\Policy\Contract\IPolicyResolver;
use OCA\Libresign\Service\Policy\Contract\IPolicySource;
use OCA\Libresign\Service\Policy\Model\PolicyContext;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;

final class DefaultPolicyResolver implements IPolicyResolver {
	public function __construct(
		private IPolicySource $source,
	) {
	}

	#[\Override]
	public function resolve(IPolicyDefinition $definition, PolicyContext $context): ResolvedPolicy {
		return $this->resolveCore(
			$definition,
			$context,
			$this->source->loadGroupPolicies($definition->key(), $context),
			$this->source->loadUserPolicy($definition->key(), $context),
			$this->source->loadUserPreference($definition->key(), $context),
		);
	}

	/**
	 * @param list<PolicyLayer> $groupLayers Pre-fetched group layers (avoids repeat DB calls in bulk resolution)
	 */
	private function resolveCore(
		IPolicyDefinition $definition,
		PolicyContext $context,
		array $groupLayers,
		?PolicyLayer $userPolicy,
		?PolicyLayer $userPreference,
	): ResolvedPolicy {
		$policyKey = $definition->key();
		$resolved = (new ResolvedPolicy())
			->setPolicyKey($policyKey)
			->setAllowedValues($definition->allowedValues($context));

		$systemLayer = $this->source->loadSystemPolicy($policyKey);

		$currentValue = $definition->defaultSystemValue();
		$currentSourceScope = 'system';
		$currentBlockedBy = null;
		$canOverrideBelow = false;
		$visible = true;
		$actorRole = $context->getActorRole();
		$currentActorCanManageSystemPolicies = $actorRole->canManageSystemPolicies;
		$currentActorCanManageGroupPolicies = $actorRole->canManageGroupPolicies && $actorRole->manageableGroupCount > 0;
		// Lower-level rule creation is closed by default for implicit system defaults,
		// but remains available when the system explicitly delegates downward.
		$isSystemExplicitlyGrantedForDescendantRules = $systemLayer instanceof PolicyLayer
			&& $systemLayer->getScope() === 'global'
			&& $systemLayer->isAllowChildOverride();

		if ($systemLayer instanceof PolicyLayer) {
			[$currentValue, $currentSourceScope, $canOverrideBelow, $visible] = $this->applyLayer(
				$definition,
				$resolved,
				$systemLayer,
				$context,
				$currentValue,
				$currentSourceScope,
				true,
				$visible,
			);
		}

		if ($definition->resolutionMode() === 'value_choice') {
			[$currentValue, $currentSourceScope, $canOverrideBelow, $visible] = $this->applyValueChoiceGroupLayers(
				$definition,
				$resolved,
				$groupLayers,
				$context,
				$currentValue,
				$currentSourceScope,
				$canOverrideBelow,
				$visible,
			);
		} else {
			$layersToApply = $definition->resolutionMode() === PolicySpec::RESOLUTION_MODE_DENY_WINS
				? $this->combineDenyWinsGroupLayers($definition, $groupLayers)
				: $groupLayers;
			foreach ($layersToApply as $layer) {
				[$currentValue, $currentSourceScope, $canOverrideBelow, $visible] = $this->applyLayer(
					$definition,
					$resolved,
					$layer,
					$context,
					$currentValue,
					$currentSourceScope,
					$canOverrideBelow,
					$visible,
				);
			}
		}

		if ($userPolicy instanceof PolicyLayer && $definition->supportsScope(PolicySpec::SCOPE_USER)) {
			$canOverrideAtGroupScope = $canOverrideBelow;
			$hasConfiguredGroupLayer = $groupLayers !== [];
			[$currentValue, $currentSourceScope, $canOverrideBelow, $visible] = $this->applyLayer(
				$definition,
				$resolved,
				$userPolicy,
				$context,
				$currentValue,
				$currentSourceScope,
				$canOverrideBelow,
				$visible,
			);
		} else {
			$canOverrideAtGroupScope = $canOverrideBelow;
			$hasConfiguredGroupLayer = $groupLayers !== [];
		}

		$inheritedValue = $currentValue;

		if ($userPreference instanceof PolicyLayer) {
			if (!$definition->supportsUserPreference()) {
				$this->source->clearUserPreference($policyKey, $context);
				$resolved->setPreferenceWasCleared(true);
			} elseif ($this->canApplyLowerLayer($definition, $resolved, $userPreference, $canOverrideBelow, $visible, $context)) {
				$currentValue = $definition->normalizeValue($userPreference->getValue());
				$definition->validateValue($currentValue, $context);
				$currentSourceScope = $userPreference->getScope();
			} else {
				$this->source->clearUserPreference($policyKey, $context);
				$currentBlockedBy = $currentSourceScope;
				$resolved->setPreferenceWasCleared(true);
			}
		}

		$canActorOverrideBelowUserScope = $definition->supportsScope(PolicySpec::SCOPE_USER)
			&& $visible
			&& $canOverrideBelow
			&& (
				$currentActorCanManageSystemPolicies
				|| $isSystemExplicitlyGrantedForDescendantRules
				|| $hasConfiguredGroupLayer
			);
		$canUseAsRequestOverride = $canActorOverrideBelowUserScope && $definition->supportsRequestOverride();

		$requestOverride = $this->source->loadRequestOverride($policyKey, $context);
		if ($requestOverride instanceof PolicyLayer) {
			// Checked here, not only by the file policy appliers. A value the current
			// actor submits needs the actor's permission; a value the document stored
			// earlier was authorized when it was submitted, so replaying it does not
			// depend on who resolves it now.
			$isRequestOverrideAuthorized = $context->isStoredRequestOverride($policyKey)
				? $definition->supportsRequestOverride()
				: $canUseAsRequestOverride;
			if ($isRequestOverrideAuthorized
				&& $this->canApplyLowerLayer($definition, $resolved, $requestOverride, $canOverrideBelow, $visible, $context)
			) {
				$currentValue = $definition->normalizeValue($requestOverride->getValue());
				$definition->validateValue($currentValue, $context);
				$currentSourceScope = $requestOverride->getScope();
			} elseif ($currentBlockedBy === null) {
				$currentBlockedBy = $currentSourceScope;
			}
		}

		$canCreateDescendantRules = (
			$definition->supportsScope(PolicySpec::SCOPE_GROUP)
			|| $definition->supportsScope(PolicySpec::SCOPE_USER)
		)
			&& $visible
			&& $canOverrideBelow
			&& (
				$currentActorCanManageSystemPolicies
				|| (
					$currentActorCanManageGroupPolicies
					&& (
						$isSystemExplicitlyGrantedForDescendantRules
						|| $hasConfiguredGroupLayer
					)
				)
			);

		$resolved
			->setMeta($this->buildResolvedStateMeta($definition, $context, $canCreateDescendantRules))
			->setEffectiveValue($currentValue)
			->setInheritedValue($inheritedValue)
			->setSourceScope($currentSourceScope)
			->setVisible($visible)
			->setEditableByCurrentActor(
				$visible
				&& $definition->supportsScope(PolicySpec::SCOPE_GROUP)
				&& $definition->canCurrentActorManageGroupPolicy($context, $systemLayer, $groupLayers)
			)
			->setCanSaveAsUserDefault($canActorOverrideBelowUserScope && $definition->supportsUserPreference())
			->setCanUseAsRequestOverride($canUseAsRequestOverride)
			->setBlockedBy($currentBlockedBy);

		return $resolved;
	}

	/** @return array<string, mixed> */
	private function buildResolvedStateMeta(IPolicyDefinition $definition, PolicyContext $context, bool $canCreateDescendantRules): array {
		$meta = [
			'appConfigKey' => $definition->getAppConfigKey(),
			'userPreferenceKey' => $definition->getUserPreferenceKey(),
			'defaultSystemValue' => $definition->defaultSystemValue(),
			'resolutionMode' => $definition->resolutionMode(),
			'supportsUserPreference' => $definition->supportsUserPreference(),
			'supportsGroupAdminDelegation' => $definition->supportsGroupAdminDelegation(),
			'supportedScopes' => $definition->supportedScopes(),
			'backendOnly' => $definition->isBackendOnly(),
			'helper' => $definition->isHelper(),
		];

		if ($definition->parentPolicyKey() !== null) {
			$meta['parentPolicyKey'] = $definition->parentPolicyKey();
		}

		if ($definition->compositeChildren() !== []) {
			$meta['compositeChildren'] = $definition->compositeChildren();
		}

		$meta = array_merge($meta, $definition->resolvedStateMeta($context));

		if ($canCreateDescendantRules) {
			$meta['canCreateDescendantRules'] = true;
		}

		return $meta;
	}

	/**
	 * Groups are peers, so their order must not decide. One denial denies, and
	 * one locked or hidden rule locks or hides the result.
	 *
	 * @param list<PolicyLayer> $layers
	 * @return list<PolicyLayer>
	 */
	private function combineDenyWinsGroupLayers(IPolicyDefinition $definition, array $layers): array {
		$layers = array_values(array_filter(
			$layers,
			static fn (PolicyLayer $layer): bool => $layer->getValue() !== null,
		));
		if (count($layers) < 2) {
			return $layers;
		}

		$value = true;
		$allowChildOverride = true;
		$visibleToChild = true;
		foreach ($layers as $layer) {
			$value = $value && $definition->normalizeValue($layer->getValue()) === true;
			$allowChildOverride = $allowChildOverride && $layer->isAllowChildOverride();
			$visibleToChild = $visibleToChild && $layer->isVisibleToChild();
		}

		return [
			(new PolicyLayer())
				->setScope(PolicySpec::SCOPE_GROUP)
				->setValue($value)
				->setAllowChildOverride($allowChildOverride)
				->setVisibleToChild($visibleToChild)
				->setAllowedValues($allowChildOverride ? [] : [$value]),
		];
	}

	/**
	 * @param list<PolicyLayer> $layers
	 * @return array{0: mixed, 1: string, 2: bool, 3: bool}
	 */
	private function applyValueChoiceGroupLayers(
		IPolicyDefinition $definition,
		ResolvedPolicy $resolved,
		array $layers,
		PolicyContext $context,
		mixed $currentValue,
		string $currentSourceScope,
		bool $canOverrideBelow,
		bool $visible,
	): array {
		if ($layers === [] || !$visible || !$canOverrideBelow) {
			return [$currentValue, $currentSourceScope, $canOverrideBelow, $visible];
		}

		$upstreamAllowedValues = $resolved->getAllowedValues();
		$combinedChoices = [];
		$groupDefaultValues = [];
		$hasVisibleLayer = false;

		foreach ($layers as $layer) {
			if (!$layer->isVisibleToChild()) {
				continue;
			}

			$hasVisibleLayer = true;
			$layerChoices = $this->resolveValueChoiceLayerChoices($definition, $layer, $upstreamAllowedValues, $context);
			$combinedChoices = $this->mergeUnionAllowedValues(
				$definition->allowedValues($context),
				$combinedChoices,
				$layerChoices,
			);

			$normalizedDefault = $definition->normalizeValue($layer->getValue());
			if ($layer->getValue() !== null && in_array($normalizedDefault, $combinedChoices, true) && !in_array($normalizedDefault, $groupDefaultValues, true)) {
				$groupDefaultValues[] = $normalizedDefault;
			}
		}

		if (!$hasVisibleLayer || $combinedChoices === []) {
			return [$currentValue, $currentSourceScope, false, $hasVisibleLayer];
		}

		$resolved->setAllowedValues($combinedChoices);

		return [
			$this->pickValueChoiceDefault($definition, $currentValue, $combinedChoices, $groupDefaultValues, $context),
			'group',
			count($combinedChoices) > 1,
			true,
		];
	}

	#[\Override]
	/** @param list<IPolicyDefinition> $definitions */
	public function resolveMany(array $definitions, PolicyContext $context): array {
		$validDefinitions = array_filter(
			$definitions,
			static fn (mixed $d): bool => $d instanceof IPolicyDefinition,
		);

		$policyKeys = array_map(
			static fn (IPolicyDefinition $d): string => $d->key(),
			$validDefinitions,
		);

		$allGroupLayers = $this->source->loadAllGroupPolicies($policyKeys, $context);
		$allUserPolicies = $this->source->loadAllUserPolicies($policyKeys, $context);
		$allUserPrefs = $this->source->loadAllUserPreferences($policyKeys, $context);

		$resolved = [];
		foreach ($validDefinitions as $definition) {
			$key = $definition->key();
			$resolved[$key] = $this->resolveCore(
				$definition,
				$context,
				$allGroupLayers[$key] ?? [],
				$allUserPolicies[$key] ?? null,
				$allUserPrefs[$key] ?? null,
			);
		}

		return $resolved;
	}

	private function applyLayer(
		IPolicyDefinition $definition,
		ResolvedPolicy $resolved,
		PolicyLayer $layer,
		PolicyContext $context,
		mixed $currentValue,
		string $currentSourceScope,
		bool $canOverrideBelow,
		bool $visible,
	): array {
		$visible = $visible && $layer->isVisibleToChild();
		$resolved->setAllowedValues($this->mergeAllowedValues($resolved->getAllowedValues(), $layer->getAllowedValues()));

		if ($layer->getValue() !== null && $canOverrideBelow) {
			$normalized = $definition->normalizeValue($layer->getValue());
			try {
				$definition->validateValue($normalized, $context);
			} catch (\InvalidArgumentException) {
				// Stored config value is invalid (e.g. leftover from an unconfigured
				// or migrated state). Skip this layer and keep the current/default value.
				return [$currentValue, $currentSourceScope, $layer->isAllowChildOverride(), $visible];
			}
			$currentValue = $normalized;
			$currentSourceScope = $layer->getScope();
		}

		$canOverrideBelow = $canOverrideBelow && $layer->isAllowChildOverride();

		return [$currentValue, $currentSourceScope, $canOverrideBelow, $visible];
	}

	private function canApplyLowerLayer(
		IPolicyDefinition $definition,
		ResolvedPolicy $resolved,
		PolicyLayer $layer,
		bool $canOverrideBelow,
		bool $visible,
		PolicyContext $context,
	): bool {
		if (!$visible || !$canOverrideBelow || $layer->getValue() === null) {
			return false;
		}

		$value = $definition->normalizeValue($layer->getValue());
		$allowedValues = $resolved->getAllowedValues();
		if ($allowedValues !== [] && !in_array($value, $allowedValues, true)) {
			return false;
		}

		$definition->validateValue($value, $context);
		return true;
	}

	/** @param list<mixed> $currentAllowedValues
	 * @param list<mixed> $layerAllowedValues
	 * @return list<mixed>
	 */
	private function mergeAllowedValues(array $currentAllowedValues, array $layerAllowedValues): array {
		if ($layerAllowedValues === []) {
			return $currentAllowedValues;
		}

		if ($currentAllowedValues === []) {
			return $layerAllowedValues;
		}

		return array_values(array_intersect($currentAllowedValues, $layerAllowedValues));
	}

	/**
	 * @param list<mixed> $upstreamAllowedValues
	 * @return list<mixed>
	 */
	private function resolveValueChoiceLayerChoices(
		IPolicyDefinition $definition,
		PolicyLayer $layer,
		array $upstreamAllowedValues,
		PolicyContext $context,
	): array {
		if ($layer->isAllowChildOverride()) {
			$choices = $layer->getAllowedValues() === []
				? $upstreamAllowedValues
				: array_values(array_intersect($upstreamAllowedValues, $layer->getAllowedValues()));

			if ($definition->retainDefaultInGroupChoices()) {
				return $choices;
			}

			$defaultValue = $definition->normalizeValue($definition->defaultSystemValue());
			return array_values(array_filter(
				$choices,
				static fn (mixed $choice): bool => $choice !== $defaultValue,
			));
		}

		if ($layer->getValue() === null) {
			return [];
		}

		$value = $definition->normalizeValue($layer->getValue());
		if ($upstreamAllowedValues !== [] && !in_array($value, $upstreamAllowedValues, true)) {
			return [];
		}

		$definition->validateValue($value, $context);
		return [$value];
	}

	/**
	 * @param list<mixed> $canonicalOrder
	 * @param list<mixed> $currentValues
	 * @param list<mixed> $newValues
	 * @return list<mixed>
	 */
	private function mergeUnionAllowedValues(array $canonicalOrder, array $currentValues, array $newValues): array {
		$merged = [];
		foreach ($canonicalOrder as $candidate) {
			if ((in_array($candidate, $currentValues, true) || in_array($candidate, $newValues, true)) && !in_array($candidate, $merged, true)) {
				$merged[] = $candidate;
			}
		}

		foreach ([$currentValues, $newValues] as $values) {
			foreach ($values as $candidate) {
				if (!in_array($candidate, $merged, true)) {
					$merged[] = $candidate;
				}
			}
		}

		return $merged;
	}

	/**
	 * @param list<mixed> $allowedValues
	 * @param list<mixed> $groupDefaultValues
	 */
	private function pickValueChoiceDefault(
		IPolicyDefinition $definition,
		mixed $currentValue,
		array $allowedValues,
		array $groupDefaultValues,
		PolicyContext $context,
	): mixed {
		$normalizedCurrentValue = $definition->normalizeValue($currentValue);
		$defaultValue = $definition->normalizeValue($definition->defaultSystemValue());

		if (count($groupDefaultValues) === 1 && in_array($groupDefaultValues[0], $allowedValues, true)) {
			return $groupDefaultValues[0];
		}

		if ($normalizedCurrentValue !== $defaultValue && in_array($normalizedCurrentValue, $allowedValues, true)) {
			return $normalizedCurrentValue;
		}

		$orderedAllowedValues = $this->mergeUnionAllowedValues($definition->allowedValues($context), [], $allowedValues);
		return $orderedAllowedValues[0] ?? $normalizedCurrentValue;
	}
}
