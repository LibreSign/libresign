/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ExternalSigningEnabledRuleEditor from '../../../../../../views/Settings/PolicyWorkbench/settings/external-signing/ExternalSigningEnabledRuleEditor.vue'
import { createExternalSigningAdminOcsAdapter } from '../../../../../../services/externalSigningAdminOcs.ts'

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())
vi.mock('../../../../../../views/Settings/ExternalSigning/ExternalSigningAdmin.vue', () => ({
	default: { name: 'ExternalSigningAdmin', props: ['adapter'], template: '<div class="integrations-admin" />' },
}))
vi.mock('../../../../../../services/externalSigningAdminOcs.ts', () => ({
	createExternalSigningAdminOcsAdapter: vi.fn(() => ({ list: vi.fn() })),
}))

function mountEditor(overrides: Record<string, unknown> = {}) {
	return mount(ExternalSigningEnabledRuleEditor, {
		props: {
			modelValue: true,
			editorScope: 'system',
			...overrides,
		},
		global: {
			stubs: {
				NcCheckboxRadioSwitch: { name: 'NcCheckboxRadioSwitch', template: '<div><slot /></div>', emits: ['update:modelValue'] },
				ExternalSigningAdmin: { template: '<div class="integrations-admin" />', props: ['adapter'] },
			},
		},
	})
}

beforeEach(() => vi.clearAllMocks())

describe('external signing policy rule editor', () => {
	it('manages the instance-wide integrations from the rule for everyone', () => {
		const editor = mountEditor()
		expect(editor.find('.integrations-admin').exists()).toBe(true)
		expect(createExternalSigningAdminOcsAdapter).toHaveBeenCalledWith()
	})

	it.each(['group', 'user'])('only allows or denies external signing in a %s rule', (editorScope) => {
		const editor = mountEditor({ editorScope })
		expect(editor.find('.integrations-admin').exists()).toBe(false)
		expect(editor.text()).toContain('Signing services are shared by the whole instance')
		expect(editor.text()).toContain('managed by system administrators')
		expect(editor.text()).not.toContain('Manage them')
		expect(createExternalSigningAdminOcsAdapter).not.toHaveBeenCalled()
	})

	it('explains that the rule follows the account that sent the signature request', () => {
		const editor = mountEditor({ editorScope: 'group' })
		expect(editor.text()).toContain('signature requests sent by the selected accounts or groups')
	})

	it('emits the allow/deny value', async () => {
		const editor = mountEditor({ modelValue: false })
		await editor.findComponent({ name: 'NcCheckboxRadioSwitch' }).vm.$emit('update:modelValue', true)
		expect(editor.emitted('update:modelValue')).toEqual([[true]])
	})
})
