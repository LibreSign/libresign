/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { interpolateL10n } from '../../testHelpers/l10n.js'
import { mount } from '@vue/test-utils'

import FilesListTableFooter from '../../../views/FilesList/FilesListTableFooter.vue'

const filesStoreMock = {
	files: {} as Record<string, unknown>,
	loading: false,
	canDelete: vi.fn(() => true),
}

const filtersStoreMock = {
	activeChips: [] as unknown[],
}

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n({
	t: (_app: string, text: string, vars?: Record<string, string | number>) => interpolateL10n(text, vars),
	n: (_app: string, singular: string, plural: string, count: number, vars?: Record<string, string | number>) => {
		const template = count === 1 ? singular : plural
		return interpolateL10n(template, { count, ...(vars ?? {}) })
	},
	translate: (_app: string, text: string, vars?: Record<string, string | number>) => interpolateL10n(text, vars),
	translatePlural: (_app: string, singular: string, plural: string, count: number, vars?: Record<string, string | number>) => {
		const template = count === 1 ? singular : plural
		return interpolateL10n(template, { count, ...(vars ?? {}) })
	},
}))

vi.mock('../../../store/files.js', () => ({
	useFilesStore: vi.fn(() => filesStoreMock),
}))

vi.mock('../../../store/filters.js', () => ({
	useFiltersStore: vi.fn(() => filtersStoreMock),
}))

describe('FilesListTableFooter.vue', () => {
	beforeEach(() => {
		filesStoreMock.files = {}
		filesStoreMock.loading = false
		filesStoreMock.canDelete.mockReset()
		filesStoreMock.canDelete.mockReturnValue(true)
		filtersStoreMock.activeChips = []
	})

	function createWrapper() {
		return mount(FilesListTableFooter)
	}

	it('summarizes a single file in singular form', () => {
		filesStoreMock.files = { 1: { id: 1 } }
		const wrapper = createWrapper()

		expect(wrapper.vm.totalFiles).toBe(1)
		expect(wrapper.vm.summary).toBe('1 file')
		expect(wrapper.vm.haveFiles).toBe(true)
	})

	it('summarizes multiple files in plural form', () => {
		filesStoreMock.files = { 1: { id: 1 }, 2: { id: 2 }, 3: { id: 3 } }
		const wrapper = createWrapper()

		expect(wrapper.vm.summary).toBe('3 files')
	})

	it('hides the footer summary while files are loading', () => {
		filesStoreMock.files = { 1: { id: 1 } }
		filesStoreMock.loading = true
		const wrapper = createWrapper()

		expect(wrapper.vm.haveFiles).toBe(false)
	})

	it('shows the row when active filter chips exist even without files', () => {
		filtersStoreMock.activeChips = [{ id: 'signed' }]
		const wrapper = createWrapper()

		expect(wrapper.find('tr').isVisible()).toBe(true)
	})

	it('hides the selection summary cell when no files are deletable', () => {
		filesStoreMock.files = { 1: { id: 1 } }
		filesStoreMock.canDelete.mockReturnValue(false)
		const wrapper = createWrapper()

		expect(wrapper.find('th.files-list__row-checkbox').exists()).toBe(false)
	})
})
