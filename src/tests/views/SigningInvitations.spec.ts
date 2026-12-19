/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, beforeEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import IncompleteCertification from '../../views/IncompleteCertification.vue'

const getCurrentUserMock = vi.fn()
const generateUrlMock = vi.fn(() => 'settings/admin/libresign')

vi.mock('@nextcloud/vue/components/NcAppContent', () => ({
	default: { name: 'NcAppContent', template: '<div><slot /></div>' },
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => getCurrentUserMock(),
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: (...args: unknown[]) => generateUrlMock(...(args as Parameters<typeof generateUrlMock>)),
}))

describe('IncompleteCertification.vue - Setup Guidance', () => {
	function createWrapper() {
		return mount(IncompleteCertification, {
			global: {
				stubs: {
					NcButton: { template: '<button class="nc-button-stub" @click="$emit(\'click\')"><slot /></button>' },
					NcIconSvgWrapper: true,
				},
			},
		})
	}

	beforeEach(() => {
		getCurrentUserMock.mockReset()
		generateUrlMock.mockClear()
	})

	it('shows setup button for admins', () => {
		getCurrentUserMock.mockReturnValue({ isAdmin: true })

		const wrapper = createWrapper()

		const button = wrapper.find('.nc-button-stub')
		expect(button.exists()).toBe(true)
	})

	it('hides setup button for non-admins', () => {
		getCurrentUserMock.mockReturnValue({ isAdmin: false })

		const wrapper = createWrapper()

		const button = wrapper.find('.nc-button-stub')
		expect(button.exists()).toBe(false)
	})

	it('routes admin to setup page when the setup button is clicked', async () => {
		getCurrentUserMock.mockReturnValue({ isAdmin: true })
		const hrefSpy = vi.spyOn(window.location, 'href', 'set')

		const wrapper = createWrapper()

		await wrapper.find('.nc-button-stub').trigger('click')
		expect(generateUrlMock).toHaveBeenCalledWith('settings/admin/libresign')
		expect(hrefSpy).toHaveBeenCalledWith('settings/admin/libresign')
		hrefSpy.mockRestore()
	})
})
