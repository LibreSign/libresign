/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { configureNextcloud, docker, runExec as execInNextcloud, runOcc as occInNextcloud } from '@nextcloud/e2e-test-server/docker'
import { execFile } from 'node:child_process'
import { createHash, randomUUID } from 'node:crypto'
import { chmod, mkdir, mkdtemp, realpath, rm, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { posix, resolve } from 'node:path'
import process from 'node:process'
import { inspect, promisify } from 'node:util'
import { prepareBinaryCache, publishCacheSnapshot, restoreBinaryCache, saveBinaryCache } from './binary-cache.mjs'
import { assertMakePath, assertNativeDocker, assertOwnedContainer, nextcloudContainerOptions, waitForNextcloud } from './runtime-guards.mjs'
import { managedPorts } from './managed-ports.mjs'
import { acquireCheckoutLock, cleanupRuntime, runtimeLabels } from './runtime-cleanup.mjs'

const branch = process.env.BRANCH ?? 'master'
const { nextcloud: port, mailpit: mailpitPort } = managedPorts(process.env)
const logDirectory = resolve('test-results/server')
const controller = new AbortController()
const execFileAsync = promisify(execFile)
const dockerSocket = 'unix://' + (process.env.DOCKER_SOCKET ?? '/var/run/docker.sock')
let stopping = false
let started = false
let ready = false
let unexpectedExit = false
let removing = false
let stagingDirectory
let shutdownPromise
let appSource
let binaryCache
let ownedContainer
let mailpitContainer
let creatingNextcloud = false
const owner = randomUUID()
const runtimeName = 'libresign-playwright-' + owner
const nextcloudName = runtimeName + '-nextcloud'
const mailpitName = runtimeName + '-mailpit'
let checkout
let releaseCheckoutLock
let ownershipLabel

// Do not abandon an in-flight create simply because shutdown was requested.
// Let it settle within a deadline, then recover only this run's unique name.
const dockerDeadline = () => AbortSignal.timeout(15_000)

// Always target the immutable owned container, never a later run's name.
function runExec(command, options = {}) {
	controller.signal.throwIfAborted()
	return execInNextcloud(command, { ...options, container: ownedContainer })
}

function runOcc(command, options = {}) {
	controller.signal.throwIfAborted()
	return occInNextcloud(command, { ...options, container: ownedContainer })
}

async function inspectIfPresent(resource, timeout = 15_000) {
	try {
		return await resource.inspect({ abortSignal: AbortSignal.timeout(timeout) })
	} catch (error) {
		if (error.statusCode !== 404) {
			throw error
		}
		return null
	}
}

// docker pull is a cancellable child process. A cancelled or failed pull must
// never hold up resource cleanup. Preserve the helper's offline fallback
// only if the requested image is already present.
async function pullImage(image) {
	try {
		const { stdout } = await execFileAsync('docker', ['--host', dockerSocket, 'pull', image], {
			signal: controller.signal,
			timeout: 180_000,
			maxBuffer: 4 * 1024 * 1024,
		})
		process.stdout.write(stdout)
	} catch (error) {
		controller.signal.throwIfAborted()
		if (!await inspectIfPresent(docker.getImage(image))) {
			throw error
		}
		process.stderr.write('Image pull failed; using existing image: ' + image + '\n')
	}
}

async function startLocalMailpit() {
	const image = 'axllent/mailpit:v1.31.4'
	if (!await inspectIfPresent(docker.getImage(image))) {
		await pullImage(image)
	}
	controller.signal.throwIfAborted()
	await docker.createNetwork({ Name: runtimeName, Driver: 'bridge', Labels: ownershipLabel, abortSignal: dockerDeadline() })
	controller.signal.throwIfAborted()
	mailpitContainer = await docker.createContainer({
		Image: image,
		name: mailpitName,
		Labels: ownershipLabel,
		ExposedPorts: { '8025/tcp': {} },
		HostConfig: {
			NetworkMode: runtimeName,
			PortBindings: { '8025/tcp': [{ HostIp: '127.0.0.1', HostPort: String(mailpitPort) }] },
		},
		NetworkingConfig: { EndpointsConfig: { [runtimeName]: { Aliases: ['mailpit'] } } },
		abortSignal: dockerDeadline(),
	})
	controller.signal.throwIfAborted()
	await mailpitContainer.start({ abortSignal: dockerDeadline() })
	controller.signal.throwIfAborted()
	return runtimeName
}

// Use the exact Mailpit service network, not an arbitrary bridge.
async function resolveMailpitNetwork(requestedNetwork) {
	const networks = await docker.listNetworks({ abortSignal: dockerDeadline() })
	const matches = networks.filter((network) => requestedNetwork
		? network.Name === requestedNetwork
		: network.Name.startsWith('github_network'))
	if (matches.length !== 1) {
		throw new Error('Expected exactly one Mailpit network; set NEXTCLOUD_E2E_MAILPIT_NETWORK for local runs')
	}
	return matches[0].Name
}

async function configureLibreSign() {
	// The existing workflow requires native PDF Viewer, not just the browser
	// fallback. The upstream CSS workaround is intentionally identical.
	await configureNextcloud(['notifications', 'activity', 'files_pdfviewer'], branch, ownedContainer)
	controller.signal.throwIfAborted()
	// LibreSign is prepared from the checked-out source, not installed from the app store.
	await runOcc(['app:enable', '--force', 'libresign'], { verbose: true })
	await runExec(['sh', '-ec', [
		'css=apps-writable/files_pdfviewer/css/files_pdfviewer-main.css',
		'listener=apps-writable/files_pdfviewer/lib/Listeners/LoadViewerListener.php',
		'if [ ! -f "$listener" ]; then listener=apps/files_pdfviewer/lib/Listeners/LoadViewerListener.php; css=apps/files_pdfviewer/css/files_pdfviewer-main.css; fi',
		'if [ -f "$css" ] || ! grep -Fq "Util::addStyle(Application::APP_ID, \x27files_pdfviewer-main\x27);" "$listener"; then echo "Review files_pdfviewer CSS workaround" >&2; exit 1; fi',
		'touch "$css"',
	].join('\n')])
	const wal = await runExec(['php', '-r', '$db = new SQLite3("data/owncloud.db"); $db->busyTimeout(5000); echo $db->querySingle("PRAGMA journal_mode = wal;");'])
	if (wal.stdout.trim().toLowerCase() !== 'wal') {
		throw new Error('SQLite WAL was not enabled')
	}

	// Poppler runs inside Nextcloud, not on the browser runner.
	if ((await runExec(['sh', '-c', 'command -v pdfinfo && command -v pdfsig'], { failOnError: false })).exitCode !== 0) {
		await runExec(['apt-get', 'update'], { user: 'root', verbose: true })
		await runExec(['apt-get', 'install', '-y', '--no-install-recommends', 'poppler-utils'], { user: 'root', verbose: true })
	}
	await runExec(['php', '-r', 'foreach (["curl", "gd", "openssl", "pdo_sqlite", "sqlite3", "zip"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: $extension\n"); exit(1); } }'])

	for (const [key, value, type] of [
		['allow_local_remote_servers', 'true', 'boolean'],
		['auth.bruteforce.protection.enabled', 'false', 'boolean'],
		['ratelimit.protection.enabled', 'false', 'boolean'],
		['debug', 'true', 'boolean'],
		// The legacy PHP CLI server did not share AppConfig through APCu.
		// Keep the same database-backed policy fixture semantics: concurrent
		// requests can otherwise repopulate Nextcloud's shared AppConfig cache
		// with pre-write values (including during compound transactions).
		['cache_app_config', 'false', 'boolean'],
		['mail_smtphost', 'mailpit', 'string'],
		['mail_smtpport', '1025', 'integer'],
		['overwrite.cli.url', 'http://localhost:' + port, 'string'],
		['overwritehost', 'localhost:' + port, 'string'],
	]) {
		await runOcc(['config:system:set', key, '--value', value, '--type', type])
	}
	await runOcc(['user:setting', 'admin', 'settings', 'email', 'admin@email.tld'])
	// Verify the SMTP service is reachable before reporting readiness.
	await runExec(['php', '-r', '$socket = fsockopen("mailpit", 1025, $errno, $error, 5); if (!$socket) { exit(1); } fclose($socket);'])
	const restored = await restoreBinaryCache(ownedContainer, controller.signal)
	let downloads = 0
	for (const tool of ['java', 'jsignpdf', 'pdftk']) {
		const result = await runOcc(['libresign:install', '--use-local-cert', '--' + tool], { verbose: true })
		if (result.stdout.includes('Downloading')) {
			downloads++
		}
	}
	const reusedCache = restored && downloads === 0
	if (reusedCache) {
		process.stdout.write('Reused all LibreSign binary payloads without downloads\n')
	} else {
		// A partial invalidation generates a new development signing root.
		// Validate the remaining payloads against it before saving a snapshot.
		if (restored && downloads > 0 && downloads < 3) {
			for (const tool of ['java', 'jsignpdf', 'pdftk']) {
				await runOcc(['libresign:install', '--use-local-cert', '--' + tool], { verbose: true })
			}
		}
	}
	await runOcc([
		'libresign:configure:openssl',
		'--cn=Common Name', '--c=BR', '--ou=Organization Unit',
		'--st=Rio de Janeiro', '--o=LibreSign', '--l=Rio de Janeiro',
	], { verbose: true })

	// e2e-test-server mounts data/ as noexec tmpfs. Keep the downloaded and
	// signed JRE intact, but run its identical copy from the container's
	// executable filesystem. The real installation commands remain unchanged.
	const { stdout } = await runOcc(['config:app:get', 'libresign', 'java_path'])
	let javaPath = stdout.trim()
	if ((await runExec(['test', '-x', javaPath], { failOnError: false })).exitCode !== 0) {
		const { stdout: directory } = await runExec(['mktemp', '-d', '/tmp/libresign-e2e-java.XXXXXX'])
		const destination = directory.trim()
		await runExec(['cp', '-a', posix.dirname(posix.dirname(javaPath)) + '/.', destination])
		javaPath = destination + '/bin/java'
		await runOcc(['config:app:set', 'libresign', 'java_path', '--value', javaPath])
		process.stdout.write('Prepared Java on executable container filesystem\n')
	}
	await runExec([javaPath, '-version'], { verbose: true })

	for (const [key, test] of [['jsignpdf_path', '-d'], ['pdftk_path', '-f']]) {
		const { stdout: path } = await runOcc(['config:app:get', 'libresign', key])
		const result = await runExec(['test', test, path.trim()], { failOnError: false })
		if (result.exitCode !== 0) {
			throw new Error('LibreSign installation path is invalid: ' + key)
		}
	}
	const { stdout: pdftkPath } = await runOcc(['config:app:get', 'libresign', 'pdftk_path'])
	await runExec([javaPath, '-jar', pdftkPath.trim(), '--version'], { verbose: true })
	return !reusedCache && await publishCacheSnapshot(
		() => saveBinaryCache(binaryCache, ownedContainer, controller.signal),
		controller.signal,
	)
}

// Use the existing packaging contract rather than mounting developer secrets,
// Git metadata or unrelated build files into the test server.
async function prepareAppSource() {
	const temporaryRoot = assertMakePath(await realpath(tmpdir()))
	stagingDirectory = await mkdtemp(resolve(temporaryRoot, 'libresign-e2e-'))
	await chmod(stagingDirectory, 0o755)
	const artifacts = resolve(stagingDirectory, 'artifacts')
	const { stdout, stderr } = await execFileAsync('make', [
		'--no-print-directory', 'appstore', 'verify-appstore-package',
		'app_name=libresign',
		'appstore_build_directory=' + artifacts,
		'cert_dir=' + resolve(stagingDirectory, 'certificates'),
	], { signal: controller.signal, maxBuffer: 8 * 1024 * 1024 })
	process.stdout.write(stdout)
	process.stderr.write(stderr)
	return await realpath(resolve(artifacts, 'sign/libresign'))
}

async function collectDiagnostic(operation) {
	let timer
	try {
		return await Promise.race([
			operation(),
			new Promise((_, reject) => {
				timer = setTimeout(() => reject(new Error('Nextcloud diagnostic collection timed out')), 5000)
			}),
		])
	} finally {
		clearTimeout(timer)
	}
}

async function shutdown(exitCode) {
	if (shutdownPromise) {
		return shutdownPromise
	}
	stopping = true
	controller.abort(new Error('Nextcloud runtime is shutting down'))
	shutdownPromise = (async () => {
		const fail = (error) => {
			exitCode = 1
			process.stderr.write(inspect(error, { depth: 4 }) + '\n')
		}
		const attempt = async (operation) => {
			try {
				await operation()
			} catch (error) {
				fail(error)
			}
		}
		if (creatingNextcloud) {
			await attempt(async () => {
				const state = await inspectIfPresent(ownedContainer ?? docker.getContainer(nextcloudName), 5000)
				if (!state) {
					if (started) {
						fail(new Error('Nextcloud container disappeared before cleanup'))
					}
					return
				}
				assertOwnedContainer(state, owner, appSource)
				const container = docker.getContainer(state.Id)
				if (started && !state.State.Running) {
					fail(new Error('Nextcloud stopped unexpectedly: ' + state.State.ExitCode))
				}
				await attempt(async () => {
					await mkdir(logDirectory, { recursive: true })
					await writeFile(resolve(logDirectory, 'container-state.json'), JSON.stringify(state.State, null, 2))
					await writeFile(resolve(logDirectory, 'docker.log'), await collectDiagnostic(() => container.logs({ stdout: true, stderr: true, timestamps: true })))
				})
				if (state.State.Running) {
					// Use a bounded CLI exec instead of the helper's stream-end
					// callback, which can reject outside its promise.
					await attempt(async () => {
						const { stdout } = await execFileAsync('docker', [
							'--host', dockerSocket, 'exec', '--user', 'www-data', state.Id,
							'sh', '-ec', 'if [ -r /var/www/html/data/nextcloud.log ]; then cat /var/www/html/data/nextcloud.log; fi',
						], { timeout: 5000, killSignal: 'SIGKILL', maxBuffer: 8 * 1024 * 1024 })
						await writeFile(resolve(logDirectory, 'nextcloud.log'), stdout)
					})
				}
			})
		}
		removing = true
		// Diagnostics have their own small budget. Always try to remove all
		// owned resources, even if inspection or logging failed. The shared
		// 50s cleanup deadline plus startup/diagnostic budgets fit the 120s
		// Playwright shutdown grace period.
		if (checkout) {
			await attempt(() => cleanupRuntime(docker, checkout, { owner }))
		}
		if (stagingDirectory) {
			await attempt(() => rm(stagingDirectory, { recursive: true, force: true }))
		}
		if (unexpectedExit) {
			exitCode = 1
		}
		if (exitCode !== 0 && releaseCheckoutLock) {
			await attempt(async () => {
				await mkdir(logDirectory, { recursive: true })
				await writeFile(resolve(logDirectory, 'infrastructure-failure'), process.env.LIBRESIGN_PLAYWRIGHT_RUN_ID ?? owner)
			})
		}
		if (releaseCheckoutLock) {
			await attempt(releaseCheckoutLock)
		}
		process.exit(exitCode)
	})()
	return shutdownPromise
}

function requestShutdown() {
	stopping = true
	controller.abort(new Error('Nextcloud startup or test run cancelled'))
	// Pre-start operations are cancellable or deadline-bounded; let a pending
	// create/start settle before cleanup. After start, removing the owned
	// container also interrupts pending configuration execs.
	if (started) {
		void shutdown(ready ? 0 : 1)
	}
}

process.once('SIGTERM', requestShutdown)
process.once('SIGINT', requestShutdown)

try {
	const startedAt = Date.now()
	// Package the current checkout with the same checks as the legacy CI.
	assertNativeDocker(process.platform, await docker.info({ abortSignal: dockerDeadline() }))
	controller.signal.throwIfAborted()
	// Hold the checkout lock until cleanup is complete, including for direct
	// launcher invocations. Recover interrupted runs before new resources.
	releaseCheckoutLock = acquireCheckoutLock(resolve('playwright'))
	checkout = createHash('sha256').update(assertMakePath(await realpath('.'))).digest('hex')
	ownershipLabel = runtimeLabels(checkout, owner)
	await cleanupRuntime(docker, checkout)
	controller.signal.throwIfAborted()
	appSource = await prepareAppSource()
	binaryCache = await prepareBinaryCache(branch)
	const requestedNetwork = process.env.NEXTCLOUD_E2E_MAILPIT_NETWORK
		?? (process.env.GITHUB_ACTIONS ? undefined : await startLocalMailpit())
	const network = await resolveMailpitNetwork(requestedNetwork)
	const options = nextcloudContainerOptions({ name: nextcloudName, owner, checkout, branch, port, appSource, binaryCache, network })
	controller.signal.throwIfAborted()
	await pullImage(options.Image)
	controller.signal.throwIfAborted()
	creatingNextcloud = true
	ownedContainer = await docker.createContainer({ ...options, abortSignal: dockerDeadline() })
	assertOwnedContainer(await ownedContainer.inspect({ abortSignal: dockerDeadline() }), owner, appSource)
	controller.signal.throwIfAborted()
	await ownedContainer.start({ abortSignal: dockerDeadline() })
	started = true
	controller.signal.throwIfAborted()
	const container = ownedContainer
	// An unexpected exit must fail the infrastructure, never restart it.
	const onUnexpectedExit = (message) => {
		if (!removing) {
			unexpectedExit = true
			stopping = true
			process.stderr.write(message + '\n')
			controller.abort(new Error(message))
			void shutdown(1)
		}
	}
	void container.wait({ condition: 'not-running' }).then(({ StatusCode }) => {
		onUnexpectedExit('Nextcloud container terminated unexpectedly, exit code: ' + StatusCode)
	}).catch((error) => {
		onUnexpectedExit('Unable to monitor Nextcloud container: ' + String(error))
	})
	await runExec(['chown', '-R', 'www-data:www-data', '/var/www/html/data'], { user: 'root' })
	await runExec(['chmod', '0770', '/var/www/html/data'], { user: 'root' })
	await waitForNextcloud('127.0.0.1:' + port, controller.signal, 120_000)
	// The shallow CI image uses Apache without mod_rewrite. Enable the
	// standard Nextcloud front controller so POST /login and clean URLs work.
	await runExec(['a2enmod', 'rewrite'], { user: 'root', verbose: true })
	await runOcc(['config:system:set', 'htaccess.RewriteBase', '--value', '/'])
	await runOcc(['maintenance:update:htaccess'], { verbose: true })
	await runExec(['apache2ctl', 'graceful'], { user: 'root', verbose: true })
	if ((await runExec(['test', '-r', 'libresign-source/appinfo/info.xml'], { failOnError: false })).exitCode !== 0) {
		throw new Error('The mounted LibreSign checkout is not readable by the Nextcloud container')
	}
	// The helper has not yet configured ownership of the writable apps path.
	await runExec(['chown', 'www-data:www-data', 'apps-writable'], { user: 'root' })
	await runExec(['sh', '-ec', [
		'mkdir apps-writable/libresign',
		'cp -R libresign-source/. apps-writable/libresign/',
		'test -w apps-writable/libresign/appinfo',
	].join('\n')])
	const cacheRebuilt = await configureLibreSign()
	if (stopping) {
		await shutdown(unexpectedExit ? 1 : 0)
	}
	if (cacheRebuilt) {
		await mkdir(logDirectory, { recursive: true })
		await writeFile(resolve(logDirectory, 'binary-cache-rebuilt'), 'validated\n')
	}
	controller.signal.throwIfAborted()
	ready = true
	process.stdout.write('Nextcloud startup and LibreSign configuration: ' + (Date.now() - startedAt) + ' ms\n')
	process.stdout.write('LibreSign Nextcloud container ready for Playwright\n')
	while (!stopping) {
		await new Promise((resolvePromise) => setTimeout(resolvePromise, 5000))
	}
} catch (error) {
	process.stderr.write(inspect(error, { depth: 4 }) + '\n')
	await shutdown(1)
}
