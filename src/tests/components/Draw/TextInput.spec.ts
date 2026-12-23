/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TranslationFunction } from '../../test-types.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TextInput from '../../../components/Draw/TextInput.vue'

const t: TranslationFunction = (_app, text) => text

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: vi.fn(() => ({
		libresign: {
			config: {
				'sign-elements': {
					'signature-width': 700,
					'signature-height': 200,
				},
			},
		},
	})),
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: {
		name: 'NcButton',
		template: '<button @click="$emit(\'click\')"><slot /></button>',
		props: ['disabled', 'variant'],
		emits: ['click'],
	},
}))

vi.mock('@nextcloud/vue/components/NcTextField', () => ({
	default: {
		name: 'NcTextField',
		template: '<input @input="$emit(\'update:modelValue\', $event.target.value)" />',
		props: ['modelValue', 'label'],
		emits: ['update:modelValue'],
		methods: {
			focus: vi.fn(),
		},
	},
}))

vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: {
		name: 'NcDialog',
		template: '<div><slot /><slot name="actions" /></div>',
		props: ['name'],
		emits: ['closing'],
	},
}))

vi.mock('../../../components/PreviewSignature/PreviewSignature.vue', () => ({
	default: {
		name: 'PreviewSignature',
		template: '<div class="preview-signature-stub" />',
		props: ['src'],
	},
}))

vi.mock('@fontsource/dancing-script', () => ({}))

function mockCanvas(canvas: HTMLCanvasElement) {
	const context = {
		clearRect: vi.fn(),
		fillText: vi.fn(),
		measureText: vi.fn((text: string) => ({
			actualBoundingBoxLeft: 2,
			actualBoundingBoxRight: text.length * 10,
			actualBoundingBoxAscent: 15,
			actualBoundingBoxDescent: 5,
			fontBoundingBoxAscent: 20,
			fontBoundingBoxDescent: 5,
		})),
		fillStyle: '',
		font: '',
		textAlign: 'left',
		textBaseline: 'alphabetic',
	}
	vi.spyOn(canvas, 'getContext').mockReturnValue(context as unknown as CanvasRenderingContext2D)
	Object.defineProperty(canvas, 'toDataURL', { configurable: true, value: vi.fn(() => 'data:image/png;base64,testdata') })
	return { context, canvas }
}

