/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig } from 'vitest/config'
import baseConfig from './vitest.config'

// Dedicated config file for StrykerJs. The only difference here is the suppressing of Vitest
// when doing mutation testing so intermediate results (mutants being killed) doens't show up on summary.
export default defineConfig({
	...baseConfig,
	test: {
		...baseConfig.test,
		reporters: [],
	},
})
