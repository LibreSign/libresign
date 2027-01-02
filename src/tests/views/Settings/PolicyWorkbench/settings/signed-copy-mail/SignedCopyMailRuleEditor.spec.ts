/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SignedCopyMailRuleEditor from '../../../../../../views/Settings/PolicyWorkbench/settings/signed-copy-mail/SignedCopyMailRuleEditor.vue'

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

function lastEmitted(wrapper: ReturnType<typeof mountEditor>): Record<string, unknown> {
	const value = wrapper.emitted('update:modelValue')?.at(-1)?.[0]
	if (typeof value !== 'string') {
		throw new Error('Expected serialized signed copy payload')
	}
	return JSON.parse(value) as Record<string, unknown>
}

function mountEditor(modelValue = '{"enabled":false,"link_validity_days":30}') {
	const wrapper = mount(SignedCopyMailRuleEditor, {
		props: {
			modelValue,
			'onUpdate:modelValue': (next: string) => {
				void wrapper.setProps({ modelValue: next })
			},
		},
		global: {
			stubs: {
				NcCheckboxRadioSwitch: {
					name: 'NcCheckboxRadioSwitch',
					props: ['modelValue', 'type'],
					emits: ['update:modelValue'],
					template: '<button class="switch-stub" @click="$emit(\'update:modelValue\', !modelValue)"><slot /></button>',
				},
			},
		},
	})
	return wrapper
}

async function typeKey(wrapper: ReturnType<typeof mountEditor>, key: string) {
	const input = wrapper.find('input[type="number"]')
	const element = input.element as HTMLInputElement
	element.value = `${element.value}${key}`
	await input.trigger('input')
	await wrapper.vm.$nextTick()
}

async function clearField(wrapper: ReturnType<typeof mountEditor>) {
	const input = wrapper.find('input[type="number"]')
	const element = input.element as HTMLInputElement
	element.value = ''
	await input.trigger('input')
	await wrapper.vm.$nextTick()
}

describe('SignedCopyMailRuleEditor', () => {
	it('hides the validity field while disabled', () => {
		const wrapper = mountEditor()

		expect(wrapper.findAll('input[type="number"]')).toHaveLength(0)
	})

	it('has no archive address field', () => {
		const wrapper = mountEditor('{"enabled":true,"link_validity_days":30}')

		expect(wrapper.findAll('input[type="number"]')).toHaveLength(1)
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

	it.each(['{"enabled":true,"link_validity_days":30}', '{"enabled":true,"link_validity_days":7}'])(
		'allows clearing the validity field and typing 15 with the real NcTextField (%s)',
		async (initialValue) => {
		const wrapper = mountEditor(initialValue)
		const input = wrapper.find('input[type="number"]')

		await clearField(wrapper)
		expect((input.element as HTMLInputElement).value).toBe('')

		await typeKey(wrapper, '1')
		await typeKey(wrapper, '5')
		expect((input.element as HTMLInputElement).value).toBe('15')

		await input.trigger('blur')
		expect((input.element as HTMLInputElement).value).toBe('15')
		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 15 })
		},
	)

	it('clamps 9999 to 365 and restores default 30 on blur when left empty', async () => {
		const wrapper = mountEditor('{"enabled":true,"link_validity_days":30}')
		const input = wrapper.find('input[type="number"]')

		await clearField(wrapper)
		await typeKey(wrapper, '9')
		await typeKey(wrapper, '9')
		await typeKey(wrapper, '9')
		await typeKey(wrapper, '9')
		expect((input.element as HTMLInputElement).value).toBe('9999')
		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 365 })

		await input.trigger('blur')
		expect((input.element as HTMLInputElement).value).toBe('365')
		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 365 })

		await clearField(wrapper)
		await input.trigger('blur')
		expect((input.element as HTMLInputElement).value).toBe('30')
		expect(lastEmitted(wrapper)).toEqual({ enabled: true, link_validity_days: 30 })
	})
})
