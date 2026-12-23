/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ExternalSigningDriver, ExternalSigningInstance } from '../../../../services/externalSigningAdmin.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ExternalSigningIntegrationForm from '../../../../views/Settings/ExternalSigning/ExternalSigningIntegrationForm.vue'
import { ExternalSigningAdminError } from '../../../../services/externalSigningAdminOcs.ts'

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

const driver: ExternalSigningDriver = {
	id: 'csc-v1',
name: 'CSC v1',
description: 'Test',
experimental: true,
available: true,
unavailableReason: null,
	fields: [
		{ key: 'baseUrl', label: 'CSC service URL', type: 'url', secret: false, required: true, validation: { schemes: ['https'], allowUserInfo: false } },
		{ key: 'accessToken', label: 'CSC service access token', type: 'password', secret: true, required: false, validation: {} },
	],
}
const existing: ExternalSigningInstance = {
	id: 'one',
driverId: 'csc-v1',
name: 'Existing',
enabled: false,
configuration: { baseUrl: 'https://example.invalid' },
configuredSecretFields: ['accessToken'],
revision: 4,
}

function createWrapper(save = vi.fn().mockResolvedValue(existing)) {
	return mount(ExternalSigningIntegrationForm, {
		props: { driver, existing, save },
		global: { stubs: {
			NcButton: { props: ['disabled', 'type'], template: '<button :type="type || \'button\'" :disabled="disabled"><slot /></button>' },
		} },
	})
}

describe('ExternalSigningIntegrationForm', () => {
	it('uses native Nextcloud text fields with stable labels for dynamic connection settings', () => {
		const wrapper = createWrapper()
		expect(wrapper.find('#external-signing-instance-name').exists()).toBe(true)
		expect(wrapper.find('#external-signing-field-baseUrl').exists()).toBe(true)
		expect(wrapper.find('#external-signing-field-accessToken').exists()).toBe(true)
		wrapper.unmount()
	})

	it('explains that the connection name will be displayed to signers', () => {
		const wrapper = createWrapper()
		expect(wrapper.text()).toContain('Name shown to signers')
		wrapper.unmount()
	})

	it('does not display an existing token or submit a replacement during ordinary edits', async () => {
		const save = vi.fn().mockResolvedValue(existing)
		const wrapper = createWrapper(save)
		expect(wrapper.text()).toContain('Access information is already saved')
		expect(wrapper.find<HTMLInputElement>('input[type="password"]').element.value).toBe('')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(expect.objectContaining({ secretReplacements: {}, revision: 4 }))
	})
	it('does not save or cancel while the parent is busy', async () => {
		const save = vi.fn().mockResolvedValue(existing)
		const wrapper = createWrapper(save)
		await wrapper.setProps({ locked: true })
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(save).not.toHaveBeenCalled()
		expect(wrapper.findAll('button').every((button) => button.attributes('disabled') !== undefined)).toBe(true)
	})

	it('sends only explicitly replaced secrets', async () => {
		const save = vi.fn().mockResolvedValue(existing)
		const wrapper = createWrapper(save)
		await wrapper.find('input[type="password"]').setValue('synthetic-token')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(expect.objectContaining({ secretReplacements: { accessToken: 'synthetic-token' } }))
	})
	it('shows server mutation failures without claiming success', async () => {
		const wrapper = createWrapper(vi.fn().mockRejectedValue(new Error('synthetic conflict')))
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.text()).toContain('Could not save the signing service')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it.each([
		[401, 'You do not have permission to manage signing services.'],
		[403, 'You do not have permission to manage signing services.'],
	])('does not suggest retrying when saving fails with %i', async (status, message) => {
		const wrapper = createWrapper(vi.fn().mockRejectedValue(new ExternalSigningAdminError(status)))
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.text()).toContain(message)
		expect(wrapper.text()).not.toContain('Check the information and try again')
	})

	it('explains that a secret cannot be only spaces instead of replacing the saved one', async () => {
		const save = vi.fn().mockResolvedValue(existing)
		const wrapper = createWrapper(save)
		await wrapper.find('input[type="password"]').setValue('   ')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(save).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('cannot contain only spaces')
	})

	it('clears an optional stored secret only after explicit confirmation', async () => {
		const save = vi.fn().mockResolvedValue(existing)
		const wrapper = createWrapper(save)
		const clear = wrapper.find('input[type="checkbox"]')
		expect(clear.exists()).toBe(true)
		await clear.setValue(true)
		expect(wrapper.find<HTMLInputElement>('input[type="password"]').element.disabled).toBe(true)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(expect.objectContaining({ secretReplacements: { accessToken: null }, revision: 4 }))
	})

	it('hands a revision conflict to the parent instead of asking for a refresh it cannot do', async () => {
		const wrapper = createWrapper(vi.fn().mockRejectedValue(new ExternalSigningAdminError(409)))
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.emitted('conflict')).toHaveLength(1)
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(wrapper.text()).not.toContain('Refresh before saving again')
	})

	it('hands a service that no longer exists to the parent so it can refresh the list', async () => {
		const wrapper = createWrapper(vi.fn().mockRejectedValue(new ExternalSigningAdminError(404)))
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.emitted('unavailable')).toHaveLength(1)
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(wrapper.emitted('uncertain')).toBeUndefined()
	})
})