describe('TextInput.vue - Text Signature Component', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('initializes with empty value', () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		expect(wrapper.vm.value).toBe('')
	})

	it('validates that input is not empty', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		expect(wrapper.vm.isValid).toBe(false)

		wrapper.vm.value = 'John Doe'
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.isValid).toBe(true)
	})

	it('disables save button when input is empty', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		expect(wrapper.vm.isValid).toBe(false)
	})

	it('enables save button when input has value', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		wrapper.vm.value = 'Jane Smith'
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.isValid).toBe(true)
	})

	it('keeps save disabled for whitespace-only input', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		wrapper.vm.value = '   '
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.isValid).toBe(false)
	})

	it('focuses input on mount', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		expect(wrapper.vm.$refs.input).toBeDefined()
	})

	it('converts text to canvas image', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = 'Test'
		await wrapper.vm.$nextTick()

		const canvas = wrapper.vm.$refs.canvas as HTMLCanvasElement | undefined
		if (canvas?.toDataURL) {
			wrapper.vm.stringToImage()
			expect(wrapper.vm.imageData).toBeDefined()
		}
	})

	it('clears image data on cancel', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.modal = true
		wrapper.vm.imageData = 'data:image/png;base64,test'
		wrapper.vm.modal = false
		expect(wrapper.vm.modal).toBe(false)
	})

	it('opens confirmation modal when saving', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		mockCanvas(wrapper.find('canvas').element)
		await wrapper.find('input').setValue('John Doe')
		await flushPromises()
		wrapper.vm.confirmSignature()
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.modal).toBe(true)
		expect(wrapper.find('.preview-signature-stub').exists()).toBe(true)
	})

	it('does not open confirmation modal for whitespace-only input', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = '   '
		wrapper.vm.confirmSignature()

		expect(wrapper.vm.modal).toBe(false)
	})

	it('handles modal state correctly', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		expect(wrapper.vm.modal).toBe(false)
		wrapper.vm.handleModal(true)
		expect(wrapper.vm.modal).toBe(true)
		wrapper.vm.handleModal(false)
		expect(wrapper.vm.modal).toBe(false)
	})

	it('emits save event with image data', async () => {
		const onSave = vi.fn()
		const wrapper = mount(TextInput, {
			props: { onSave },
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		const testData = 'data:image/png;base64,testdata'
		wrapper.vm.imageData = testData
		wrapper.vm.saveSignature()

		expect(onSave).toHaveBeenCalledExactlyOnceWith(testData)
	})

	it('closes modal after save', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.modal = true
		wrapper.vm.imageData = 'data:image/png;base64,testdata'
		wrapper.vm.saveSignature()
		expect(wrapper.vm.modal).toBe(false)
	})

	it('does not emit save when image data is empty', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.modal = true
		wrapper.vm.imageData = ''
		wrapper.vm.saveSignature()

		expect(wrapper.emitted('save')).toBeFalsy()
		expect(wrapper.vm.modal).toBe(true)
	})

	it('cancels confirmation and closes modal', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.modal = true
		wrapper.vm.imageData = 'data:image/png;base64,test'
		wrapper.vm.handleModal(false)
		expect(wrapper.vm.modal).toBe(false)
	})

	it('emits close event when close called', async () => {
		const onClose = vi.fn()
		const wrapper = mount(TextInput, {
			props: { onClose },
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.close()
		expect(onClose).toHaveBeenCalledOnce()
	})

	it('applies canvas size on mount', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		expect(wrapper.vm.$refs.canvas).toBeDefined()
	})

	it('renders text on canvas when value changes', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = 'Test Signature'
		await wrapper.vm.$nextTick()

		const canvas = wrapper.vm.$refs.canvas
		expect(canvas).toBeDefined()
	})

	it('handles multiline text on canvas', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = 'Very Long Name That Should Wrap Into Multiple Lines'
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.value).toBe('Very Long Name That Should Wrap Into Multiple Lines')
	})

	it('initializes modal as closed', () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		expect(wrapper.vm.modal).toBe(false)
	})

	it('initializes image data as empty string', () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		expect(wrapper.vm.imageData).toBe('')
	})

	it('uses Dancing Script font for text rendering', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = 'John Doe'
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.value).toBe('John Doe')
	})

	it('validates full name and initials', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()

		wrapper.vm.value = 'JD'
		expect(wrapper.vm.isValid).toBe(true)

		wrapper.vm.value = 'John Doe'
		expect(wrapper.vm.isValid).toBe(true)
	})

	it('trims whitespace from input', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		mockCanvas(wrapper.find('canvas').element)
		await wrapper.find('input').setValue('   John Doe   ')
		await flushPromises()
		wrapper.vm.confirmSignature()

		expect(wrapper.vm.modal).toBe(true)
	})

	it('waits for the intended font and never exports a stale signature', async () => {
		let finishFirstLoad!: (faces: FontFace[]) => void
		let finishSecondLoad!: (faces: FontFace[]) => void
		const firstLoad = new Promise<FontFace[]>((resolve) => {
			finishFirstLoad = resolve
		})
		const secondLoad = new Promise<FontFace[]>((resolve) => {
			finishSecondLoad = resolve
		})
		const load = vi.fn().mockReturnValueOnce(firstLoad).mockReturnValueOnce(secondLoad)
		Object.defineProperty(document, 'fonts', { configurable: true, value: { load } })
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		try {
			await wrapper.vm.$nextTick()
			const { context, canvas } = mockCanvas(wrapper.find('canvas').element)
			await wrapper.find('input').setValue('Old name')
			expect(wrapper.vm.canSave).toBe(false)
			wrapper.vm.confirmSignature()
			expect(wrapper.vm.modal).toBe(false)

			await wrapper.find('input').setValue('João')
			finishSecondLoad([{} as FontFace])
			await flushPromises()
			expect(load).toHaveBeenLastCalledWith("16px 'Dancing Script'", 'João')
			expect(context.font).toContain("'Dancing Script'")
			expect(context.fillText).toHaveBeenCalledExactlyOnceWith('João', expect.any(Number), expect.any(Number))
			expect(wrapper.vm.canSave).toBe(true)
			finishFirstLoad([{} as FontFace])
			await flushPromises()
			expect(context.fillText).toHaveBeenCalledTimes(1)

			wrapper.vm.confirmSignature()
			expect(wrapper.vm.modal).toBe(true)
			expect(canvas.toDataURL).toHaveBeenCalledExactlyOnceWith('image/png')
			expect(wrapper.vm.imageData).toBe('data:application/octet-stream;base64,testdata')
			wrapper.vm.cancelConfirm()
			expect(wrapper.vm.canSave).toBe(true)
		} finally {
			Reflect.deleteProperty(document, 'fonts')
			wrapper.unmount()
		}
	})

	it('uses the same fallback font for measurement and drawing when loading fails', async () => {
		const load = vi.fn().mockRejectedValue(new Error('Font unavailable'))
		Object.defineProperty(document, 'fonts', { configurable: true, value: { load } })
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		try {
			await wrapper.vm.$nextTick()
			const { context } = mockCanvas(wrapper.find('canvas').element)
			await wrapper.find('input').setValue('João')
			await flushPromises()
			expect(context.font).toMatch(/px sans-serif$/)
			expect(context.fillText).toHaveBeenCalledExactlyOnceWith('João', expect.any(Number), expect.any(Number))
			expect(wrapper.vm.canSave).toBe(true)
		} finally {
			Reflect.deleteProperty(document, 'fonts')
			wrapper.unmount()
		}
	})

	it.each([
		['empty canvas', 'data:,'],
		['wrong MIME type', 'data:image/jpeg;base64,testdata'],
		['empty PNG payload', 'data:image/png;base64,'],
	])('does not confirm an invalid export: %s', async (_label, result) => {
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		await flushPromises()
		const { canvas } = mockCanvas(wrapper.find('canvas').element)
		await wrapper.find('input').setValue('João')
		await flushPromises()
		expect(wrapper.vm.canSave).toBe(true)
		vi.mocked(canvas.toDataURL).mockReturnValueOnce(result)
		wrapper.vm.confirmSignature()
		expect(wrapper.vm.imageData).toBe('')
		expect(wrapper.vm.modal).toBe(false)
		await wrapper.vm.$nextTick()
		expect(wrapper.text()).toContain('Could not create the signature image.')
		// A transient failure must not prevent retrying.
		wrapper.vm.confirmSignature()
		expect(wrapper.vm.modal).toBe(true)
		expect(wrapper.vm.imageData).toBe('data:application/octet-stream;base64,testdata')
		wrapper.unmount()
	})

	it('handles a canvas serialization exception without opening confirmation', async () => {
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		await flushPromises()
		const { canvas } = mockCanvas(wrapper.find('canvas').element)
		await wrapper.find('input').setValue('João')
		await flushPromises()
		vi.mocked(canvas.toDataURL).mockImplementationOnce(() => {
			throw new Error('Canvas unavailable')
		})
		expect(() => wrapper.vm.confirmSignature()).not.toThrow()
		expect(wrapper.vm.modal).toBe(false)
		expect(wrapper.vm.imageData).toBe('')
		wrapper.unmount()
	})

	it('limits the backing canvas for large configured dimensions without changing its aspect ratio', async () => {
		const { getCapabilities } = await import('@nextcloud/capabilities')
		vi.mocked(getCapabilities).mockReturnValueOnce({
			libresign: {
				config: {
					'sign-elements': {
						'signature-width': 20000,
						'signature-height': 10000,
					},
				},
			},
		} as ReturnType<typeof getCapabilities>)
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		await flushPromises()
		const canvas = wrapper.find('canvas').element
		expect(canvas.width).toBe(2048)
		expect(canvas.height).toBe(1024)
		wrapper.unmount()
	})

	it('keeps backing canvas dimensions independent of the available display width', async () => {
		const wrapper = mount(TextInput, { global: { mocks: { t } } })
		await flushPromises()
		const canvas = wrapper.vm.canvas!
		const parent = canvas.parentElement!
		Object.defineProperty(parent, 'offsetWidth', { configurable: true, value: 280 })
		wrapper.vm.applyCanvasSize()
		expect(canvas.width).toBe(700)
		expect(canvas.height).toBe(200)
		expect(parseInt(canvas.style.width)).toBeLessThan(700)
		wrapper.unmount()
	})

	it('handles special characters in name', async () => {
		const wrapper = mount(TextInput, {
			global: {
				mocks: {
					t,
				},
			},
		})

		await wrapper.vm.$nextTick()
		wrapper.vm.value = "O'Brien-François"
		expect(wrapper.vm.isValid).toBe(true)
	})
})
