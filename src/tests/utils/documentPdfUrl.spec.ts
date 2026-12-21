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

	it('adds the opened sign request for someone without an account', () => {
		vi.mocked(loadState).mockReturnValue('sign-request-uuid')

		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid?signRequestUuid=sign-request-uuid')
	})

	it('uses only the document when no sign request was opened', () => {
		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid')
	})

	it('keeps the sign request out of the URL of a logged in user', () => {
		vi.mocked(getCurrentUser).mockReturnValue({ uid: 'admin', displayName: 'Admin', isAdmin: true })
		vi.mocked(loadState).mockReturnValue('sign-request-uuid')

		expect(getDocumentPdfUrl('file-uuid')).toBe('/apps/libresign/p/pdf/file-uuid')
	})
})
