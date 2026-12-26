/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { createL10nMock } from '../../../../testHelpers/l10n.js'
// eslint-disable-next-line perfectionist/sort-imports -- testHelpers/l10n.js must initialize before modules that invoke hoisted vi.mock('@nextcloud/l10n').
import { getObserverPrivateValidationWarningMessage } from '../../../../../views/Settings/PolicyWorkbench/settings/observerValidationAccessConflict.ts'

vi.mock('@nextcloud/l10n', () => createL10nMock())

describe('observerValidationAccessConflict', () => {
	it('returns the shared administrator warning copy', () => {
		expect(getObserverPrivateValidationWarningMessage()).toContain('Email observers receive a link')
		expect(getObserverPrivateValidationWarningMessage()).toContain('authenticated-only validation')
	})
})
