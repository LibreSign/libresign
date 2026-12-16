/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import process from 'node:process'

// Playwright calls onEnd after webServer teardown. Preserve browser failures
// and promote a cleanup failure from this run, not a stale earlier marker.
export default class InfrastructureReporter {
	constructor({ runId, marker = resolve('test-results/server/infrastructure-failure') }) {
		this.runId = runId
		this.marker = marker
	}

	async onEnd(result) {
		if (result.status !== 'passed') {
			return
		}
		try {
			if (await readFile(this.marker, 'utf8') === this.runId) {
				process.stderr.write('Managed Nextcloud infrastructure cleanup failed\n')
				return { status: 'failed' }
			}
		} catch (error) {
			if (error.code !== 'ENOENT') {
				throw error
			}
		}
	}
}
