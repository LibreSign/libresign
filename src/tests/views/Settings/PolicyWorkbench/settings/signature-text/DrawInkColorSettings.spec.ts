/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { createL10nMock } from '../../../../../testHelpers/l10n.js'
import DrawInkColorSettings from '../../../../../../views/Settings/PolicyWorkbench/settings/signature-text/DrawInkColorSettings.vue'

vi.mock('@nextcloud/l10n', () => createL10nMock())

const saveSystemPolicy = vi.fn()
const policy = ref({ effectiveValue: '#000000', sourceScope: 'system' })
vi.mock('../../../../../../store/policies', () => ({
	usePoliciesStore: () => ({
		getPolicy: () => policy.value,
		saveSystemPolicy,
	}),
}))

vi.mock('@nextcloud/vue/components/NcColorPicker', () => ({
	default: {
		props: ['modelValue'],
		emits: ['update:modelValue'],
		template: '<div><button data-test="pick" @click="$emit(\'update:modelValue\', \'#1F2A5A\')">Pick</button><slot /></div>',
	},
}))

function mountSettings(canConfigure = true) {
	return mount(DrawInkColorSettings, { props: { canConfigure } })
}

function findButton(wrapper: ReturnType<typeof mountSettings>, label: string) {
	const button = wrapper.findAll('button').find(button => button.text() === label)
	if (!button) {
		throw new Error('Missing button: ' + label)
	}
	return button
}

describe('DrawInkColorSettings', () => {
	beforeEach(() => {
		policy.value = { effectiveValue: '#000000', sourceScope: 'system' }
		saveSystemPolicy.mockReset()
		saveSystemPolicy.mockImplementation(async (_key, value) => {
			policy.value = value === null
				? { effectiveValue: '#000000', sourceScope: 'system' }
				: { effectiveValue: value, sourceScope: 'global' }
			return policy.value
		})
	})

	it('does not expose the instance setting in group administration', () => {
		const wrapper = mountSettings(false)
		expect(wrapper.find('[data-cy="draw-ink-settings"]').exists()).toBe(false)
		expect(saveSystemPolicy).not.toHaveBeenCalled()
	})

	it('saves the selected color through the system-only policy, not a stamp rule', async () => {
		const wrapper = mountSettings()
		expect(wrapper.text()).toContain('#000000')
		await wrapper.get('[data-test="pick"]').trigger('click')
		expect(wrapper.text()).toContain('#1f2a5a')
		expect(saveSystemPolicy).not.toHaveBeenCalled()
		await findButton(wrapper, 'Save ink color').trigger('click')
		await flushPromises()
		expect(saveSystemPolicy).toHaveBeenCalledExactlyOnceWith('draw_ink_color', '#1f2a5a', false)
		expect(wrapper.text()).toContain('#1f2a5a')
	})

	it('restores the built-in default by removing the explicit system rule', async () => {
		policy.value = { effectiveValue: '#1f2a5a', sourceScope: 'global' }
		const wrapper = mountSettings()
		await findButton(wrapper, 'Reset ink color').trigger('click')
		await flushPromises()
		expect(saveSystemPolicy).toHaveBeenCalledExactlyOnceWith('draw_ink_color', null, false)
		expect(wrapper.text()).toContain('#000000')
	})

	it('discards a local edit without writing an implicit default', async () => {
		const wrapper = mountSettings()
		await wrapper.get('[data-test="pick"]').trigger('click')
		await findButton(wrapper, 'Reset ink color').trigger('click')
		expect(saveSystemPolicy).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('#000000')
	})

	it('retains an unsaved selection and reports a failed write', async () => {
		saveSystemPolicy.mockRejectedValueOnce(new Error('Forbidden'))
		const wrapper = mountSettings()
		await wrapper.get('[data-test="pick"]').trigger('click')
		await findButton(wrapper, 'Save ink color').trigger('click')
		await flushPromises()
		expect(policy.value.effectiveValue).toBe('#000000')
		expect(wrapper.text()).toContain('#1f2a5a')
		expect(wrapper.text()).toContain('Could not save the default ink color.')
	})
})
