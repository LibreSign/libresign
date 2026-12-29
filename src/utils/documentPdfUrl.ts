/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'

/**
 * URL of the current PDF of a document.
 *
 * When validation is private, someone without an account can only prove they
 * may read the document with the sign request they opened, so it is added to
 * the URL. The server checks that it belongs to the document.
 *
 * @param uuid The document UUID
 */
export function getDocumentPdfUrl(uuid: string): string {
	const url = generateUrl('/apps/libresign/p/pdf/{uuid}', { uuid })
	if (getCurrentUser() || !loadState<boolean>('libresign', 'validation_private', false)) {
		return url
	}
	const signRequestUuid = loadState<string | null>('libresign', 'sign_request_uuid', null)
	return signRequestUuid
		? `${url}/sign/${encodeURIComponent(signRequestUuid)}`
		: url
}
