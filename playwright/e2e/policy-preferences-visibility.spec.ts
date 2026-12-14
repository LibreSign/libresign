/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test as base } from '@playwright/test'
import type { APIRequestContext } from '@playwright/test'

import { login } from '../support/nc-login.ts'
import { expandSettingsMenu } from '../support/nc-navigation.ts'
import {
	configureOpenSsl,
	ensureGroupExists,
	ensureUserExists,
	ensureUserInGroup,
	setSystemPolicy,
} from '../support/nc-provisioning.ts'
import {
	clearUserPolicyPreference,
	createAuthenticatedRequestContext,
	getEffectivePolicy,
	getSystemPolicySnapshot,
	restoreSystemPolicySnapshot,
	setGroupPolicyEntry,
	setSystemPolicyEntry,
	waitForPolicyCanSaveAsUserDefault,
} from '../support/policy-api.ts'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

const ADMIN_USER = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const ADMIN_PASSWORD = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'
const END_USER = 'policy-preferences-member'
const DEFAULT_TEST_PASSWORD = '123456'

const test = base.extend<{
	adminRequestContext: APIRequestContext
	endUserRequestContext: APIRequestContext
}>({
	adminRequestContext: async ({ browserName }, use) => {
		if (!browserName) {
			throw new Error('Missing browserName fixture')
		}
		const ctx = await createAuthenticatedRequestContext(ADMIN_USER, ADMIN_PASSWORD)
		await use(ctx)
		await ctx.dispose()
	},
	endUserRequestContext: async ({ browserName }, use) => {
		if (!browserName) {
			throw new Error('Missing browserName fixture')
		}
		const ctx = await createAuthenticatedRequestContext(END_USER, DEFAULT_TEST_PASSWORD)
		await use(ctx)
		await ctx.dispose()
	},
})

test.describe.configure({ retries: 0, timeout: 90000 })

const GROUP_ID = 'policy-preferences-group'
const POLICY_KEY = 'signature_flow'
const FOOTER_POLICY_KEY = 'add_footer'
const REQUEST_SIGN_GROUPS = JSON.stringify({ allowGroups: ['admin', GROUP_ID], denyGroups: [] })
const FOOTER_ENABLED_VALUE = JSON.stringify({
	enabled: true,
	writeQrcodeOnFooter: true,
	validationSite: '',
	customizeFooterTemplate: false,
})
const FOOTER_DISABLED_VALUE = JSON.stringify({
	enabled: false,
	writeQrcodeOnFooter: false,
	validationSite: '',
	customizeFooterTemplate: false,
})

let originalGroupsRequestSignPolicy: SystemPolicySnapshot | null = null
let originalSignatureFlowPolicy: SystemPolicySnapshot | null = null
let originalFooterPolicy: SystemPolicySnapshot | null = null

/**
 * Resets the preference-related policy state to the baseline expected by this
 * scenario before policy delegation is toggled.
 *
 * @param adminRequestContext Authenticated admin API context used to reset system policies.
 * @param endUserRequestContext Authenticated end-user API context used to clear user preferences.
 */
async function resetPolicyPreferencesState(
	adminRequestContext: APIRequestContext,
	endUserRequestContext: APIRequestContext,
): Promise<void> {
	await clearUserPolicyPreference(endUserRequestContext, POLICY_KEY)
	await clearUserPolicyPreference(endUserRequestContext, FOOTER_POLICY_KEY)
	await setSystemPolicyEntry(adminRequestContext, FOOTER_POLICY_KEY, FOOTER_DISABLED_VALUE, true)
	await setSystemPolicyEntry(adminRequestContext, POLICY_KEY, null, true)
}

test.beforeEach(async ({ page, adminRequestContext, endUserRequestContext }) => {
	await ensureUserExists(page.request, END_USER, DEFAULT_TEST_PASSWORD)
	await ensureGroupExists(page.request, GROUP_ID)
	await ensureUserInGroup(page.request, END_USER, GROUP_ID)
	originalGroupsRequestSignPolicy = await getSystemPolicySnapshot(adminRequestContext, 'groups_request_sign')
	originalSignatureFlowPolicy = await getSystemPolicySnapshot(adminRequestContext, POLICY_KEY)
	originalFooterPolicy = await getSystemPolicySnapshot(adminRequestContext, FOOTER_POLICY_KEY)
	await setSystemPolicy(adminRequestContext, 'groups_request_sign', REQUEST_SIGN_GROUPS)
	await configureOpenSsl(adminRequestContext, 'LibreSign Test', {
		C: 'BR',
		OU: ['Organization Unit'],
		ST: 'Rio de Janeiro',
		O: 'LibreSign',
		L: 'Rio de Janeiro',
	})
	await resetPolicyPreferencesState(adminRequestContext, endUserRequestContext)
})

