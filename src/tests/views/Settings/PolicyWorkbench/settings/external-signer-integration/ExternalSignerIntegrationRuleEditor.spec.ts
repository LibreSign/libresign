/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

import { createL10nMock } from '../../../../../testHelpers/l10n.js'
import ExternalSignerIntegrationRuleEditor from '../../../../../../views/Settings/PolicyWorkbench/settings/external-signer-integration/ExternalSignerIntegrationRuleEditor.vue'

vi.mock('@nextcloud/l10n', () => createL10nMock())

const NcCheckboxRadioSwitchStub = {
	name: 'NcCheckboxRadioSwitch',
	props: ['modelValue', 'type', 'name'],
	template: '<button class="radio-stub" :data-checked="String(modelValue)" @click="$emit(\'update:modelValue\', true)"><slot /></button>',
	emits: ['update:modelValue'],
}

const NcNoteCardStub = {
	name: 'NcNoteCard',
	props: ['type', 'showAlert'],
	template: '<div class="note-stub" :data-type="type"><slot /></div>',
}

describe('ExternalSignerIntegrationRuleEditor.vue', () => {
	it('renders allow and deny options with security implication explanations', () => {
		const wrapper = mount(ExternalSignerIntegrationRuleEditor, {
			props: {
				modelValue: false,
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: NcCheckboxRadioSwitchStub,
					NcNoteCard: NcNoteCardStub,
				},
			},
		})

		const radios = wrapper.findAll('.radio-stub')
		expect(radios).toHaveLength(2)
		expect(radios[0]?.attributes('data-checked')).toBe('false')
		expect(radios[1]?.attributes('data-checked')).toBe('true')
		expect(wrapper.text()).toContain('Allow external signer integration')
		expect(wrapper.text()).toContain('Deny external signer integration')
		expect(wrapper.text()).toContain('Authorized accounts may obtain signing invitations for eligible external signers in their own signature requests.')
		expect(wrapper.text()).toContain('Revoking authorization does not invalidate previously disclosed signing invitations.')
		expect(wrapper.find('.note-stub').attributes('data-type')).toBe('warning')
	})

	it('normalizes legacy boolean-like inputs when binding selected state', () => {
		const wrapper = mount(ExternalSignerIntegrationRuleEditor, {
			props: {
				modelValue: '1',
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: NcCheckboxRadioSwitchStub,
					NcNoteCard: NcNoteCardStub,
				},
			},
		})

		const radios = wrapper.findAll('.radio-stub')
		expect(radios[0]?.attributes('data-checked')).toBe('true')
		expect(radios[1]?.attributes('data-checked')).toBe('false')
	})

	it('emits true when allow is selected and false when deny is selected', async () => {
		const wrapper = mount(ExternalSignerIntegrationRuleEditor, {
			props: {
				modelValue: false,
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: NcCheckboxRadioSwitchStub,
					NcNoteCard: NcNoteCardStub,
				},
			},
		})

		const radios = wrapper.findAll('.radio-stub')
		await radios[0]!.trigger('click')
		await radios[1]!.trigger('click')

		expect(wrapper.emitted('update:modelValue')).toEqual([[true], [false]])
	})

	it('ignores deselection events from the radio control', async () => {
		const wrapper = mount(ExternalSignerIntegrationRuleEditor, {
			props: {
				modelValue: true,
			},
			global: {
				stubs: {
					NcCheckboxRadioSwitch: {
						...NcCheckboxRadioSwitchStub,
						template: '<button class="radio-stub" @click="$emit(\'update:modelValue\', false)"><slot /></button>',
					},
					NcNoteCard: NcNoteCardStub,
				},
			},
		})

		await wrapper.find('.radio-stub').trigger('click')
		expect(wrapper.emitted('update:modelValue')).toBeUndefined()
	})
})
