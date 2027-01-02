/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

import SignedCopyMailRuleEditor from '../../../../../../views/Settings/PolicyWorkbench/settings/signed-copy-mail/SignedCopyMailRuleEditor.vue'

function lastEmitted(wrapper: ReturnType<typeof mountEditor>): Record<string, unknown> {
	const value = wrapper.emitted('update:modelValue')?.at(-1)?.[0]
	if (typeof value !== 'string') {
		throw new Error('Expected serialized signed copy payload')
	}
	return JSON.parse(value) as Record<string, unknown>
}

function mountEditor(modelValue = '{"enabled":false,"link_validity_days":30}') {
	return mount(SignedCopyMailRuleEditor, {
		props: { modelValue },
		global: {
			stubs: {
				NcCheckboxRadioSwitch: {
					name: 'NcCheckboxRadioSwitch',
					props: ['modelValue', 'type'],
					emits: ['update:modelValue'],
					template: '<button class="switch-stub" @click="$emit(\'update:modelValue\', !modelValue)"><slot /></button>',
				},
				NcTextField: {
					name: 'NcTextField',
					props: ['modelValue', 'label', 'helperText'],
					emits: ['update:modelValue'],
					template: '<label class="text-field-stub"><span>{{ label }}</span><input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>',
				},
			},
		},
	})
}

describe('SignedCopyMailRuleEditor', () => {
	it('hides the validity field while disabled', () => {
		const wrapper = mountEditor()

		expect(wrapper.findAll('.text-field-stub')).toHaveLength(0)
	})

	it('has no archive address field', () => {
		const wrapper = mountEditor('{"enabled":true,"link_validity_days":30}')

		expect(wrapper.findAll('.text-field-stub')).toHaveLength(1)
		expect(wrapper.text()).not.toContain('Archive')
	})

	it('emits the enabled payload when toggled on', async () => {
		const wrapper = mountEditor()

		await wrapper.find('.switch-stub').trigger('click')

		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 30 })
	})

	it('keeps the validity when toggled off', async () => {
		const wrapper = mountEditor('{"enabled":true,"link_validity_days":7}')

		await wrapper.find('.switch-stub').trigger('click')

		expect(lastEmitted(wrapper)).toEqual({ enabled: false, link_validity_days: 7 })
	})

	it('emits the validity inside the supported range', async () => {
		const wrapper = mountEditor('{"enabled":true,"link_validity_days":30}')

		await wrapper.find('.text-field-stub input').setValue('9999')

		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 365 })
	})
})
