<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="identify-methods-editor">
		<div v-if="entries.length === 0" class="identify-methods-editor__empty">
			{{ noIdentificationMethodsAvailableText }}
		</div>

		<div
			v-for="(identifyMethod, index) in entries"
			:key="identifyMethod.name"
			class="identify-methods-editor__method"
			:class="{ 'identify-methods-editor__method--disabled': !identifyMethod.enabled }">
			<div class="identify-methods-editor__method-header">
				<NcCheckboxRadioSwitch
					v-if="canToggleMethodAvailability"
					type="switch"
					class="identify-methods-editor__method-main-toggle"
					:model-value="identifyMethod.enabled"
					@update:modelValue="onMethodToggle(index, $event)">
					{{ identifyMethod.friendly_name ?? identifyMethod.name }}
				</NcCheckboxRadioSwitch>
				<span v-else class="identify-methods-editor__method-main-label">
					{{ identifyMethod.friendly_name ?? identifyMethod.name }}
				</span>

				<div v-if="identifyMethod.enabled" class="identify-methods-editor__requirement-area">
					<NcCheckboxRadioSwitch
						v-if="canAdjustRequirement"
						type="switch"
						class="identify-methods-editor__requirement-switch"
						:model-value="isRequired(identifyMethod)"
						@update:modelValue="onRequirementToggle(index, $event)">
						{{ requiredToSignLabel }}
					</NcCheckboxRadioSwitch>

					<NcCheckboxRadioSwitch
						v-else
						type="switch"
						class="identify-methods-editor__requirement-switch identify-methods-editor__requirement-switch--locked"
						:model-value="true"
						:disabled="true"
						:title="requiredFactorLockedTitle">
						{{ requiredToSignLabel }}
					</NcCheckboxRadioSwitch>
				</div>
			</div>

			<div v-if="identifyMethod.enabled" class="identify-methods-editor__method-details">
				<fieldset v-if="Object.keys(identifyMethod.signatureMethods).length > 0" class="identify-methods-editor__sub-section">
					<legend>{{ confirmationMethodLabel }}</legend>
					<div class="identify-methods-editor__verification-options" role="radiogroup" :aria-label="confirmationMethodLabel">
						<NcCheckboxRadioSwitch
							v-for="(signatureMethod, signatureMethodName) in identifyMethod.signatureMethods"
							:key="signatureMethodName"
							type="radio"
							:name="`verification-method-${identifyMethod.name}-${index}`"
							:value="signatureMethodName"
							:model-value="identifyMethod.signatureMethodEnabled"
							class="identify-methods-editor__verification-switch"
							:class="{ 'identify-methods-editor__verification-switch--selected': identifyMethod.signatureMethodEnabled === signatureMethodName }"
							@update:modelValue="onSignatureMethodChange(index, String($event))">
							{{ getVerificationMethodLabel(identifyMethod.name, signatureMethodName, signatureMethod.label) }}
						</NcCheckboxRadioSwitch>
					</div>
				</fieldset>
			</div>
		</div>

		<div v-if="showGlobalOnboardingToggle" class="identify-methods-editor__global-settings">
			<p class="identify-methods-editor__global-settings-label">
				{{ ruleSettingsLabel }}
			</p>
			<div class="identify-methods-editor__global-onboarding">
				<NcCheckboxRadioSwitch
					type="switch"
					:model-value="canCreateAccount"
					@update:modelValue="onGlobalCanCreateAccountToggle($event)">
					<div class="identify-methods-editor__onboarding-content">
						<span>{{ automaticallyCreateAccountLabel }}</span>
						<p>{{ automaticallyCreateAccountDescription }}</p>
					</div>
				</NcCheckboxRadioSwitch>
			</div>
		</div>
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'

import type { EffectivePoliciesResponse, EffectivePolicyValue } from '../../../../../types/index.ts'

import {
	getEnabledIdentifyMethodNames,
	mergeIdentifyMethodsEntriesWithCatalog,
	normalizeIdentifyMethodsPolicyConfig,
	normalizeIdentifyMethodsPolicy,
	serializeIdentifyMethodsPolicy,
} from './model.ts'
import type { IdentifyMethodPolicyEntry, IdentifyMethodSignatureMethod } from './model.ts'

