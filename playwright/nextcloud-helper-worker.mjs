/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { waitOnNextcloud } from '@nextcloud/e2e-test-server/docker'
import { parentPort, workerData } from 'node:worker_threads'

try {
	await waitOnNextcloud(workerData.address)
	parentPort.postMessage({ value: true })
} catch (error) {
	parentPort.postMessage({ error: String(error.stack ?? error) })
}
