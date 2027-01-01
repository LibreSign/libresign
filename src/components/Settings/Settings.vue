<!--
  - SPDX-FileCopyrightText: 2021 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<ul>
		<NcAppNavigationItem
			icon="icon-user"
			:name="t('libresign', 'Account')"
			:to="{name: 'Account'}">
			<template #icon>
				<NcIconSvgWrapper class="account-icon" :path="mdiAccount" :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			v-if="isAuthenticated"
			:name="myCertificatesLabel"
			:to="{name: 'MyCertificates'}">
			<template #icon>
				<NcIconSvgWrapper class="certificates-icon" :path="mdiCertificate" :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			v-if="canManagePreferences"
			:name="t('libresign', 'Preferences')"
			:to="{name: 'Preferences'}">
			<template #icon>
				<NcIconSvgWrapper class="preferences-icon" :path="mdiTuneVariant" :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			v-if="canManagePolicies"
			:name="t('libresign', 'Policies')"
			:to="{name: 'Policies'}">
			<template #icon>
				<NcIconSvgWrapper class="policies-icon" :path="mdiShieldCheckOutline" :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			v-if="isAdmin"
			:name="t('libresign', 'Administration')"
			:href="getAdminRoute()">
			<template #icon>
				<NcIconSvgWrapper class="tune-icon" :path="mdiCogOutline" :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem
			icon="icon-star"
			:name="t('libresign', 'Rate LibreSign  ❤️')"
			href="https://apps.nextcloud.com/apps/libresign#comments">
			<template #icon>
				<NcIconSvgWrapper class="star-icon" :path="mdiStar" :size="20" />
			</template>
		</NcAppNavigationItem>
	</ul>
</template>

<script setup lang="ts">
import type { EffectivePolicyState } from '../../types/index.ts'
import type { RealPolicyPersonalPreferenceContext } from '../../views/Settings/PolicyWorkbench/settings/realTypes.ts'

import {
	mdiAccount,
	mdiCertificate,
	mdiCogOutline,
	mdiShieldCheckOutline,
	mdiStar,
	mdiTuneVariant,
} from '@mdi/js'
import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted } from 'vue'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { usePoliciesStore } from '../../store/policies.ts'
import {
	canRenderPersonalPreferencePolicy,
	canRenderWorkbenchPolicyForGroupAdmin,
	isPolicyVisibleWithExperimentalFeatures,
	isWorkbenchPolicyKey,
} from '../../views/Preferences/personalPreferenceVisibility.ts'
import { realDefinitions } from '../../views/Settings/PolicyWorkbench/settings/realDefinitions.ts'

defineOptions({
	name: 'Settings',
})

const isAdmin = getCurrentUser()?.isAdmin ?? false
const isAuthenticated = getCurrentUser() !== null
// TRANSLATORS Navigation entry opening the page with the certificate actions of the signed-in user.
const myCertificatesLabel = t('libresign', 'My certificates')
const config = loadState<{ can_manage_group_policies?: boolean }>('libresign', 'config', {})
const experimentalFeaturesEnabled = loadState<boolean>('libresign', 'experimental_features', false)
const canManageGroupPolicies = config.can_manage_group_policies === true
const initialEffectivePolicies = loadState('libresign', 'effective_policies', { policies: {} }) as {
	policies?: Record<string, {
		editableByCurrentActor?: boolean
		canSaveAsUserDefault?: boolean
	}>
}
const policiesStore = usePoliciesStore()
const preferenceBehaviorContext: RealPolicyPersonalPreferenceContext = {
	getPolicy: (policyKey: string) => policiesStore.getPolicy(policyKey),
	saveUserPreference: (policyKey: string, value) => policiesStore.saveUserPreference(policyKey, value),
	clearUserPreference: (policyKey: string) => policiesStore.clearUserPreference(policyKey),
}

function getPreferenceBehaviorFor(policyKey: string) {
	return realDefinitions[policyKey as keyof typeof realDefinitions]?.personalPreferenceBehavior
}

function hasManageableWorkbenchPolicy(policies: Record<string, {
		editableByCurrentActor?: boolean
		canSaveAsUserDefault?: boolean
	}> | undefined): boolean {
	if (!policies) {
		return false
	}

	return Object.entries(policies).some(([policyKey, policy]) => {
		return isWorkbenchPolicyKey(policyKey)
			&& isPolicyVisibleWithExperimentalFeatures(policyKey, experimentalFeaturesEnabled)
			&& canRenderWorkbenchPolicyForGroupAdmin(
				policyKey,
				policy as Pick<EffectivePolicyState, 'editableByCurrentActor' | 'canSaveAsUserDefault'>,
			)
	})
}

const canManagePreferences = computed(() => {
	return Object.entries(policiesStore.policies).some(([policyKey, policy]) => {
		const behavior = getPreferenceBehaviorFor(policyKey)
		if (behavior?.shouldRender) {
			return behavior.shouldRender(policy as EffectivePolicyState | null, preferenceBehaviorContext)
		}

		return canRenderPersonalPreferencePolicy(
			policyKey,
			policy as EffectivePolicyState | null,
		)
	})
})

const canManagePolicies = computed(() => {
	if (isAdmin) {
		return true
	}

	if (!canManageGroupPolicies) {
		return false
	}

	return hasManageableWorkbenchPolicy(policiesStore.policies as Record<string, {
		editableByCurrentActor?: boolean
		canSaveAsUserDefault?: boolean
	}>)
	|| hasManageableWorkbenchPolicy(initialEffectivePolicies.policies)
})

onMounted(() => {
	void policiesStore.fetchEffectivePolicies()
})

function getAdminRoute() {
	return generateUrl('settings/admin/libresign')
}

defineExpose({
	getAdminRoute,
	canManagePreferences,
	canManagePolicies,
})
</script>