defineOptions({
	name: 'IdentifyMethodsRuleEditor',
})

const props = withDefaults(defineProps<{
	modelValue?: EffectivePolicyValue
}>(), {
	modelValue: null,
})

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

// TRANSLATORS Empty-state message shown when there are no identification methods available to configure.
const noIdentificationMethodsAvailableText = t('libresign', 'No identification methods available.')
// TRANSLATORS Toggle label indicating that a specific identification factor is required before signing is allowed.
const requiredToSignLabel = t('libresign', 'Required to sign')
// TRANSLATORS Tooltip shown when the "Required to sign" toggle is locked because at least one identification factor must remain mandatory.
const requiredFactorLockedTitle = t('libresign', 'At least one identification factor must remain required.')
// TRANSLATORS Label for selecting which confirmation or verification method is used within an identification factor.
const confirmationMethodLabel = t('libresign', 'Confirmation method')
// TRANSLATORS Section heading for additional rule-wide settings in the identification methods editor.
const ruleSettingsLabel = t('libresign', 'Rule settings')
// TRANSLATORS Toggle label for enabling automatic account creation when a signer does not yet have an account.
const automaticallyCreateAccountLabel = t('libresign', 'Automatically create account')
// TRANSLATORS Toggle description explaining that an account is created automatically for a signer who does not already have one.
const automaticallyCreateAccountDescription = t('libresign', 'Create an account when the signer does not already have one.')
// TRANSLATORS Fallback label for a verification option when no more specific signature-method label is available.
const verificationOptionFallbackLabel = t('libresign', 'Verification option')

const policyConfig = computed(() => normalizeIdentifyMethodsPolicyConfig(props.modelValue ?? null))

const effectivePolicies = loadState<EffectivePoliciesResponse>('libresign', 'effective_policies', { policies: {} })
const isInstanceAdmin = getCurrentUser()?.isAdmin === true
const effectiveIdentifyMethods: EffectivePolicyValue = (() => {
	const identifyMethodsPolicy = effectivePolicies.policies?.identify_methods
	if (!identifyMethodsPolicy || typeof identifyMethodsPolicy !== 'object') {
		return []
	}

	if (identifyMethodsPolicy.effectiveValue === undefined || identifyMethodsPolicy.effectiveValue === null) {
		return []
	}

	return identifyMethodsPolicy.effectiveValue
})()
const identifyMethodsCatalog = normalizeIdentifyMethodsPolicy(effectiveIdentifyMethods)
const delegatedMethodNames = isInstanceAdmin
	? null
	: new Set(getEnabledIdentifyMethodNames(effectiveIdentifyMethods))

const entries = computed<IdentifyMethodPolicyEntry[]>(() => {
	const normalized = mergeIdentifyMethodsEntriesWithCatalog(policyConfig.value.factors, identifyMethodsCatalog)
	const visibleEntries = delegatedMethodNames
		? normalized.filter((entry) => delegatedMethodNames.has(entry.name))
		: normalized
	return ensureSignatureMethodSelection(visibleEntries)
})

const canToggleMethodAvailability = computed(() => entries.value.length > 1)

const signatureMethodLabelsByMethod = new Map<string, Map<string, string>>()
const signatureMethodLabelsGlobal = new Map<string, string>()
for (const identifyMethod of identifyMethodsCatalog) {
	const labels = new Map<string, string>()
	for (const [signatureMethodName, rawSignatureMethodConfig] of Object.entries(identifyMethod.signatureMethods)) {
		const signatureMethodLabel = rawSignatureMethodConfig.label
		if (typeof signatureMethodLabel === 'string' && signatureMethodLabel.trim().length > 0) {
			labels.set(signatureMethodName, signatureMethodLabel)
			if (!signatureMethodLabelsGlobal.has(signatureMethodName)) {
				signatureMethodLabelsGlobal.set(signatureMethodName, signatureMethodLabel)
			}
		}
	}

	if (labels.size > 0) {
		signatureMethodLabelsByMethod.set(identifyMethod.name, labels)
	}
}

