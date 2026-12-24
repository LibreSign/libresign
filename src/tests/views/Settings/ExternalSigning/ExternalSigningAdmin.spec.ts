/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { ExternalSigningAdminAdapter, ExternalSigningDriver } from '../../../../services/externalSigningAdmin.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import ExternalSigningAdmin from '../../../../views/Settings/ExternalSigning/ExternalSigningAdmin.vue'
import ExternalSigningIntegrationForm from '../../../../views/Settings/ExternalSigning/ExternalSigningIntegrationForm.vue'
import { ExternalSigningAdminError } from '../../../../services/externalSigningAdminOcs.ts'

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ isAdmin: true }),
}))

const driver: ExternalSigningDriver = {
	id: 'csc-v1',
	name: 'CSC',
	description: 'Test driver',
	experimental: true,
	available: false,
	unavailableReason: 'not_installed',
	fields: [],
}

const adapter: ExternalSigningAdminAdapter = {
	list: async () => [],
	save: async () => { throw new Error('not invoked') },
	setEnabled: async () => { throw new Error('not invoked') },
	remove: async () => { throw new Error('not invoked') },
}

const mountedCleanup: Array<() => void> = []

afterEach(async () => {
	await flushPromises()
	for (const cleanup of mountedCleanup.splice(0)) {
		cleanup()
	}
	await flushPromises()
})

function mountAdmin(options: { adapter?: ExternalSigningAdminAdapter, layout?: 'cards' | 'compact', catalogLoader?: () => Promise<ExternalSigningDriver[]> } = {}) {
	const host = document.createElement('div')
	document.body.appendChild(host)
	const wrapper = mount(ExternalSigningAdmin, {
		attachTo: host,
		props: {
			catalogLoader: async () => [driver],
			...options,
		},
		global: {
			stubs: {
				NcButton: {
					props: ['disabled'],
					emits: ['click'],
					template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
				},
				NcDialog: {
					props: { open: { type: Boolean, default: true }, noClose: Boolean },
					emits: ['closing', 'update:open'],
					data: () => ({ shown: true }),
					watch: { open(value: boolean) { this.shown = value } },
					methods: {
						close() {
							this.shown = false
							this.$emit('closing')
							this.$emit('update:open', false)
						},
					},
					template: '<div v-if="shown" role="dialog"><button v-if="!noClose" class="dialog-close" @click="close">Close</button><slot /></div>',
				},
			},
		},
	})
	mountedCleanup.push(() => {
		wrapper.unmount()
		host.remove()
	})
	return wrapper
}

async function openActionMenu(menu: VueWrapper) {
	await menu.find('button').trigger('click')
	await vi.waitFor(() => {
		expect(menu.findAllComponents({ name: 'NcActionButton' }).length).toBeGreaterThan(0)
	})
}

