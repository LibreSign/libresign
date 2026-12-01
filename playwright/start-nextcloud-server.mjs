/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { configureNextcloud, docker, getContainer, getContainerName, runExec as execInNextcloud, runOcc as occInNextcloud, saveNextcloudLog, stopNextcloud } from '@nextcloud/e2e-test-server/docker'
import { execFile } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { createConnection, createServer, isIP } from 'node:net'
import { chmod, mkdir, mkdtemp, realpath, rm, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { posix, resolve } from 'node:path'
import process from 'node:process'
import { inspect, promisify } from 'node:util'
import { prepareBinaryCache, restoreBinaryCache, saveBinaryCache } from './binary-cache.mjs'
import { assertNativeDocker, ownsVolumeFromEvents, runNextcloudHelper } from './runtime-guards.mjs'

const branch = process.env.BRANCH ?? 'master'
const port = Number(process.env.NEXTCLOUD_PORT ?? '8042')
const logDirectory = resolve('test-results/server')
const controller = new AbortController()
const execFileAsync = promisify(execFile)
const dockerSocket = 'unix://' + (process.env.DOCKER_SOCKET ?? '/var/run/docker.sock')
let stopping = false
let started = false
let ready = false
let unexpectedExit = false
let removing = false
let startupAttempted = false
let startupSince
let stagingDirectory
let shutdownPromise
let appSource
let binaryCache
let lease
let ownedContainer
let ownsAppsVolume = false
let mailpitNetwork
let mailpitContainer
let relay
const relaySockets = new Set()
const leaseName = 'libresign-playwright-runtime'
const leaseOwner = randomUUID()
const appsVolume = docker.getVolume('apps_writable')

// Always target the immutable owned container, never a later run's name.
function runExec(command, options = {}) {
	controller.signal.throwIfAborted()
	return execInNextcloud(command, { ...options, container: ownedContainer })
}

function runOcc(command, options = {}) {
	controller.signal.throwIfAborted()
	return occInNextcloud(command, { ...options, container: ownedContainer })
}

async function recoverAppsVolumeOwnership(volume) {
	const { stdout } = await execFileAsync('docker', [
		'--host', dockerSocket, 'events',
		'--since', new Date(startupSince).toISOString(),
		'--until', new Date().toISOString(),
		'--filter', 'type=container', '--filter', 'type=volume',
		'--filter', 'event=create', '--filter', 'event=mount', '--filter', 'event=destroy',
		'--format', '{{json .}}',
	], { timeout: 10_000, maxBuffer: 2 * 1024 * 1024 })
	const events = stdout.split('\n').filter(Boolean).map((line) => JSON.parse(line))
	return ownsVolumeFromEvents(events, getContainerName(), 'apps_writable', volume.CreatedAt, startupSince)
}

async function inspectIfPresent(resource) {
	try {
		return await resource.inspect()
	} catch (error) {
		if (error.statusCode !== 404) {
			throw error
		}
		return null
	}
}

// The upstream helper prunes a fixed volume and identifies containers by
// checkout basename. Never let it replace an existing local environment.
// The named Docker volume is an atomic lease between LibreSign invocations.
async function acquireRuntime() {
	const lock = await docker.createVolume({
		Name: leaseName,
		Labels: { 'libresign.playwright.owner': leaseOwner },
	})
	if ((await lock.inspect()).Labels?.['libresign.playwright.owner'] !== leaseOwner) {
		throw new Error('Another LibreSign Playwright run owns this Docker daemon; use an isolated daemon or inspect the stale lease')
	}
	lease = lock
	await assertRuntimeAbsent()
}

async function assertRuntimeAbsent() {
	if (await inspectIfPresent(getContainer()) || await inspectIfPresent(appsVolume)) {
		throw new Error('Existing Nextcloud E2E container or apps_writable volume; refusing to replace it')
	}
}

async function startLocalMailpit() {
	const image = 'axllent/mailpit:v1.31.4'
	if (!await inspectIfPresent(docker.getImage(image))) {
		const stream = await docker.pull(image)
		await new Promise((resolvePull, rejectPull) => docker.modem.followProgress(stream, (error) => error ? rejectPull(error) : resolvePull()))
	}
	controller.signal.throwIfAborted()
	const name = 'libresign-playwright-' + leaseOwner
	mailpitNetwork = await docker.createNetwork({ Name: name, Driver: 'bridge' })
	controller.signal.throwIfAborted()
	mailpitContainer = await docker.createContainer({
		Image: image,
		name: name + '-mailpit',
		ExposedPorts: { '8025/tcp': {} },
		HostConfig: {
			NetworkMode: name,
			PortBindings: { '8025/tcp': [{ HostIp: '127.0.0.1', HostPort: '8025' }] },
		},
		NetworkingConfig: { EndpointsConfig: { [name]: { Aliases: ['mailpit'] } } },
	})
	controller.signal.throwIfAborted()
	await mailpitContainer.start()
	controller.signal.throwIfAborted()
	return name
}

// 0.6.1 publishes exposePort on 0.0.0.0. On native Linux Docker use
// the helper's unpublished bridge IP and a loopback-only TCP relay.
// HTTP is still handled entirely by Nextcloud's Apache server.
async function listenOnLoopback(ip) {
	if (!isIP(ip)) {
		throw new Error('The Nextcloud helper did not return an unpublished container IP')
	}
	relay = createServer((socket) => {
		const upstream = createConnection({ host: ip, port: 80 })
		for (const connection of [socket, upstream]) {
			relaySockets.add(connection)
			connection.on('close', () => relaySockets.delete(connection))
			connection.on('error', () => {
				socket.destroy()
				upstream.destroy()
			})
		}
		socket.pipe(upstream).pipe(socket)
	})
	await new Promise((resolveListen, rejectListen) => {
		relay.once('error', rejectListen)
		relay.listen(port, '127.0.0.1', resolveListen)
	})
}

async function cleanupRelay() {
	if (relay) {
		for (const socket of relaySockets) {
			socket.destroy()
		}
		if (relay.listening) {
			await new Promise((resolveClose) => relay.close(resolveClose))
		}
	}
}

// Adapted from Nextcloud Server's Playwright bootstrap. The Mailpit service
// is a consumer-specific dependency, not part of the generic workflow.
async function connectToActionsNetwork(requestedNetwork) {
	const networks = await docker.listNetworks()
	const network = networks.find((network) => requestedNetwork
		? network.Name === requestedNetwork
		: network.Name.startsWith('github_network'))
	if (!network) {
		throw new Error('Mailpit network not found; set NEXTCLOUD_E2E_MAILPIT_NETWORK for local runs')
	}
	controller.signal.throwIfAborted()
	await docker.getNetwork(network.Id).connect({ Container: ownedContainer.id })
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
	if (restored && downloads === 0) {
		process.stdout.write('Reused all LibreSign binary payloads without downloads\n')
	} else {
		// A partial invalidation generates a new development signing root.
		// Validate the remaining payloads against it before saving a snapshot.
		if (restored && downloads > 0 && downloads < 3) {
			for (const tool of ['java', 'jsignpdf', 'pdftk']) {
				await runOcc(['libresign:install', '--use-local-cert', '--' + tool], { verbose: true })
			}
		}
		await saveBinaryCache(binaryCache, ownedContainer, controller.signal)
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
}

// Use the existing packaging contract rather than mounting developer secrets,
// Git metadata or unrelated build files into the test server.
async function prepareAppSource() {
	stagingDirectory = await mkdtemp(resolve(tmpdir(), 'libresign-e2e-'))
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
				timer = setTimeout(() => reject(new Error('Nextcloud diagnostic collection timed out')), 15_000)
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
		let safeToRelease = true
		const fail = (error) => {
			exitCode = 1
			process.stderr.write(inspect(error, { depth: 4 }) + '\n')
		}
		// Always attempt subsequent cleanup even when diagnostics or the
		// upstream helper fails. Do not remove resources we do not own.
		const attempt = async (operation) => {
			try {
				await operation()
			} catch (error) {
				fail(error)
			}
		}
		await attempt(cleanupRelay)
		if (startupAttempted) {
			safeToRelease = false
			await attempt(async () => {
				const candidate = ownedContainer ?? getContainer()
				const state = await inspectIfPresent(candidate)
				if (state) {
					const sourceMount = state.Mounts?.find((mount) => mount.Destination === '/var/www/html/libresign-source')
					if (sourceMount?.Source !== appSource) {
						throw new Error('Refusing to remove a container not mounted from this run')
					}
					const container = docker.getContainer(state.Id)
					ownsAppsVolume = state.Mounts?.some((mount) => mount.Name === 'apps_writable'
						&& mount.Destination === '/var/www/html/apps-writable')
					if (!state.State.Running) {
						fail(new Error('Nextcloud stopped unexpectedly: ' + state.State.ExitCode))
					}
					await attempt(async () => {
						await mkdir(logDirectory, { recursive: true })
						await writeFile(resolve(logDirectory, 'container-state.json'), JSON.stringify(state.State, null, 2))
						await writeFile(resolve(logDirectory, 'docker.log'), await collectDiagnostic(() => container.logs({ stdout: true, stderr: true, timestamps: true })))
					})
					if (state.State.Running) {
						await attempt(() => collectDiagnostic(() => saveNextcloudLog(resolve(logDirectory, 'nextcloud.log'), container)))
					}
					const beforeRemoval = await inspectIfPresent(container)
					if (!beforeRemoval?.State.Running || unexpectedExit) {
						fail(new Error('Nextcloud stopped before intentional removal'))
					}
					removing = true
					await attempt(() => stopNextcloud({ saveLogTo: '' }))
					// stopNextcloud can swallow a log/removal error. Verify
					// by immutable ID and remove only our own remaining container.
					if (await inspectIfPresent(container)) {
						fail(new Error('Nextcloud container remains after helper cleanup'))
						await container.remove({ force: true })
					}
					if (await inspectIfPresent(container)) {
						throw new Error('Nextcloud container could not be removed')
					}
				} else if (started) {
					fail(new Error('Nextcloud container disappeared before cleanup'))
				}
				const volume = await inspectIfPresent(appsVolume)
				if (volume) {
					if (!ownsAppsVolume && !await recoverAppsVolumeOwnership(volume)) {
						throw new Error('Cannot establish ownership of apps_writable; leaving it untouched')
					}
					await appsVolume.remove()
				}
				safeToRelease = true
			})
		}
		await attempt(async () => {
			if (mailpitContainer) {
				await mailpitContainer.remove({ force: true })
			}
		})
		await attempt(async () => {
			if (mailpitNetwork) {
				await mailpitNetwork.remove()
			}
		})
		if (stagingDirectory) {
			await attempt(() => rm(stagingDirectory, { recursive: true, force: true }))
		}
		if (lease && safeToRelease) {
			await attempt(() => lease.remove())
		}
		if (unexpectedExit) {
			exitCode = 1
		}
		if (exitCode !== 0) {
			await attempt(async () => {
				await mkdir(logDirectory, { recursive: true })
				await writeFile(resolve(logDirectory, 'infrastructure-failure'), String(exitCode))
			})
		}
		process.exit(exitCode)
	})()
	return shutdownPromise
}