const methodsSupportingAccountCreation = new Set<string>(['email'])

const showGlobalOnboardingToggle = computed(() => entries.value.some((entry: IdentifyMethodPolicyEntry) => methodsSupportingAccountCreation.has(entry.name)))
const canCreateAccount = computed(() => policyConfig.value.global.canCreateAccount ?? false)

const enabledCount = computed(() => entries.value.filter((entry: IdentifyMethodPolicyEntry) => entry.enabled).length)
const canAdjustRequirement = computed(() => enabledCount.value > 1)

function onMethodToggle(index: number, enabled: boolean): void {
	const nextEntries = [...entries.value]
	nextEntries[index] = {
		...nextEntries[index],
		enabled,
	}
	emit('update:modelValue', serializeIdentifyMethodsPolicy(ensureSignatureMethodSelection(nextEntries), policyConfig.value.global))
}

function onRequirementToggle(index: number, required: boolean): void {
	const nextEntries = [...entries.value]
	nextEntries[index] = {
		...nextEntries[index],
		requirement: required ? 'required' : 'optional',
	}
	emit('update:modelValue', serializeIdentifyMethodsPolicy(ensureSignatureMethodSelection(nextEntries), policyConfig.value.global))
}

function onSignatureMethodChange(index: number, signatureMethodName: string): void {
	const nextEntries = [...entries.value]
	nextEntries[index] = {
		...nextEntries[index],
		signatureMethodEnabled: signatureMethodName,
	}
	emit('update:modelValue', serializeIdentifyMethodsPolicy(ensureSignatureMethodSelection(nextEntries), policyConfig.value.global))
}

function onGlobalCanCreateAccountToggle(canCreateAccount: boolean): void {
	emit('update:modelValue', serializeIdentifyMethodsPolicy(entries.value, {
		...policyConfig.value.global,
		canCreateAccount,
	}))
}

function isRequired(entry: IdentifyMethodPolicyEntry): boolean {
	return entry.requirement === 'required'
}

function getVerificationMethodLabel(identifyMethodName: string, signatureMethodName: string, fallbackLabel?: string): string {
	if (typeof fallbackLabel === 'string' && fallbackLabel.trim().length > 0) {
		return fallbackLabel
	}

	const catalogLabel = signatureMethodLabelsByMethod.get(identifyMethodName)?.get(signatureMethodName)
	if (catalogLabel) {
		return catalogLabel
	}

	const globalCatalogLabel = signatureMethodLabelsGlobal.get(signatureMethodName)
	if (globalCatalogLabel) {
		return globalCatalogLabel
	}

	return verificationOptionFallbackLabel
}

function ensureSignatureMethodSelection(entries: IdentifyMethodPolicyEntry[]): IdentifyMethodPolicyEntry[] {
	return entries.map((entry) => {
		const signatureMethodNames = Object.keys(entry.signatureMethods)
		if (signatureMethodNames.length === 0) {
			return {
				...entry,
				signatureMethodEnabled: undefined,
			}
		}

		let selectedSignatureMethod = entry.signatureMethodEnabled
		if (!selectedSignatureMethod || !signatureMethodNames.includes(selectedSignatureMethod)) {
			selectedSignatureMethod = signatureMethodNames.find((signatureMethodName) => entry.signatureMethods[signatureMethodName]?.enabled)
				?? signatureMethodNames[0]
		}

		const signatureMethods = signatureMethodNames.reduce<Record<string, IdentifyMethodSignatureMethod>>((result, signatureMethodName) => {
			result[signatureMethodName] = {
				...entry.signatureMethods[signatureMethodName],
				enabled: signatureMethodName === selectedSignatureMethod,
			}
			return result
		}, {})

		return {
			...entry,
			signatureMethods,
			signatureMethodEnabled: selectedSignatureMethod,
		}
	})
}
</script>

<style scoped lang="scss">
.identify-methods-editor {
	display: flex;
	flex-direction: column;
	gap: 0.2rem;
}

.identify-methods-editor__empty {
	color: var(--color-text-maxcontrast);
	font-size: 0.9rem;
}

