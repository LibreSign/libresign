/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { spawn } from 'node:child_process'
import { open } from 'node:fs/promises'

// Stream diagnostics to disk instead of retaining the entire log in memory.
// A large Nextcloud log must not turn a passing browser suite into a failure.
export async function writeCommandLog(path, command, args, timeout = 10_000) {
	const file = await open(path, 'w')
	try {
		await new Promise((resolve, reject) => {
			const child = spawn(command, args, {
				stdio: ['ignore', file.fd, file.fd],
				timeout,
				killSignal: 'SIGKILL',
			})
			child.once('error', reject)
			child.once('close', (code, signal) => {
				if (code === 0) {
					resolve()
				} else {
					reject(new Error(command + ' diagnostic collection failed: ' + (signal ?? code)))
				}
			})
		})
	} finally {
		await file.close()
	}
}
