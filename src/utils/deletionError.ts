/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

export function deletionErrorMessage(error: unknown): string {
	const response = (error as { response?: { data?: { ocs?: { data?: { message?: unknown } } } } } | null)?.response
	const message = response?.data?.ocs?.data?.message
	return typeof message === 'string' && message ? message : t('libresign', 'Failed to delete document')
}