.identify-methods-editor__method {
	display: flex;
	flex-direction: column;
	gap: 0.08rem;
	padding: 0.24rem 0.38rem;
	border: 1px solid var(--color-border);
	border-radius: 8px;
	background-color: color-mix(in srgb, var(--color-main-background) 92%, var(--color-background-darker));
	transition: opacity 0.15s ease;
}

.identify-methods-editor__method--disabled {
	opacity: 0.52;
	background-color: transparent;
	min-height: 2.1rem;
	justify-content: center;
}

.identify-methods-editor__method-header {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 0.28rem;
	flex-wrap: wrap;

	:deep(.checkbox-radio-switch) {
		margin: 0;
	}
}

.identify-methods-editor__method-main-toggle {
	flex: 1 1 auto;

	:deep(.checkbox-content) {
		font-weight: 500;
	}
}

.identify-methods-editor__method-main-label {
	flex: 1 1 auto;
	font-size: 0.95rem;
	font-weight: 500;
	line-height: 1.4;
	color: var(--color-main-text);
	padding: 0.24rem 0;
}

.identify-methods-editor__requirement-area {
	flex-shrink: 0;
	display: inline-flex;
	align-items: center;
	margin-top: 0.05rem;
}

.identify-methods-editor__requirement-switch {
	:deep(.checkbox-radio-switch) {
		--checkbox-padding: 0.24rem 0;
	}

	:deep(.checkbox-content) {
		font-size: 0.73rem;
		font-weight: 400;
		color: var(--color-text-maxcontrast);
		opacity: 0.75;
	}
}

.identify-methods-editor__requirement-switch--locked {
	cursor: help;

	:deep(.checkbox-content) {
		opacity: 0.55;
	}
}

.identify-methods-editor__method-details {
	display: flex;
	flex-direction: column;
	gap: 0.1rem;
}

.identify-methods-editor__sub-section {
	display: flex;
	flex-direction: column;
	gap: 0.03rem;
	border: 0;
	margin: 0 0 0 0.86rem;
	padding: 0;

	:deep(.checkbox-radio-switch) {
		margin: 0;
	}
}

.identify-methods-editor__sub-section legend {
	padding: 0;
	margin-bottom: 0;
	font-weight: 500;
	font-size: 0.73rem;
	color: var(--color-text-maxcontrast);
	opacity: 0.78;
}

.identify-methods-editor__verification-options {
	display: flex;
	flex-direction: column;
	gap: 0.05rem;
}

.identify-methods-editor__verification-switch {
	:deep(.checkbox-radio-switch) {
		margin: 0;
	}

	:deep(.checkbox-content) {
		font-size: 0.77rem;
		line-height: 1.28;
		color: var(--color-text-maxcontrast);
		opacity: 0.88;
		white-space: normal;
		word-break: break-word;
	}
}

.identify-methods-editor__verification-switch--selected {
	:deep(.checkbox-content) {
		opacity: 1;
		font-weight: 500;
	}
}

.identify-methods-editor__global-settings {
	padding-top: 0.3rem;
	margin-top: 0.12rem;
	border-top: 1px solid color-mix(in srgb, var(--color-border) 65%, transparent);
	display: flex;
	flex-direction: column;
	gap: 0.06rem;
}

.identify-methods-editor__global-settings-label {
	margin: 0;
	font-size: 0.7rem;
	font-weight: 600;
	letter-spacing: 0.05em;
	text-transform: uppercase;
	color: var(--color-text-maxcontrast);
	opacity: 0.7;
}

.identify-methods-editor__global-onboarding {
	:deep(.checkbox-radio-switch) {
		--checkbox-padding: 0.24rem 0;
		margin: 0;
	}
}

.identify-methods-editor__onboarding-content {
	display: flex;
	flex-direction: column;
	gap: 0.08rem;

	span {
		font-size: 0.85rem;
		font-weight: 500;
		color: var(--color-main-text);
	}

	p {
		margin: 0;
		font-size: 0.77rem;
		font-weight: 400;
		color: var(--color-text-maxcontrast);
		opacity: 0.8;
		line-height: 1.32;
	}
}
</style>
