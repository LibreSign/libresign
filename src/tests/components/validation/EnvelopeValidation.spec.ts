/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type * as envelopeValidationModule from '../../../components/validation/EnvelopeValidation.vue'
import type * as viewerModule from '../../../utils/viewer.js'
import type { PluralTranslationFunction, TranslationFunction } from '../../test-types.ts'

import { mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

type EnvelopeFile = {
	id: number
	status: string
	name?: string
	nodeId?: number
	uuid?: string
	signed?: string | null
}

type EnvelopeSigner = {
	signed?: string
	displayName?: string
	email?: string
	userId?: string
	request_sign_date?: string
	remote_address?: string
	user_agent?: string
	documentsSignedCount?: number
	totalDocuments?: number
	participantRole?: string
	status?: number
	displayStatus?: string
	rejection?: { rejectedAt: string, comment?: string, commentPrivate?: boolean }
	metadata?: {
		geolocation?: {
			device?: {
				status?: string
				latitude?: number
				longitude?: number
				accuracy?: number
				timestamp?: number
			}
		}
	}
}

type EnvelopeDocument = {
	uuid: string
	name: string
	nodeId: number
	nodeType: 'envelope'
	status: 0 | 1 | 2 | 3 | 4 | 6 | string
	filesCount: number
	files: EnvelopeFile[]
	signers: EnvelopeSigner[]
	[key: string]: unknown
}

type WrapperProps = Partial<{
	document: Partial<EnvelopeDocument>
	legalInformation: string
	documentValidMessage: string | null
	isAfterSigned: boolean
}>

type EnvelopeValidationComponent = typeof envelopeValidationModule.default
type ViewerModule = typeof viewerModule

type EnvelopeValidationVm = {
	isTouchDevice: boolean
	documentStatus: string
	envelopeFilesCount: number | null
	hasParticipants: boolean
	participantsSummaryTitle: string
	participantSections: Array<{ role: string, title: string, participants: EnvelopeSigner[] }>
	$nextTick: () => Promise<void>
	toggleDetail: (signerIndex: number) => void
	toggleParticipantDetail: (role: 'signer' | 'observer', participantIndex: number) => void
	toggleFileDetail: (fileIndex: number) => void
	isSignerOpen: (signerIndex: number) => boolean
	isParticipantOpen: (role: 'signer' | 'observer', participantIndex: number) => boolean
	isFileOpen: (fileIndex: number) => boolean
	getFileStatusText: (file: Partial<EnvelopeFile>) => string
	getName: (signer: Partial<EnvelopeSigner>) => string
	getSignerProgressText: (signer: Partial<EnvelopeSigner>) => string
	dateFromSqlAnsi: (date: string) => string
	viewFile: (file: Partial<EnvelopeFile>) => void
}

type EnvelopeValidationWrapper = VueWrapper<any> & {
	vm: EnvelopeValidationVm
	setProps: (props: WrapperProps) => Promise<void>
	props: (key: 'document' | 'legalInformation' | 'documentValidMessage' | 'isAfterSigned') => unknown
}

const t: TranslationFunction = (_app, text, vars) => {
	if (vars) {
		return text.replace(/{(\w+)}/g, (_m, key) => String(vars[key]))
	}
	return text
}

const n: PluralTranslationFunction = (_app, singular, plural, count, vars) => {
	const template = count === 1 ? singular : plural
	if (vars) {
		return template.replace(/{(\w+)}/g, (_m, key) => String(vars[key]))
	}
	return template
}

let EnvelopeValidation: EnvelopeValidationComponent

vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url: string, params: { uuid: string }) => url.replace('{uuid}', params.uuid)),
}))
vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n({
	t,
	translate: t,
	n,
	translatePlural: n,
}))
vi.mock('@nextcloud/moment', () => ({
	default: vi.fn((date) => ({
		format: vi.fn(() => `Formatted: ${date}`),
	})),
}))
vi.mock('../../../utils/fileStatus.js', () => ({
	getStatusLabel: vi.fn((status: string | number) => {
		const labels: Record<string, string> = { 0: 'Draft', 1: 'Pending', 3: 'Signed' }
		return labels[String(status)] ?? 'Unknown'
	}),
}))
vi.mock('../../../utils/viewer.js', () => ({
	openDocument: vi.fn(),
}))

