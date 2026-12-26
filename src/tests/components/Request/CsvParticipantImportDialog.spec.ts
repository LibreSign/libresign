/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CsvParticipantImportDialog from '../../../components/Request/CsvParticipantImportDialog.vue'
import { useFilesStore } from '../../../store/files.js'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateOcsUrl: (path: string) => path }))

const stubs = {
	NcDialog: { props: ['noClose'], template: '<section><button class="dismiss" :disabled="noClose" @click="$emit(\'closing\')">Dismiss</button><slot /><slot name="actions" /></section>' },
	NcButton: { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
	NcNoteCard: { template: '<aside><slot /></aside>' },
}
const rows = [
	{ record: 7, signer: { identifyMethods: [{ method: 'email', value: 'new@example.test' }], displayName: '<New>', participantRole: 'signer' }, errors: [] },
	{ record: 8, signer: { identifyMethods: [{ method: 'email', value: 'bad' }], displayName: '', participantRole: 'signer' }, errors: ['Invalid email'] },
]
const open = () => mount(CsvParticipantImportDialog, { props: { uuid: 'draft-uuid', enabled: true }, global: { stubs } })
async function upload(wrapper: ReturnType<typeof open>, csv = 'email,name\nnew@example.test,New\n') {
	const input = wrapper.find('input[type="file"]')
	expect(input.exists(), 'CSV file upload is missing').toBe(true)
	Object.defineProperty(input.element, 'files', { configurable: true, value: [{ size: csv.length, arrayBuffer: async () => new TextEncoder().encode(csv).buffer }] })
	await input.trigger('change')
	await flushPromises()
}
describe('CSV participant import dialog', () => {
	beforeEach(async () => {
		vi.mocked(axios.post).mockReset()
		setActivePinia(createPinia())
		await useFilesStore().addFile({ id: 1, uuid: 'draft-uuid', detailsLoaded: true })
	})
	it('previews separate rows, selects server record identities, and imports only on confirmation', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows } } } }).mockResolvedValueOnce({ data: { ocs: { data: { id: 1 } } } })
		const wrapper = open()
		await upload(wrapper)
		expect(wrapper.text()).toContain('<New>')
		expect(wrapper.text()).toContain('Invalid email')
		expect(wrapper.find('script').exists()).toBe(false)
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(wrapper.emitted('imported')).toBeUndefined()
		const boxes = wrapper.findAll('tbody input[type="checkbox"]')
		expect(boxes[1].attributes('disabled')).toBeDefined()
		await boxes[0].setValue(true)
		const confirm = wrapper.findAll('button').find((button) => button.text() === 'Import selected')!
		await confirm.trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenLastCalledWith(expect.stringContaining('/csv/import'), { csv: 'email,name\nnew@example.test,New\n', records: [7] })
		expect(wrapper.emitted('imported')).toHaveLength(1)
	})

	it('selects only valid records and allows individual changes before confirmation', async () => {
		const observer = { ...rows[0], record: 12, signer: { ...rows[0].signer, identifyMethods: [{ method: 'email', value: 'observer@example.test' }], participantRole: 'observer' } }
		vi.mocked(axios.post)
			.mockResolvedValueOnce({ data: { ocs: { data: { rows: [...rows, observer] } } } })
			.mockResolvedValueOnce({ data: { ocs: { data: { id: 1 } } } })
		const wrapper = open()
		const csv = 'email,role\nnew@example.test,signer\nbad,signer\nobserver@example.test,observer'
		await upload(wrapper, csv)
		const all = wrapper.get<HTMLInputElement>('label.csv-selection input')
		const boxes = wrapper.findAll<HTMLInputElement>('tbody input')
		expect(all.element.checked).toBe(false)
		await all.setValue(true)
		expect(boxes.map((box) => box.element.checked)).toEqual([true, false, true])
		expect(wrapper.text()).toContain('2 selected')
		await all.setValue(false)
		expect(boxes.every((box) => !box.element.checked)).toBe(true)
		await boxes[2].setValue(true)
		expect(all.element.indeterminate).toBe(true)
		await all.setValue(true)
		expect(all.element.indeterminate).toBe(false)
		await wrapper.setProps({ enabled: false })
		expect(all.element.disabled).toBe(true)
		await wrapper.setProps({ enabled: true })
		expect(axios.post).toHaveBeenCalledTimes(1)
		await wrapper.findAll('button').find((button) => button.text() === 'Import selected')!.trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenLastCalledWith(expect.stringContaining('/csv/import'), { csv, records: [7, 12] })
		expect(all.element.disabled).toBe(true)
	})

	it('disables bulk selection when every record has errors', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows: [rows[1]] } } } })
		const wrapper = open()
		await upload(wrapper)
		const all = wrapper.get<HTMLInputElement>('label.csv-selection input')
		expect(all.element.disabled).toBe(true)
		expect(all.element.checked).toBe(false)
	})

	it('retains errors and selection after a refused import, and prevents duplicate pending submissions', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows } } } })
		const wrapper = open()
		await upload(wrapper)
		await wrapper.findAll('tbody input[type="checkbox"]')[0].setValue(true)
		vi.mocked(axios.post).mockRejectedValueOnce({ response: { data: { ocs: { data: { message: 'Draft is no longer editable' } } } } })
		const confirm = () => wrapper.findAll('button').find((button) => button.text() === 'Import selected')!
		await confirm().trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Draft is no longer editable')
		expect((wrapper.findAll('tbody input[type="checkbox"]')[0].element as HTMLInputElement).checked).toBe(true)
		expect(wrapper.emitted('imported')).toBeUndefined()
		let finish!: (value: Awaited<ReturnType<typeof axios.post>>) => void
		const pending = new Promise<Awaited<ReturnType<typeof axios.post>>>((resolve) => {
			finish = resolve
		})
		vi.mocked(axios.post).mockReturnValueOnce(pending)
		await confirm().trigger('click')
		await confirm().trigger('click')
		expect(axios.post).toHaveBeenCalledTimes(3)
		finish({ data: { ocs: { data: {} } } } as Awaited<ReturnType<typeof axios.post>>)
		await flushPromises()
		expect(wrapper.emitted('imported')).toHaveLength(1)
	})
	it('blocks confirmation when current draft permissions change', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows } } } })
		const wrapper = open()
		await upload(wrapper)
		await wrapper.findAll('tbody input[type="checkbox"]')[0].setValue(true)
		await wrapper.setProps({ enabled: false })
		await wrapper.findAll('button').find((button) => button.text() === 'Import selected')!.trigger('click')
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(wrapper.text()).toContain('editable draft document')
	})
	it('resets the picker after a failed replacement so the same CSV can be retried', async () => {
		vi.mocked(axios.post)
			.mockResolvedValueOnce({ data: { ocs: { data: { rows } } } })
			.mockRejectedValueOnce(new Error('Preview unavailable'))
			.mockResolvedValueOnce({ data: { ocs: { data: { rows } } } })
		const wrapper = open()
		await upload(wrapper)
		await wrapper.get('tbody input').setValue(true)
		const input = wrapper.get('input[type="file"]')
		const reset = vi.spyOn(input.element as HTMLInputElement, 'value', 'set')
		await upload(wrapper, 'email\nnew@example.test')
		expect(reset).toHaveBeenCalledWith('')
		expect(wrapper.find('table').exists()).toBe(false)
		expect(wrapper.text()).toContain('Preview unavailable')
		await upload(wrapper, 'email\nnew@example.test')
		expect(wrapper.text()).not.toContain('Preview unavailable')
		expect((wrapper.get('tbody input').element as HTMLInputElement).checked).toBe(false)
		expect(axios.post).toHaveBeenCalledTimes(3)
	})

	it('clears the preview when the file selection is cleared', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows } } } })
		const wrapper = open()
		await upload(wrapper)
		await wrapper.get('tbody input').setValue(true)
		const input = wrapper.get('input[type="file"]')
		Object.defineProperty(input.element, 'files', { value: [] })
		await input.trigger('change')
		expect(wrapper.find('table').exists()).toBe(false)
		expect(wrapper.findAll('button').find((button) => button.text() === 'Import selected')!.attributes('disabled')).toBeDefined()
		expect(axios.post).toHaveBeenCalledTimes(1)
	})

	it('shows server preview errors without importing unsupported columns', async () => {
		vi.mocked(axios.post).mockRejectedValueOnce({ response: { data: { ocs: { data: { message: 'Unsupported phone column' } } } } })
		const wrapper = open()
		await upload(wrapper, 'email,phone\na@example.test,123\n')
		expect(wrapper.text()).toContain('Unsupported phone column')
		expect(wrapper.emitted('imported')).toBeUndefined()
	})
	it('prevents internal dialog dismissal while preview is pending', async () => {
		vi.mocked(axios.post).mockReturnValueOnce(new Promise(() => {}))
		const wrapper = open()
		await upload(wrapper)
		expect(wrapper.find('.dismiss').attributes('disabled')).toBeDefined()
		await wrapper.find('.dismiss').trigger('click')
		expect(wrapper.emitted('close')).toBeUndefined()
	})
	it('rejects oversized files before any request', async () => {
		const wrapper = open()
		await upload(wrapper, 'x'.repeat(1048577))
		expect(axios.post).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('at most 1 MiB')
	})
	it('rejects non UTF-8 bytes before any request', async () => {
		const wrapper = open()
		const input = wrapper.find('input[type="file"]')
		Object.defineProperty(input.element, 'files', { value: [{ size: 1, arrayBuffer: async () => new Uint8Array([255]).buffer }] })
		await input.trigger('change')
		await flushPromises()
		expect(axios.post).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('UTF-8 encoding')
	})
	it('cancels preview without importing or emitting a shared-draft update', async () => {
		vi.mocked(axios.post).mockResolvedValue({ data: { ocs: { data: { rows } } } })
		const wrapper = open()
		await upload(wrapper)
		await wrapper.findAll('button').find((button) => button.text() === 'Cancel')!.trigger('click')
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(wrapper.emitted('close')).toHaveLength(1)
		expect(wrapper.emitted('imported')).toBeUndefined()
		expect(await useFilesStore().fetchFileDetail({ fileId: 1 })).toMatchObject({ id: 1 })
	})
})