test.afterEach(async ({ adminRequestContext, endUserRequestContext }) => {
	await resetPolicyPreferencesState(adminRequestContext, endUserRequestContext)
	if (originalFooterPolicy) {
		await restoreSystemPolicySnapshot(adminRequestContext, FOOTER_POLICY_KEY, originalFooterPolicy)
	}
	if (originalSignatureFlowPolicy) {
		await restoreSystemPolicySnapshot(adminRequestContext, POLICY_KEY, originalSignatureFlowPolicy)
	}
	if (originalGroupsRequestSignPolicy) {
		await restoreSystemPolicySnapshot(adminRequestContext, 'groups_request_sign', originalGroupsRequestSignPolicy)
	}
	originalGroupsRequestSignPolicy = null
	originalSignatureFlowPolicy = null
	originalFooterPolicy = null
})

test('group member sees Preferences controls only when lower-layer customization is allowed', async ({ page, adminRequestContext, endUserRequestContext }) => {
	await setSystemPolicyEntry(adminRequestContext, POLICY_KEY, 'parallel', true)
	await setGroupPolicyEntry(adminRequestContext, GROUP_ID, POLICY_KEY, 'ordered_numeric', false)
	await setSystemPolicyEntry(adminRequestContext, FOOTER_POLICY_KEY, FOOTER_ENABLED_VALUE, true)
	await setGroupPolicyEntry(adminRequestContext, GROUP_ID, FOOTER_POLICY_KEY, FOOTER_ENABLED_VALUE, false)

	let effectivePolicy = await getEffectivePolicy(endUserRequestContext, POLICY_KEY)
	expect(effectivePolicy?.effectiveValue).toBe('ordered_numeric')
	expect(effectivePolicy?.canSaveAsUserDefault).toBe(false)

	await login(page.request, END_USER, DEFAULT_TEST_PASSWORD)
	await page.goto('./apps/libresign/f/preferences')
	await expandSettingsMenu(page)

	await setGroupPolicyEntry(adminRequestContext, GROUP_ID, POLICY_KEY, 'ordered_numeric', true)

	effectivePolicy = await getEffectivePolicy(endUserRequestContext, POLICY_KEY)
	expect(effectivePolicy?.canSaveAsUserDefault).toBe(true)

	await setGroupPolicyEntry(adminRequestContext, GROUP_ID, FOOTER_POLICY_KEY, FOOTER_ENABLED_VALUE, true)
	await waitForPolicyCanSaveAsUserDefault(endUserRequestContext, FOOTER_POLICY_KEY, true)

	await page.goto('./apps/libresign/f/preferences')
	await expandSettingsMenu(page)

	const enableFooterSwitch = page.locator('.checkbox-radio-switch')
		.filter({ hasText: /Add visible footer(?: with signature details)?/i })
		.first()
	await expect(enableFooterSwitch).toBeVisible({ timeout: 20000 })
	const enableFooterCheckbox = enableFooterSwitch.locator('input[type="checkbox"]').first()
	if (!await enableFooterCheckbox.isChecked()) {
		await enableFooterSwitch.locator('.checkbox-radio-switch__content').first().click()
		await expect(enableFooterCheckbox).toBeChecked()
	}

	const customizeTemplateSwitch = page.locator('.checkbox-radio-switch')
		.filter({ hasText: /Customize footer template/i })
		.first()
	await expect(customizeTemplateSwitch).toBeVisible({ timeout: 20000 })
	const customizeTemplateCheckbox = customizeTemplateSwitch.locator('input[type="checkbox"]').first()
	if (!await customizeTemplateCheckbox.isChecked()) {
		await customizeTemplateSwitch.locator('.checkbox-radio-switch__content').first().click()
		await expect(customizeTemplateCheckbox).toBeChecked()
	}
	const footerTemplateLabel = page.getByText('Footer template', { exact: true })
	await expect(footerTemplateLabel).toBeVisible()
})
