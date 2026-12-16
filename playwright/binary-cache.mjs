/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { runExec, runOcc } from '@nextcloud/e2e-test-server/docker'
import { execFile } from 'node:child_process'
import { createHash } from 'node:crypto'
import { chmod, mkdir, mkdtemp, readFile, readdir, realpath, rename, rm, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import process from 'node:process'
import { promisify } from 'node:util'

const root = resolve('.cache/libresign-playwright-binaries')
const app = 'apps-writable/libresign'
const execFileAsync = promisify(execFile)

// This cache belongs to the same local developer or pull request trust scope.
// Its development root and manifests establish consistency, not independent
// release provenance. Never consume it in production or privileged workflows.
// Do not copy the database, document-signing certificates or private keys.
export async function prepareBinaryCache(branch) {
	const hash = createHash('sha256').update('v2:' + process.arch + ':' + branch)
	const files = (await readdir('lib/Service/Install', { recursive: true, withFileTypes: true }))
		.filter((file) => file.isFile())
		.map((file) => resolve(file.parentPath, file.name))
	files.push(resolve('lib/Command/Install.php'))
	for (const file of files.sort()) {
		hash.update(await readFile(file))
	}
	await mkdir(root, { recursive: true })
	if (await realpath(root) !== root) {
		throw new Error('Refusing a symlinked LibreSign binary cache directory')
	}
	const path = resolve(root, hash.digest('hex'))
	await mkdir(path, { recursive: true })
	if (await realpath(path) !== path) {
		throw new Error('Refusing a symlinked LibreSign binary cache entry')
	}
	return path
}

function commands(container, signal) {
	return {
		exec: (command, options = {}) => {
			signal.throwIfAborted()
			return runExec(command, { ...options, container })
		},
		occ: (command, options = {}) => {
			signal.throwIfAborted()
			return runOcc(command, { ...options, container })
		},
	}
}

async function getPaths({ exec, occ }) {
	const { stdout: id } = await occ(['config:system:get', 'instanceid'])
	const { stdout: machine } = await exec(['uname', '-m'])
	const instanceId = id.trim()
	const architecture = machine.trim()
	if (!/^[a-z0-9]+$/i.test(instanceId) || !['x86_64', 'aarch64'].includes(architecture)) {
		throw new Error('Unexpected test instance ID or architecture')
	}
	return { architecture, target: 'data/appdata_' + instanceId + '/libresign/' + architecture }
}

// Check snapshot readability and required payload shape before copying.
// The existing LibreSign installer verifies the complete signed file list
// and repairs invalid or incomplete payloads before executing binaries.
export const binaryCacheProbe = [
	'cd "$1" || exit 1',
	'shift',
	'for file do test -f "$file" && test ! -L "$file" && test -r "$file" || exit 1; done',
	'for directory in payload payload/linux payload/linux/java payload/jsignpdf payload/pdftk; do test -d "$directory" && test ! -L "$directory" && test -r "$directory" && test -x "$directory" || exit 1; done',
	// POSIX find and test also work in the external-server tests on macOS.
	'find payload -type d -exec sh -ec \'for path do test -r "$path" && test -x "$path" || exit 1; done\' sh {} + || exit 1',
	'find payload -type f -exec sh -ec \'for path do test -r "$path" || exit 1; done\' sh {} + || exit 1',
	'jars="$(find payload/jsignpdf -type f -name \'*.jar\' -print)" || exit 1',
	'test -n "$jars" || exit 1',
	'test -f payload/pdftk/pdftk.jar && test ! -L payload/pdftk/pdftk.jar || exit 1',
	'set -- payload/linux/java/jdk-*-jre/bin/java',
	'test "$#" -eq 1 && test -f "$1" && test ! -L "$1" && test -x "$1"',
].join('\n')

export async function restoreBinaryCache(container, signal) {
	const { exec, occ } = commands(container, signal)
	const { architecture, target } = await getPaths({ exec, occ })
	const cache = 'libresign-binary-cache'
	const manifestNames = ['linux-java', 'jsignpdf', 'pdftk'].map((resource) => 'install-' + architecture + '-' + resource + '.json')
	const files = ['complete', 'root.crt', ...manifestNames]
	const probe = await exec(['sh', '-ec', binaryCacheProbe, 'sh', cache, ...files], { failOnError: false })
	if (probe.exitCode !== 0) {
		return false
	}
	await exec(['mkdir', '-p', target, app + '/build/tools/certificates/local'])
	await exec(['cp', '-a', '--no-preserve=ownership', cache + '/payload/.', target])
	await exec(['cp', ...manifestNames.map((file) => cache + '/' + file), app + '/appinfo/'])
	await exec(['cp', cache + '/root.crt', app + '/build/tools/certificates/local/root.crt'])
	// Restored app-data files were written outside the Nextcloud filesystem API.
	// If indexing fails, abort this disposable instance rather than execute
	// binaries with an incomplete index or treat the partial restore as a miss.
	await occ(['files:scan-app-data'])
	process.stdout.write('Restored LibreSign binary payload cache\n')
	return true
}

export async function saveBinaryCache(path, container, signal) {
	const { exec, occ } = commands(container, signal)
	const { architecture, target } = await getPaths({ exec, occ })
	const { stdout } = await exec(['mktemp', '-d', '/tmp/libresign-binaries.XXXXXX'])
	const staging = stdout.trim()
	const destination = await mkdtemp(resolve(root, 'staging-'))
	await withSnapshotStaging(async () => {
		await exec(['mkdir', '-p', staging + '/payload/linux'])
		await exec(['cp', '-a', target + '/linux/java', staging + '/payload/linux/'])
		await exec(['cp', '-a', target + '/jsignpdf', target + '/pdftk', staging + '/payload/'])
		await exec(['cp', ...['linux-java', 'jsignpdf', 'pdftk'].map((resource) => app + '/appinfo/install-' + architecture + '-' + resource + '.json'), staging + '/'])
		await exec(['cp', app + '/build/tools/certificates/local/root.crt', staging + '/root.crt'])
		// docker cp cannot see the data tmpfs directly; the snapshot lives in
		// the container filesystem and contains only the dependency payloads.
		await execFileAsync('docker', [
			'--host', 'unix://' + (process.env.DOCKER_SOCKET ?? '/var/run/docker.sock'),
			'cp', container.id + ':' + staging + '/.', destination,
		], { signal, maxBuffer: 1024 * 1024 })
		signal.throwIfAborted()
		await chmod(destination, 0o755)
		await writeFile(resolve(destination, 'complete'), 'v1\n')
		if (await realpath(path) !== path) {
			throw new Error('Refusing to replace a symlinked binary cache entry')
		}
		await rm(path, { recursive: true, force: true })
		await rename(destination, path)
		process.stdout.write('Saved LibreSign binary payload cache\n')
	}, async () => {
		try {
			await rm(destination, { recursive: true, force: true })
		} finally {
			if (!signal.aborted) {
				await exec(['rm', '-rf', staging])
			}
		}
	}, signal)
}

// The publication commit point is the successful rename, not staging cleanup.
// Preserve a published snapshot even if removing temporary data fails.
export async function withSnapshotStaging(publish, cleanup, signal) {
	let published = false
	let publicationError
	try {
		await publish()
		published = true
	} catch (error) {
		publicationError = error
	}
	try {
		await cleanup()
	} catch (error) {
		signal.throwIfAborted()
		if (!published) {
			throw new AggregateError([publicationError, error], 'Binary cache publication and cleanup failed', { cause: error })
		}
		process.stderr.write('Unable to clean published LibreSign binary cache staging: ' + String(error) + '\n')
	}
	signal.throwIfAborted()
	if (!published) {
		throw publicationError
	}
}

// A valid installed runtime must not depend on successfully writing an
// optional cache snapshot. Cancellation is still fatal.
export async function publishCacheSnapshot(save, signal) {
	signal.throwIfAborted()
	try {
		await save()
		signal.throwIfAborted()
		return true
	} catch (error) {
		signal.throwIfAborted()
		process.stderr.write('Unable to save optional LibreSign binary cache: ' + String(error) + '\n')
		return false
	}
}
