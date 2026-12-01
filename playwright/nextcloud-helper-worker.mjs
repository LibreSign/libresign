/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { startNextcloud, waitOnNextcloud } from '@nextcloud/e2e-test-server/docker'
import { parentPort, workerData } from 'node:worker_threads'

try {
	const value = workerData.operation === 'start'
		? await startNextcloud(...workerData.args)
		: await waitOnNextcloud(...workerData.args)
	parentPort.postMessage({ value })
} catch (error) {
	parentPort.postMessage({ error: String(error.stack ?? error) })
}
