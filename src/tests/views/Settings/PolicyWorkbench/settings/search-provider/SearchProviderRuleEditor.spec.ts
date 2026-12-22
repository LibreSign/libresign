/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createL10nMock } from '../../../../../testHelpers/l10n.js'
// eslint-disable-next-line perfectionist/sort-imports -- testHelpers/l10n.js must initialize before modules that invoke hoisted vi.mock('@nextcloud/l10n').
import SearchProviderRuleEditor from '../../../../../../views/Settings/PolicyWorkbench/settings/search-provider/SearchProviderRuleEditor.vue'

vi.mock('@nextcloud/l10n', () => createL10nMock())

describe('SearchProviderRuleEditor.vue', () => {
	it('renders a single switch with compact helper copy', () => {
		const wrapper = mount(SearchProviderRuleEditor, {
			props: {
				modelValue: true,
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: {
						template: '<div class="switch-stub"><slot /></div>',
					},
				},
			},
		})

		expect(wrapper.findAll('.switch-stub')).toHaveLength(1)
		expect(wrapper.text()).toContain('Show LibreSign documents in search results')
		expect(wrapper.text()).toContain('When disabled, Nextcloud Unified Search does not return LibreSign documents.')
		expect(wrapper.text()).not.toContain('Enabled')
		expect(wrapper.text()).not.toContain('Disabled')
	})

	it('emits true when switch is toggled on from disabled value', async () => {
		const wrapper = mount(SearchProviderRuleEditor, {
			props: {
				modelValue: '0',
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: {
						template: '<button class="switch-toggle" @click="$emit(\'update:modelValue\', true)"><slot /></button>',
					},
				},
			},
		})

		await wrapper.find('.switch-toggle').trigger('click')

		const emissions = wrapper.emitted('update:modelValue')
		expect(emissions).toBeTruthy()
		expect(emissions?.[0]?.[0]).toBe(true)
	})

	it('emits false when switch is toggled off from enabled value', async () => {
		const wrapper = mount(SearchProviderRuleEditor, {
			props: {
				modelValue: '1',
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: {
						template: '<button class="switch-toggle" @click="$emit(\'update:modelValue\', false)"><slot /></button>',
					},
				},
			},
		})

		await wrapper.find('.switch-toggle').trigger('click')

		const emissions = wrapper.emitted('update:modelValue')
		expect(emissions).toBeTruthy()
		expect(emissions?.[0]?.[0]).toBe(false)
	})
})