let viewer: ViewerModule
beforeAll(async () => {
	({ default: EnvelopeValidation } = await import('../../../components/validation/EnvelopeValidation.vue'))
	viewer = await import('../../../utils/viewer.js')
})

describe('EnvelopeValidation', () => {
	let wrapper: EnvelopeValidationWrapper | null

	const createWrapper = (props: WrapperProps = {}): EnvelopeValidationWrapper => {
		const { document: documentOverrides, ...restProps } = props
		const baseDocument: EnvelopeDocument = {
			uuid: '550e8400-e29b-41d4-a716-446655440000',
			name: 'Test Envelope',
			nodeId: 123,
			nodeType: 'envelope',
			status: '3',
			filesCount: 2,
			files: [],
			signers: [],
		}
		const document = { ...baseDocument, ...(documentOverrides ?? {}) } as EnvelopeDocument
		return mount(EnvelopeValidation, {
			props: {
				legalInformation: '',
				documentValidMessage: null,
				isAfterSigned: false,
				...restProps,
				document: document as any,
			},
			global: {
				stubs: {
					NcIconSvgWrapper: true,
					NcListItem: {
						template: '<li><slot name="icon" /><slot name="name" /><slot name="subname" /><slot name="actions" /><slot name="extra-actions" /></li>',
					},
					NcButton: true,
					NcActionButton: true,
					NcAvatar: true,
					NcNoteCard: true,
					NcRichText: true,
					SignerDetails: true,
					DocumentValidationDetails: true,
					DeviceReportedLocation: true,
				},
				mocks: {
					t,
					n,
				},
			},
		}) as EnvelopeValidationWrapper
	}

	beforeEach(() => {
		if (wrapper) {
			wrapper.unmount()
			wrapper = null
		}
		vi.clearAllMocks()
	})

	describe('RULE: local file UI state is isolated from API payload', () => {
		it('starts every file collapsed without mutating file objects', async () => {
			const files: EnvelopeFile[] = [
				{ id: 1, status: '3' },
				{ id: 2, status: '0' },
			]
			wrapper = createWrapper({
				document: { files },
			})

			expect(wrapper.vm.isFileOpen(0)).toBe(false)
			expect(wrapper.vm.isFileOpen(1)).toBe(false)
			expect('opened' in files[0]).toBe(false)
			expect('opened' in files[1]).toBe(false)
		})

		it('derives file status text without mutating file objects', async () => {
			const files: EnvelopeFile[] = [
				{ id: 1, status: '3' },
				{ id: 2, status: '1' },
			]
			wrapper = createWrapper({
				document: { files },
			})

			expect(wrapper.vm.getFileStatusText(files[0])).toBe('Signed')
			expect(wrapper.vm.getFileStatusText(files[1])).toBe('Pending')
			expect('statusText' in files[0]).toBe(false)
			expect('statusText' in files[1]).toBe(false)
		})

		it('resets local file state when document prop changes', async () => {
			wrapper = createWrapper({
				document: { files: [{ id: 1, status: '3' }] },
			})
			wrapper.vm.toggleFileDetail(0)
			expect(wrapper.vm.isFileOpen(0)).toBe(true)

			await wrapper.setProps({
				document: {
					name: 'Updated',
					files: [{ id: 2, status: '1' }],
					signers: [],
					filesCount: 1,
				},
			})

			expect(wrapper.vm.isFileOpen(0)).toBe(false)
		})
	})

	describe('RULE: toggleDetail toggles signer details', () => {
		it('tracks signer open state locally', () => {
			const signer: EnvelopeSigner = { signed: '2024-06-01' }
			wrapper = createWrapper({
				document: { signers: [signer] },
			})

			expect(wrapper.vm.isSignerOpen(0)).toBe(false)
			wrapper.vm.toggleDetail(0)

			expect(wrapper.vm.isSignerOpen(0)).toBe(true)
			expect('opened' in signer).toBe(false)
		})

		it('tracks observer open state separately from signers', () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'Signer One', participantRole: 'signer' },
						{ displayName: 'Observer One', participantRole: 'observer' },
					],
				},
			})

			wrapper.vm.toggleParticipantDetail('observer', 0)

			expect(wrapper.vm.isParticipantOpen('observer', 0)).toBe(true)
			expect(wrapper.vm.isParticipantOpen('signer', 0)).toBe(false)
		})
	})

	describe('RULE: toggleFileDetail toggles file details', () => {
		it('tracks file open state locally', () => {
			const file: EnvelopeFile = { id: 1, status: '3' }
			wrapper = createWrapper({
				document: { files: [file] },
			})

			expect(wrapper.vm.isFileOpen(0)).toBe(false)
			wrapper.vm.toggleFileDetail(0)

			expect(wrapper.vm.isFileOpen(0)).toBe(true)
			expect('opened' in file).toBe(false)
		})
	})

	describe('RULE: getName returns signer display name with fallback', () => {
		it('returns displayName when available', () => {
			wrapper = createWrapper()

			expect(wrapper.vm.getName({
				displayName: 'John Doe',
				email: 'john@example.com',
			})).toBe('John Doe')
		})

		it('falls back to email', () => {
			wrapper = createWrapper()

			expect(wrapper.vm.getName({
				email: 'john@example.com',
			})).toBe('john@example.com')
		})

		it('returns Unknown when no name', () => {
			wrapper = createWrapper()

			expect(wrapper.vm.getName({})).toBe('Unknown')
		})

		it('prefers displayName over email', () => {
			wrapper = createWrapper()

			expect(wrapper.vm.getName({
				displayName: 'Display Name',
				email: 'fallback@example.com',
			})).toBe('Display Name')
		})
	})

	describe('RULE: getSignerProgressText formats document count with pluralization', () => {
		it('returns singular form for 1 document', () => {
			wrapper = createWrapper()

			const text = wrapper.vm.getSignerProgressText({
				documentsSignedCount: 1,
				totalDocuments: 1,
			})

			expect(text).toContain('1')
		})

		it('returns plural form for multiple documents', () => {
			wrapper = createWrapper()

			const text = wrapper.vm.getSignerProgressText({
				documentsSignedCount: 2,
				totalDocuments: 3,
			})

			expect(text).toContain('2')
			expect(text).toContain('3')
		})

		it('defaults to 0 when counts missing', () => {
			wrapper = createWrapper()

			const text = wrapper.vm.getSignerProgressText({})

			expect(text).toContain('0')
		})

		it('returns observing label for observer participants', () => {
			wrapper = createWrapper()

			const text = wrapper.vm.getSignerProgressText({
				participantRole: 'observer',
				documentsSignedCount: 0,
				totalDocuments: 2,
			})

			expect(text).toBe('Observing')
		})
	})

	describe('RULE: dateFromSqlAnsi formats SQL date to locale string', () => {
		it('formats valid SQL date', () => {
			wrapper = createWrapper()

			const formatted = wrapper.vm.dateFromSqlAnsi('2024-06-01T12:00:00')

			expect(formatted).toContain('Formatted')
		})

		it('handles ISO format date', () => {
			wrapper = createWrapper()

			const formatted = wrapper.vm.dateFromSqlAnsi('2024-06-01T12:00:00Z')

			expect(formatted).toBeTruthy()
		})
	})

	describe('RULE: viewFile opens document with correct parameters', () => {
		it('calls openDocument with file details', () => {
			wrapper = createWrapper()

			wrapper.vm.viewFile({
				uuid: 'file-uuid-123',
				name: 'Document.pdf',
				nodeId: 456,
			})

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/file-uuid-123',
				filename: 'Document.pdf',
			})
		})

		it('opens the file by UUID when it has no nodeId', () => {
			wrapper = createWrapper()

			wrapper.vm.viewFile({
				uuid: 'file-uuid-123',
				name: 'Document.pdf',
			})

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/file-uuid-123',
				filename: 'Document.pdf',
			})
		})

		it('does not open viewer without uuid', () => {
			wrapper = createWrapper()

			wrapper.vm.viewFile({
				name: 'Document.pdf',
				nodeId: 456,
			})

			expect(viewer.openDocument).not.toHaveBeenCalled()
		})
	})

	describe('RULE: documentStatus computed returns formatted status', () => {
		it('returns formatted status label', () => {
			wrapper = createWrapper({
				document: { status: '3' },
			})

			expect(wrapper.vm.documentStatus).toBe('Signed')
		})

		it('returns correct label for different status', () => {
			wrapper = createWrapper({
				document: { status: '0' },
			})

			expect(wrapper.vm.documentStatus).toBe('Draft')
		})
	})

	describe('RULE: envelopeFilesCount shows robust documents count', () => {
		it('keeps 0 as a valid count instead of hiding it', async () => {
			wrapper = createWrapper({
				document: {
					filesCount: 0,
					files: [],
				},
			})

			await wrapper.vm.$nextTick()

			expect(wrapper.vm.envelopeFilesCount).toBe(0)
			expect(wrapper.text()).toContain('Number of documents:')
			expect(wrapper.text()).toContain('0')
		})

		it('falls back to files length when filesCount is missing', async () => {
			wrapper = createWrapper({
				document: {
					filesCount: undefined as unknown as number,
					files: [
						{ id: 1, status: '3', name: 'first.pdf' },
						{ id: 2, status: '1', name: 'second.pdf' },
					],
				},
			})

			await wrapper.vm.$nextTick()

			expect(wrapper.vm.envelopeFilesCount).toBe(2)
			expect(wrapper.text()).toContain('Number of documents:')
			expect(wrapper.text()).toContain('2')
		})
	})

	describe('RULE: created lifecycle initializes local UI state', () => {
		it('starts file details collapsed on created', () => {
			const files: EnvelopeFile[] = [{ id: 1, status: '3' }]
			wrapper = createWrapper({
				document: { files },
			})

			expect(wrapper.vm.isFileOpen(0)).toBe(false)
		})
	})

	describe('RULE: documentStatus and local UI state together manage file state', () => {
		it('maintains file state across multiple toggles', () => {
			const file: EnvelopeFile = { id: 1, status: '3' }
			wrapper = createWrapper({
				document: { files: [file] },
			})

			wrapper.vm.toggleFileDetail(0)
			expect(wrapper.vm.isFileOpen(0)).toBe(true)

			wrapper.vm.toggleFileDetail(0)
			expect(wrapper.vm.isFileOpen(0)).toBe(false)
		})

		it('reinitializes files when document prop changes', async () => {
			const oldFile: EnvelopeFile = { id: 1, status: '3' }
			wrapper = createWrapper({
				document: { files: [oldFile] },
			})
			wrapper.vm.toggleFileDetail(0)
			expect(wrapper.vm.isFileOpen(0)).toBe(true)

			const newFile: EnvelopeFile = { id: 2, status: '1' }
			await wrapper.setProps({
				document: {
					files: [newFile],
					signers: [],
					filesCount: 1,
					name: 'Updated',
				},
			})

			expect(wrapper.vm.isFileOpen(0)).toBe(false)
			expect('opened' in newFile).toBe(false)
		})
	})

	describe('RULE: signer details show only when local state is open', () => {
		it('shows signer details when toggled open', async () => {
			const signer: EnvelopeSigner = { signed: '2024-06-01' }
			wrapper = createWrapper({
				document: { signers: [signer] },
			})
			wrapper.vm.toggleDetail(0)

			await wrapper.vm.$nextTick()

			expect(wrapper.vm.isSignerOpen(0)).toBe(true)
		})

		it('starts with signer details closed', async () => {
			const signer: EnvelopeSigner = {}
			wrapper = createWrapper({
				document: { signers: [signer] },
			})

			await wrapper.vm.$nextTick()

			expect(wrapper.vm.isSignerOpen(0)).toBe(false)
		})
	})

	describe('RULE: the signer summary follows the backend display status', () => {
		const summaries = (current: EnvelopeValidationWrapper) => current.findAll('[data-test="envelope-signer-summary"]').map((item) => item.text())

		it('keeps the signing progress for signers without a rejection', () => {
			wrapper = createWrapper({
				document: {
					status: 1,
					signers: [
						{ displayName: 'A', displayStatus: 'signed', signed: '2026-09-09', documentsSignedCount: 2, totalDocuments: 2 },
						{ displayName: 'B', displayStatus: 'ready_to_sign', documentsSignedCount: 0, totalDocuments: 2 },
					],
				},
			})

			expect(summaries(wrapper)).toEqual(['2 of 2 documents signed', '0 of 2 documents signed'])
		})

		it('shows a visible rejection instead of the progress', () => {
			wrapper = createWrapper({
				document: {
					status: 2,
					signers: [
						{ displayName: 'A', displayStatus: 'signed', signed: '2026-09-09', documentsSignedCount: 2, totalDocuments: 2 },
						{ displayName: 'B', displayStatus: 'rejected', documentsSignedCount: 0, totalDocuments: 2, rejection: { rejectedAt: '2026-09-10' } },
					],
				},
			})

			expect(summaries(wrapper)).toEqual(['2 of 2 documents signed', 'Rejected'])
		})

		it('gives every hidden signer the same summary', () => {
			wrapper = createWrapper({
				document: {
					status: 1,
					signers: [
						{ displayName: 'A', displayStatus: 'not_signed', documentsSignedCount: 0, totalDocuments: 2 },
						{ displayName: 'B', displayStatus: 'not_signed', documentsSignedCount: 0, totalDocuments: 2 },
					],
				},
			})

			expect(new Set(summaries(wrapper)).size).toBe(1)
			expect(wrapper.text()).not.toContain('Rejected')
		})

		it('shows every signer who did not sign a canceled envelope the same way', () => {
			wrapper = createWrapper({
				document: {
					status: 6,
					signers: [
						{ displayName: 'A', displayStatus: 'signed', signed: '2026-09-09', documentsSignedCount: 2, totalDocuments: 2 },
						{ displayName: 'B', displayStatus: 'ready_to_sign', documentsSignedCount: 0, totalDocuments: 2 },
						{ displayName: 'C', displayStatus: 'not_signed', documentsSignedCount: 0, totalDocuments: 2 },
						{ displayName: 'D', displayStatus: 'draft', documentsSignedCount: 0, totalDocuments: 2 },
					],
				},
			})

			expect(summaries(wrapper)).toEqual([
				'2 of 2 documents signed',
				'No longer able to sign',
				'No longer able to sign',
				'No longer able to sign',
			])
		})

		it('shows when a signer rejected and the visible comment in the details', async () => {
			wrapper = createWrapper({
				document: {
					status: 2,
					signers: [
						{ displayName: 'B', displayStatus: 'rejected', rejection: { rejectedAt: '2026-09-10', comment: 'I do not agree', commentPrivate: true } },
					],
				},
			})
			wrapper.vm.toggleDetail(0)
			await wrapper.vm.$nextTick()

			expect(wrapper.find('[data-test="envelope-signer-state"]').text()).toBe('Status: Rejected')
			expect(wrapper.find('[data-test="envelope-signer-rejected-at"]').text()).toContain('Rejected on:')
			expect(wrapper.find('[data-test="envelope-signer-rejection-comment"]').text()).toContain('I do not agree')
			expect(wrapper.find('[data-test="envelope-signer-rejection-comment"]').text()).toContain('Private')
		})

		it('shows the neutral state of a hidden signer in the details', async () => {
			wrapper = createWrapper({
				document: { status: 1, signers: [{ displayName: 'B', displayStatus: 'not_signed' }] },
			})
			wrapper.vm.toggleDetail(0)
			await wrapper.vm.$nextTick()

			expect(wrapper.find('[data-test="envelope-signer-state"]').text()).toContain('Not signed')
			expect(wrapper.find('[data-test="envelope-signer-rejected-at"]').exists()).toBe(false)
		})

		it('labels the date of a signer who signed', async () => {
			wrapper = createWrapper({
				document: { status: 3, signers: [{ displayName: 'A', displayStatus: 'signed', signed: '2026-09-09' }] },
			})
			wrapper.vm.toggleDetail(0)
			await wrapper.vm.$nextTick()

			expect(wrapper.find('[data-test="envelope-signer-state"]').text()).toBe(`Date signed: Formatted: ${Date.parse('2026-09-09')}`)
		})
	})

	describe('RULE: participants are grouped by role', () => {
		it('renders separate Signers and Observers sections', async () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'Signer One', participantRole: 'signer' },
						{ displayName: 'Observer One', participantRole: 'observer' },
					],
				},
			})

			await wrapper.vm.$nextTick()

			expect(wrapper.text()).toContain('Signers')
			expect(wrapper.text()).toContain('Observers')
			expect(wrapper.vm.participantSections).toHaveLength(2)
			expect(wrapper.vm.participantSections[0].participants[0].displayName).toBe('Signer One')
			expect(wrapper.vm.participantSections[1].participants[0].displayName).toBe('Observer One')
		})

		it('uses Observers as summary title when only observers exist', async () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'Observer One', participantRole: 'observer' },
					],
				},
			})

			await wrapper.vm.$nextTick()

			expect(wrapper.vm.participantsSummaryTitle).toBe('Observers')
		})
	})

	describe('RULE: View PDF button visibility based on isTouchDevice', () => {
		it('has isTouchDevice computed property from mixin', () => {
			wrapper = createWrapper()
			expect(wrapper.vm.isTouchDevice).toBeDefined()
			expect(typeof wrapper.vm.isTouchDevice).toBe('boolean')
		})

		it('renders actions slot when not touch device and file has uuid', async () => {
			const file: EnvelopeFile = { id: 1, uuid: 'test-uuid', nodeId: 123, status: '3', name: 'test.pdf' }
			wrapper = createWrapper({
				document: { files: [file] },
			})

			await wrapper.vm.$nextTick()

			// isTouchDevice value determines which template slot is used
			expect(wrapper.vm.isTouchDevice).toBeDefined()
		})

		it('calls viewFile with correct parameters', async () => {
			wrapper = createWrapper()
			const testFile = {
				uuid: 'test-uuid',
				name: 'test.pdf',
				nodeId: 123,
			}
			wrapper.vm.viewFile(testFile)

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/test-uuid',
				filename: 'test.pdf',
			})
		})

		it('openDocument is called when viewFile is invoked', () => {
			wrapper = createWrapper()
			wrapper.vm.viewFile({
				uuid: 'test-uuid',
				name: 'test.pdf',
				nodeId: 123,
			})

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/test-uuid',
				filename: 'test.pdf',
			})
		})
	})

	describe('device-reported location', () => {
		it('renders the collapsible device-reported location section when metadata is present', async () => {
			wrapper = createWrapper({
				document: {
					signers: [{
						displayName: 'Geo Signer',
						signed: '2024-01-01T00:00:00Z',
						metadata: {
							geolocation: {
								device: {
									status: 'collected',
									latitude: -23.55,
									longitude: -46.63,
									accuracy: 12,
									timestamp: 0,
								},
							},
						},
					}],
				},
			})
			wrapper.vm.toggleDetail(0)
			await wrapper.vm.$nextTick()

			expect(wrapper.vm.isSignerOpen(0)).toBe(true)
			const location = wrapper.findComponent({ name: 'DeviceReportedLocation' })
			expect(location.exists()).toBe(true)
			expect(location.props('geolocation')).toEqual({
				status: 'collected',
				latitude: -23.55,
				longitude: -46.63,
				accuracy: 12,
				timestamp: 0,
			})
		})

		it('does not render device-reported location when geolocation metadata is absent', async () => {
			wrapper = createWrapper({
				document: {
					signers: [{
						displayName: 'Signer',
						signed: '2024-01-01T00:00:00Z',
					}],
				},
			})
			wrapper.vm.toggleDetail(0)
			await wrapper.vm.$nextTick()

			expect(wrapper.findComponent({ name: 'DeviceReportedLocation' }).exists()).toBe(false)
		})
	})
})