describe('ExternalSigningAdmin', () => {
	it('does not open an unusable dialog when no CRUD adapter exists', async () => {
		const wrapper = mountAdmin()
		await flushPromises()

		expect(wrapper.find('[data-cy="external-signing-admin"]').exists()).toBe(true)
		expect(wrapper.text()).toContain('Signing service settings are not available right now.')
		expect(wrapper.find('button').attributes('disabled')).toBeDefined()
		await wrapper.find('button').trigger('click')
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		expect(wrapper.find('.policy-workbench__setting-tile').exists()).toBe(false)
	})

	it('opens the real administrative dialog when an adapter is supplied', async () => {
		const list = vi.fn().mockResolvedValue([])
		const wrapper = mountAdmin({ adapter: { ...adapter, list } })
		await flushPromises()

		expect(wrapper.find('button').attributes('disabled')).toBeUndefined()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(wrapper.findComponent(NcDialog).exists()).toBe(true)
		expect(list).toHaveBeenCalledOnce()
	})

	it('links to the administration manual of the development version', async () => {
		const wrapper = mountAdmin({ adapter: { ...adapter, list: vi.fn().mockResolvedValue([]) } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()

		const link = wrapper.findAll('a').find((anchor) => anchor.text() === 'Administration documentation')
		expect(link?.attributes('href')).toBe('https://docs.libresign.coop/main/admin_manual/')
	})

	it('explains what happens to signatures on removal and reports a conflict as a possible change elsewhere', async () => {
		const instance = {
			id: 'a'.repeat(32),
			driverId: 'csc-v1',
			name: 'Synthetic CSC',
			configuration: { baseUrl: 'https://csc.example.org' },
			enabled: true,
			configuredSecretFields: [],
			revision: 3,
			driverAvailable: true,
		}
		const remove = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], remove } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		const removeButton = wrapper.findAllComponents({ name: 'NcActionButton' }).find((button) => button.text().includes('Remove'))
		expect(removeButton).toBeDefined()
		await removeButton!.find('button').trigger('click')
		await flushPromises()
		expect(document.body.querySelector('.external-signing-admin__dialog')?.textContent).toContain('You cannot undo this action. Signatures already sent to this service are kept. Signers who have not signed yet will have to start again.')
		const confirmation = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Remove service'))
		confirmation!.click()
		await flushPromises()
		expect(remove).toHaveBeenCalledOnce()
		expect(remove).toHaveBeenCalledWith(instance)
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')?.textContent).toContain('This service may have been changed elsewhere. Refresh before trying again.')
		expect(wrapper.text()).not.toContain('Signing service updated.')
	})

	it('shows one accessible native action menu per integration and blocks unavailable drivers', async () => {
		const instance = {
			id: 'b'.repeat(32),
			driverId: 'csc-v1',
			name: 'Test CSC',
			configuration: {},
			enabled: false,
			configuredSecretFields: [],
			revision: 1,
			driverAvailable: false,
		}
		const setEnabled = vi.fn()
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()

		const actions = wrapper.findComponent({ name: 'NcActions' })
		expect(actions.props('ariaLabel')).toBe('Actions for Test CSC')
		await openActionMenu(actions)
		const buttons = actions.findAllComponents({ name: 'NcActionButton' })
		expect(buttons.map((button) => button.text())).toEqual(['Edit', 'Enable', 'Remove'])
		expect(buttons.map((button) => button.props('closeAfterClick'))).toEqual([true, true, true])
		expect(buttons.map((button) => button.findAllComponents({ name: 'NcIconSvgWrapper' }).length)).toEqual([1, 1, 1])
		expect(buttons[1].props('disabled')).toBe(true)
		await buttons[1].find('button').trigger('click')
		expect(setEnabled).not.toHaveBeenCalled()
	})

	it('allows disabling an enabled integration from its action menu', async () => {
		const instance = {
			id: 'c'.repeat(32),
			driverId: 'csc-v1',
			name: 'Active CSC',
			configuration: {},
			enabled: true,
			configuredSecretFields: [],
			revision: 2,
			driverAvailable: true,
		}
		const setEnabled = vi.fn().mockResolvedValue(undefined)
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()

		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		const disableButton = wrapper.findAllComponents({ name: 'NcActionButton' }).find((button) => button.text().includes('Disable'))
		expect(disableButton).toBeDefined()
		await disableButton!.find('button').trigger('click')
		await flushPromises()
		expect(setEnabled).toHaveBeenCalledWith(instance, false)
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="status"]')?.textContent).toContain('Signing service updated.')
	})

	it('requires an explicit in-dialog decision before removing an integration', async () => {
		const instance = {
			id: 'd'.repeat(32),
driverId: 'csc-v1',
name: 'Removal target',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
driverAvailable: false,
		}
		const remove = vi.fn().mockResolvedValue(undefined)
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], remove } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		const removalAction = wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Remove'))
		await removalAction!.find('button').trigger('click')
		await flushPromises()
		expect(remove).not.toHaveBeenCalled()
		expect(document.body.textContent).toContain('Remove Removal target?')
		const cancel = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Keep service'))
		cancel!.click()
		await flushPromises()
		expect(remove).not.toHaveBeenCalled()
		expect(document.body.textContent).not.toContain('Remove Removal target?')
		await removalAction!.find('button').trigger('click')
		await flushPromises()
		const confirm = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Remove service'))
		confirm!.click()
		await flushPromises()
		expect(remove).toHaveBeenCalledWith(instance)
	})

	it('reports a refresh failure instead of false success after a mutation', async () => {
		const instance = {
			id: 'e'.repeat(32),
driverId: 'csc-v1',
name: 'Refresh target',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 2,
driverAvailable: true,
		}
		const list = vi.fn().mockResolvedValueOnce([instance]).mockRejectedValueOnce(new Error('network'))
		const setEnabled = vi.fn().mockResolvedValue(instance)
		const wrapper = mountAdmin({ adapter: { ...adapter, list, setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		const disable = wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Disable'))
		await disable!.find('button').trigger('click')
		await flushPromises()
		expect(setEnabled).toHaveBeenCalledOnce()
		expect(wrapper.text()).not.toContain('Signing service updated.')
		expect(document.body.textContent).toContain('saved, but the service list')
	})

	it('provides a clear add action and skips provider choice when only one driver exists', async () => {
		const wrapper = mountAdmin({ adapter })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(document.body.querySelector('#external-signing-driver')).toBeNull()
		const add = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))
		add!.click()
		await flushPromises()
		expect(document.body.querySelector('#external-signing-driver')).toBeNull()
		expect(document.body.querySelector('form.external-signing-form')).not.toBeNull()
	})

	it('loads the latest revision into the form after a save conflict', async () => {
		const first = {
			id: 'f'.repeat(32),
driverId: driver.id,
name: 'Original',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		const latest = { ...first, revision: 2, name: 'Updated elsewhere' }
		const list = vi.fn().mockResolvedValueOnce([first]).mockResolvedValue([latest])
		const get = vi.fn().mockResolvedValueOnce(first).mockResolvedValue(latest)
		const save = vi.fn().mockRejectedValueOnce(new ExternalSigningAdminError(409)).mockResolvedValueOnce(latest)
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		let form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('input').setValue('Unsaved name')
		await form.find('form').trigger('submit')
		await flushPromises()

		expect(save).toHaveBeenLastCalledWith(expect.objectContaining({ revision: 1, name: 'Unsaved name' }))
		expect(list).toHaveBeenCalledTimes(2)
		expect(get).toHaveBeenCalledTimes(2)
		form = wrapper.findComponent(ExternalSigningIntegrationForm)
		expect(form.find<HTMLInputElement>('input').element.value).toBe('Updated elsewhere')
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')?.textContent).toContain('latest version')
		await form.find('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenLastCalledWith(expect.objectContaining({ revision: 2 }))
	})

	it('keeps the typed draft and explains a conflict when creating a service', async () => {
		const list = vi.fn().mockResolvedValue([])
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		;[...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))!.click()
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('input').setValue('Typed name')
		await form.find('form').trigger('submit')
		await flushPromises()

		expect(save).toHaveBeenCalledOnce()
		expect(list).toHaveBeenCalledOnce()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).find<HTMLInputElement>('input').element.value).toBe('Typed name')
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')?.textContent).toContain('This service may have been changed elsewhere. Refresh before trying again.')
	})

	it('does not blame another administrator when the conflict was not a newer revision', async () => {
		const instance = {
			id: 'c'.repeat(32),
driverId: driver.id,
name: 'Blocked service',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 3,
		}
		const list = vi.fn().mockResolvedValue([instance])
		const get = vi.fn().mockImplementation(async () => ({ ...instance }))
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('input').setValue('Typed name')
		await form.find('form').trigger('submit')
		await flushPromises()

		expect(get).toHaveBeenCalledTimes(2)
		expect(list).toHaveBeenCalledOnce()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).find<HTMLInputElement>('input').element.value).toBe('Typed name')
		const alert = document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')?.textContent
		expect(alert).toContain('This service may have been changed elsewhere. Refresh before trying again.')
		expect(alert).not.toContain('The latest version was loaded')
	})

	it('does not reopen a form that was cancelled while a save conflict was being checked', async () => {
		const first = {
			id: 'ab'.repeat(16),
driverId: driver.id,
name: 'Original',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		let finishCheck: (instance: typeof first) => void = () => {}
		const get = vi.fn().mockResolvedValueOnce(first).mockReturnValueOnce(new Promise((resolve) => {
			finishCheck = resolve
		}))
		const list = vi.fn().mockResolvedValue([first])
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('form').trigger('submit')
		await flushPromises()
		form.vm.$emit('cancel')
		await flushPromises()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(false)

		finishCheck({ ...first, revision: 2 })
		await flushPromises()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(false)
		expect(wrapper.text()).not.toContain('The latest version was loaded')
	})

	it('keeps the dialog blocked while reconciling a save conflict and does not claim a reload that failed', async () => {
		const first = {
			id: 'e'.repeat(32),
driverId: driver.id,
name: 'Original',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		let failReload: (error: unknown) => void = () => {}
		const list = vi.fn().mockResolvedValueOnce([first]).mockReturnValueOnce(new Promise((_resolve, reject) => {
			failReload = reject
		}))
		const get = vi.fn().mockResolvedValueOnce(first).mockResolvedValue({ ...first, revision: 2 })
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()

		expect(list).toHaveBeenCalledTimes(2)
		expect(wrapper.find('.dialog-close').exists()).toBe(false)
		failReload(new ExternalSigningAdminError(503))
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).not.toContain('The latest version was loaded')
		expect(wrapper.find('.dialog-close').exists()).toBe(true)
	})

	it('shows the latest revision and explains the conflict when the list loads again after a failed reload', async () => {
		const first = {
			id: 'e1'.repeat(16),
driverId: driver.id,
name: 'Original',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		const latest = { ...first, name: 'Renamed', revision: 2 }
		const list = vi.fn().mockResolvedValueOnce([first]).mockRejectedValueOnce(new ExternalSigningAdminError(503)).mockResolvedValue([latest])
		const get = vi.fn().mockResolvedValueOnce(first).mockResolvedValue(latest)
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()
		await wrapper.findAll('button').find((button) => button.text() === 'Retry')!.trigger('click')
		await flushPromises()

		expect(wrapper.findComponent(ExternalSigningIntegrationForm).props('existing')).toEqual(latest)
		expect(wrapper.text()).toContain('The latest version was loaded')
	})

	it.each(['Edit', 'Add signing service'])('forgets a pending removal when %s is chosen', async (action) => {
		const target = {
			id: 'a1'.repeat(16),
driverId: driver.id,
name: 'Service A',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const other = { ...target, id: 'b2'.repeat(16), name: 'Service B' }
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [target, other], get: async () => other }, catalogLoader: async () => [{ ...driver, available: true }] })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findAllComponents({ name: 'NcActions' })[0])
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((button) => button.text() === 'Remove')!.find('button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Remove Service A?')

		if (action === 'Edit') {
			await openActionMenu(wrapper.findAllComponents({ name: 'NcActions' })[1])
			await wrapper.findAllComponents({ name: 'NcActionButton' }).filter((button) => button.text() === 'Edit').at(-1)!.find('button').trigger('click')
		} else {
			[...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))!.click()
		}
		await flushPromises()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(true)
		expect(wrapper.text()).not.toContain('Remove Service A?')
	})

	it('blocks the list and the dialog while the form is saving', async () => {
		const instance = {
			id: '7'.repeat(32),
driverId: driver.id,
name: 'Saving service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		let finishSave: (saved: typeof instance) => void = () => {}
		const save = vi.fn().mockReturnValue(new Promise((resolve) => {
			finishSave = resolve
		}))
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], get: async () => instance, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()

		expect(save).toHaveBeenCalledOnce()
		expect(wrapper.find('.dialog-close').exists()).toBe(false)
		expect(wrapper.findAllComponents({ name: 'NcActionButton' }).every((action) => action.props('disabled'))).toBe(true)
		finishSave(instance)
		await flushPromises()
		expect(wrapper.find('.dialog-close').exists()).toBe(true)
	})

	it.each([404, 409])('reloads the list when Edit fails with %i', async (status) => {
		const instance = {
			id: '8'.repeat(32),
driverId: driver.id,
name: 'Stale service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const list = vi.fn().mockResolvedValueOnce([instance]).mockResolvedValue([])
		const get = vi.fn().mockRejectedValue(new ExternalSigningAdminError(status))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		expect(list).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).not.toContain('Stale service')
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')).not.toBeNull()
	})

	it('reloads the list when enabling or disabling finds the service already removed', async () => {
		const instance = {
			id: '9'.repeat(32),
driverId: driver.id,
name: 'Removed elsewhere',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const list = vi.fn().mockResolvedValueOnce([instance]).mockResolvedValue([])
		const setEnabled = vi.fn().mockRejectedValue(new ExternalSigningAdminError(404))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Disable'))!.find('button').trigger('click')
		await flushPromises()
		expect(list).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).not.toContain('Removed elsewhere')
	})
	it('refreshes the list rather than retrying an unconfirmed create', async () => {
		const created = {
			id: '1'.repeat(32),
driverId: driver.id,
name: 'New service',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		const list = vi.fn().mockResolvedValueOnce([]).mockResolvedValueOnce([created])
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(null))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		const add = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))
		add!.click()
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('input').setValue('New service')
		await form.find('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledOnce()
		expect(list).toHaveBeenCalledTimes(2)
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(false)
		expect(document.body.textContent).toContain('New service')
		expect(document.body.textContent).toContain('Check the service list before trying again')
		expect(document.body.textContent).not.toContain('Signing service saved.')
	})

	it('allows retry after a temporary discovery failure and retains an empty authorized catalog', async () => {
		const catalogLoader = vi.fn().mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce([])
		const wrapper = mountAdmin({ adapter, catalogLoader })
		await flushPromises()
		expect(wrapper.text()).toContain('Signing service settings are not available right now.')
		await wrapper.find('button').trigger('click')
		await flushPromises()
		expect(catalogLoader).toHaveBeenCalledTimes(2)
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(document.body.textContent).toContain('No signing services have been added')
		expect(document.body.textContent).not.toContain('Add signing service')
	})

	it('describes administration in terms of signing services rather than CSC connectors', async () => {
		const wrapper = mountAdmin({ adapter })
		await flushPromises()
		expect(wrapper.text()).toContain('Digital signature services')
		expect(wrapper.text()).toContain('Manage signing services')
		expect(wrapper.text()).not.toContain('Manage CSC connections')
	})

	it('cannot be dismissed while an operation is pending and opens again after closing', async () => {
		const instance = {
			id: '4'.repeat(32),
driverId: driver.id,
name: 'Pending service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		let finishToggle: () => void = () => {}
		const setEnabled = vi.fn().mockReturnValue(new Promise<void>((resolve) => {
			finishToggle = resolve
		}))
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Disable'))!.find('button').trigger('click')
		await flushPromises()

		expect(setEnabled).toHaveBeenCalledOnce()
		expect(wrapper.find('.dialog-close').exists()).toBe(false)
		finishToggle()
		await flushPromises()
		await wrapper.find('.dialog-close').trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
	})

	it('reloads the list after a revision conflict so the next attempt uses the current revision', async () => {
		const stale = {
			id: '5'.repeat(32),
driverId: driver.id,
name: 'Conflicted service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const current = { ...stale, revision: 2 }
		const list = vi.fn().mockResolvedValueOnce([stale]).mockResolvedValue([current])
		const setEnabled = vi.fn().mockRejectedValueOnce(new ExternalSigningAdminError(409)).mockResolvedValue(undefined)
		const wrapper = mountAdmin({ adapter: { ...adapter, list, setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		async function disable() {
			await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
			await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Disable'))!.find('button').trigger('click')
			await flushPromises()
		}
		await disable()
		expect(list).toHaveBeenCalledTimes(2)
		expect(document.body.querySelector('.external-signing-admin__dialog p[role="alert"]')?.textContent).toContain('changed elsewhere')
		await disable()
		expect(setEnabled).toHaveBeenLastCalledWith(current, false)
	})

	it('does not show messages from a previous session when the dialog opens again', async () => {
		const instance = {
			id: '6'.repeat(32),
driverId: driver.id,
name: 'Failing service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const setEnabled = vi.fn().mockRejectedValue(new ExternalSigningAdminError(403))
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text().includes('Disable'))!.find('button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('You do not have permission')
		await wrapper.find('.dialog-close').trigger('click')
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).not.toContain('You do not have permission')
	})

	it('blocks every action on other services while a form is open', async () => {
		const edited = {
			id: 'e1'.repeat(16),
driverId: driver.id,
name: 'Edited service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const other = { ...edited, id: 'e2'.repeat(16), name: 'Other service' }
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [edited, other], get: async (instance: typeof edited) => instance } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findAllComponents({ name: 'NcActions' })[0])
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(true)

		const otherMenu = wrapper.findAllComponents({ name: 'NcActions' })[1]
		await openActionMenu(otherMenu)
		const actions = otherMenu.findAllComponents({ name: 'NcActionButton' })
		expect(actions.find((action) => action.text() === 'Disable')!.props('disabled')).toBe(true)
		expect(actions.find((action) => action.text() === 'Remove')!.props('disabled')).toBe(true)
		expect(actions.find((action) => action.text() === 'Edit')!.props('disabled')).toBe(true)
	})

	it('clears an old conflict alert after a later save succeeds', async () => {
		const instance = {
			id: 'f1'.repeat(16),
driverId: driver.id,
name: 'Retried service',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		const save = vi.fn().mockRejectedValueOnce(new ExternalSigningAdminError(409)).mockResolvedValue(instance)
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [instance], get: async () => ({ ...instance }), save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.text()).toContain('This service may have been changed elsewhere. Refresh before trying again.')

		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.text()).toContain('Signing service saved.')
		expect(wrapper.text()).not.toContain('This service may have been changed elsewhere. Refresh before trying again.')
	})

	it('keeps the dialog locked when Save is pressed again during a conflict check', async () => {
		const first = {
			id: 'ac'.repeat(16),
driverId: driver.id,
name: 'Original',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		let finishCheck: (instance: typeof first) => void = () => {}
		const get = vi.fn().mockResolvedValueOnce(first).mockReturnValueOnce(new Promise((resolve) => {
			finishCheck = resolve
		}))
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [first], get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('form').trigger('submit')
		await flushPromises()
		await form.find('form').trigger('submit')
		await flushPromises()

		expect(save).toHaveBeenCalledOnce()
		expect(wrapper.find('.dialog-close').exists()).toBe(false)
		finishCheck(first)
		await flushPromises()
		expect(wrapper.find('.dialog-close').exists()).toBe(true)
	})

	it('asks for a new removal confirmation when the service changed while the confirmation was open', async () => {
		const target = {
			id: 'ad'.repeat(16),
driverId: driver.id,
name: 'Changing service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const changed = { ...target, name: 'Changed by someone else', revision: 2 }
		const list = vi.fn().mockResolvedValueOnce([target]).mockResolvedValue([changed])
		const setEnabled = vi.fn().mockRejectedValue(new ExternalSigningAdminError(409))
		const remove = vi.fn().mockResolvedValue(undefined)
		const wrapper = mountAdmin({ adapter: { ...adapter, list, setEnabled, remove } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		const chooseAction = async (name: string) => {
			await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
			await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === name)!.find('button').trigger('click')
			await flushPromises()
		}
		const confirmRemoval = async () => {
			await wrapper.findAll('button').find((button) => button.text() === 'Remove service')?.trigger('click')
			await flushPromises()
		}
		await chooseAction('Remove')
		await chooseAction('Disable')
		await confirmRemoval()

		expect(remove).not.toHaveBeenCalled()
		await chooseAction('Remove')
		expect(wrapper.text()).toContain('Remove Changed by someone else?')
		await confirmRemoval()
		expect(remove).toHaveBeenCalledWith(expect.objectContaining({ id: target.id, revision: 2 }))
	})

	it('keeps the reason when the list cannot be refreshed after a change was saved', async () => {
		const target = {
			id: 'ae'.repeat(16),
driverId: driver.id,
name: 'Refreshed service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: true,
		}
		const list = vi.fn().mockResolvedValueOnce([target]).mockRejectedValue(new ExternalSigningAdminError(403))
		const setEnabled = vi.fn().mockResolvedValue({ ...target, enabled: false, revision: 2 })
		const wrapper = mountAdmin({ adapter: { ...adapter, list, setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Disable')!.find('button').trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The change was saved, but the service list could not be refreshed.')
		expect(wrapper.text()).toContain('You do not have permission to manage signing services.')
	})

	it.each([
		['the save', 404, undefined],
		['the conflict check', 409, 404],
	])('closes the form and reloads the list when the edited service was deleted elsewhere, found by %s', async (_step, saveStatus, checkStatus) => {
		const deleted = {
			id: 'af'.repeat(16),
driverId: driver.id,
name: 'Deleted elsewhere',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		const list = vi.fn().mockResolvedValueOnce([deleted]).mockResolvedValue([])
		const get = vi.fn().mockResolvedValueOnce(deleted).mockRejectedValue(new ExternalSigningAdminError(checkStatus ?? 404))
		const save = vi.fn().mockRejectedValue(new ExternalSigningAdminError(saveStatus))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, get, save } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		await wrapper.findAllComponents({ name: 'NcActionButton' }).find((action) => action.text() === 'Edit')!.find('button').trigger('click')
		await flushPromises()
		await wrapper.findComponent(ExternalSigningIntegrationForm).find('form').trigger('submit')
		await flushPromises()

		expect(list).toHaveBeenCalledTimes(2)
		expect(wrapper.findComponent(ExternalSigningIntegrationForm).exists()).toBe(false)
		expect(wrapper.text()).toContain('This signing service is unavailable.')
		expect(wrapper.text()).not.toContain('Deleted elsewhere')
	})

	it('only offers removal for a service whose type is no longer installed', async () => {
		const orphan = {
			id: 'b1'.repeat(16),
driverId: 'removed-v1',
name: 'Orphan service',
configuration: {},
			enabled: true,
configuredSecretFields: [],
revision: 1,
driverAvailable: false,
		}
		const get = vi.fn()
		const setEnabled = vi.fn()
		const wrapper = mountAdmin({ adapter: { ...adapter, list: async () => [orphan], get, setEnabled } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		await openActionMenu(wrapper.findComponent({ name: 'NcActions' }))
		const actions = wrapper.findAllComponents({ name: 'NcActionButton' })

		expect(actions.find((action) => action.text() === 'Edit')!.props('disabled')).toBe(true)
		expect(actions.find((action) => action.text() === 'Disable')!.props('disabled')).toBe(true)
		expect(actions.find((action) => action.text() === 'Remove')!.props('disabled')).toBe(false)
		expect(wrapper.text()).toContain('Connector no longer installed. The service can only be removed.')
	})

	it('removes the actions while the list reloads after a save', async () => {
		const saved = {
			id: '2'.repeat(32),
driverId: driver.id,
name: 'Saved service',
configuration: {},
			enabled: false,
configuredSecretFields: [],
revision: 1,
		}
		let finishReload: (instances: typeof saved[]) => void = () => {}
		const list = vi.fn()
			.mockResolvedValueOnce([])
			.mockReturnValueOnce(new Promise((resolve) => { finishReload = resolve }))
		const wrapper = mountAdmin({ adapter: { ...adapter, list, save: vi.fn().mockResolvedValue(saved) } })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		const addButton = () => [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))
		addButton()!.click()
		await flushPromises()
		const form = wrapper.findComponent(ExternalSigningIntegrationForm)
		await form.find('input').setValue('Saved service')
		await form.find('form').trigger('submit')
		await flushPromises()

		expect(list).toHaveBeenCalledTimes(2)
		expect(addButton()).toBeUndefined()
		expect(wrapper.findComponent({ name: 'NcActions' }).exists()).toBe(false)
		expect(document.body.textContent).toContain('Loading signing services')
		finishReload([saved])
		await flushPromises()
		expect(addButton()).toBeDefined()
		expect(wrapper.findComponent({ name: 'NcActions' }).exists()).toBe(true)
	})

	it('labels an unavailable driver through a translatable string without an em dash', async () => {
		const wrapper = mountAdmin({ adapter, catalogLoader: async () => [driver, { ...driver, id: 'other-v1', name: 'Other' }] })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		const add = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Add signing service'))
		add!.click()
		await flushPromises()
		const options = [...document.body.querySelectorAll('#external-signing-driver option')].map((option) => option.textContent?.trim())
		expect(options).toContain('CSC (unavailable)')
		expect(options.join('')).not.toContain('—')
	})

	it('describes signing services as shared by the whole instance, not by a policy rule', async () => {
		const wrapper = mountAdmin({ adapter })
		await flushPromises()
		await wrapper.find('.external-signing-admin__footer button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Choose which digital signature services are available in this instance.')
		expect(wrapper.text()).toContain('No signing services have been added yet.')
		expect(wrapper.text()).not.toContain('this rule')
	})

	it('uses compact presentation without introducing policy semantics', async () => {
		const wrapper = mountAdmin({ layout: 'compact' })
		await flushPromises()
		expect(wrapper.find('.external-signing-admin--compact').exists()).toBe(true)
		expect(wrapper.find('[role="button"]').exists()).toBe(false)
	})

	it('hides the administrative entry when the server denies discovery', async () => {
		const wrapper = mountAdmin({ catalogLoader: async () => {
			throw { response: { status: 404 } }
		} })
		await flushPromises()
		expect(wrapper.find('[data-cy="external-signing-admin"]').exists()).toBe(false)
	})
})