function requestShutdown() {
	stopping = true
	controller.abort(new Error('Nextcloud startup or test run cancelled'))
	// Once the helper has created our container, removing it also cancels
	// pending Docker execs (apt, Composer and the signing installers).
	if (ownedContainer) {
		void shutdown(ready ? 0 : 1)
	}
}

process.once('SIGTERM', requestShutdown)
process.once('SIGINT', requestShutdown)

try {
	const startedAt = Date.now()
	if (!Number.isInteger(port) || port < 1024 || port > 65535) {
		throw new Error('NEXTCLOUD_PORT must be an integer between 1024 and 65535')
	}
	// Package the current checkout with the same checks as the legacy CI.
	assertNativeDocker(process.platform, await docker.info())
	controller.signal.throwIfAborted()
	await acquireRuntime()
	appSource = await prepareAppSource()
	binaryCache = await prepareBinaryCache(branch)
	const requestedNetwork = process.env.NEXTCLOUD_E2E_MAILPIT_NETWORK
		?? (process.env.GITHUB_ACTIONS ? undefined : await startLocalMailpit())
	if (stopping) {
		await shutdown(0)
	}
	// The public helper mounts app sources read-only. LibreSign's installer
	// writes its binary installation manifests under appinfo, so copy the
	// packaged checkout into the disposable writable apps volume.
	await assertRuntimeAbsent()
	controller.signal.throwIfAborted()
	startupAttempted = true
	startupSince = Date.now()
	const ip = await runNextcloudHelper('start', [branch, false, {
		mounts: { 'libresign-source': appSource, 'libresign-binary-cache': binaryCache },
	}], controller.signal, 240_000)
	started = true
	const createdContainer = await getContainer().inspect()
	ownedContainer = docker.getContainer(createdContainer.Id)
	ownsAppsVolume = createdContainer.Mounts?.some((mount) => mount.Name === 'apps_writable'
		&& mount.Destination === '/var/www/html/apps-writable')
	if (stopping) {
		await shutdown(0)
	}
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
	await connectToActionsNetwork(requestedNetwork)
	if (stopping) {
		await shutdown(unexpectedExit ? 1 : 0)
	}
	await runNextcloudHelper('wait', [ip], controller.signal, 120_000)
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
	await configureLibreSign()
	if (stopping) {
		await shutdown(unexpectedExit ? 1 : 0)
	}
	await listenOnLoopback(ip)
	if (stopping) {
		await shutdown(unexpectedExit ? 1 : 0)
	}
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
