/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'
import { ExternalSigningAdminError } from '../../../services/externalSigningAdminOcs.ts'

export function administrationErrorMessage(error: unknown): string {
	const status = error instanceof ExternalSigningAdminError ? error.status : null
	switch (status) {
	case 400:
		// TRANSLATORS External signing configuration validation failed on the server.
		return t('libresign', 'The service settings could not be saved. Check the information and try again.')
	case 401:
	case 403:
		// TRANSLATORS External signing administration is restricted to system administrators.
		return t('libresign', 'You do not have permission to manage signing services.')
	case 404:
		// TRANSLATORS The external signing integration or experimental feature is unavailable.
		return t('libresign', 'This signing service is unavailable. Refresh to check again.')
	case 409:
		// TRANSLATORS The server refused the change because the integration is not in the state this page shows, usually after an update made elsewhere.
		return t('libresign', 'This service may have been changed elsewhere. Refresh before trying again.')
	default:
		// TRANSLATORS An external signing administration operation failed.
		return t('libresign', 'The operation could not be completed. Refresh and try again.')
	}
}
