/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getDocumentPdfUrl } from '../../utils/documentPdfUrl.ts'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn() }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (url: string, params: { uuid: string }) => url.replace('{uuid}', params.uuid),
}))

describe('getDocumentPdfUrl', () => {
	beforeEach(() => {
		vi.mocked(getCurrentUser).mockReturnValue(null)
		vi.mocked(loadState).mockReturnValue(null)
	})

	it('keeps a public link shareable even when the signer UUID is available', () => {
		vi.mocked(loadState).mockImplementation((_app, key) => key === 'sign_request_uuid' ? 'sign-request-uuid' : false)

		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid')
	})

	it('uses path segments for a private anonymous PDF in the native viewer', () => {
		vi.mocked(loadState).mockImplementation((_app, key) => key === 'sign_request_uuid' ? 'sign-request-uuid' : true)

		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid/sign/sign-request-uuid')
	})

	it('uses only the document when no sign request was opened', () => {
		vi.mocked(loadState).mockImplementation((_app, key) => key === 'validation_private' ? true : null)
		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid')
	})

	it('keeps the sign request out of the URL of a logged in user', () => {
		vi.mocked(getCurrentUser).mockReturnValue({ uid: 'admin', displayName: 'Admin', isAdmin: true })
		vi.mocked(loadState).mockImplementation((_app, key) => key === 'sign_request_uuid' ? 'sign-request-uuid' : true)

		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid')
	})
})
