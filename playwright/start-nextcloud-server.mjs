/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { configureNextcloud, docker, getContainer, runExec, runOcc, startNextcloud, stopNextcloud, waitOnNextcloud } from '@nextcloud/e2e-test-server/docker'
import { mkdir, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import process from 'node:process'
import { inspect } from 'node:util'

const branch = process.env.BRANCH ?? 'master'
const port = Number(process.env.NEXTCLOUD_PORT ?? '8042')
const logDirectory = resolve('test-results/server')
let stopping = false
let started = false
let shutdownPromise

// Adapted from Nextcloud Server's Playwright bootstrap. The Mailpit service
// is a consumer-specific dependency, not part of the generic workflow.
async function connectToActionsNetwork() {
	const networks = await docker.listNetworks()
	const network = networks.find((network) => process.env.NEXTCLOUD_E2E_MAILPIT_NETWORK
		? network.Name === process.env.NEXTCLOUD_E2E_MAILPIT_NETWORK
		: !!process.env.GITHUB_ACTIONS && network.Name.startsWith('github_network'))
	if (!network) {
		throw new Error('Mailpit network not found; set NEXTCLOUD_E2E_MAILPIT_NETWORK for local runs')
	}
	await docker.getNetwork(network.Id).connect({ Container: getContainer().id })
}

async function configureLibreSign() {
	// The existing workflow requires native PDF Viewer, not just the browser
	// fallback. The upstream CSS workaround is intentionally identical.
	await configureNextcloud(['notifications', 'activity', 'files_pdfviewer'], branch)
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
	for (const tool of ['java', 'jsignpdf', 'pdftk']) {
		await runOcc(['libresign:install', '--use-local-cert', '--' + tool], { verbose: true })
	}
	await runOcc([
		'libresign:configure:openssl',
		'--cn=Common Name', '--c=BR', '--ou=Organization Unit',
		'--st=Rio de Janeiro', '--o=LibreSign', '--l=Rio de Janeiro',
	], { verbose: true })

	for (const [key, test] of [['java_path', '-x'], ['jsignpdf_path', '-e'], ['pdftk_path', '-f']]) {
		const { stdout } = await runOcc(['config:app:get', 'libresign', key])
		await runExec(['test', test, stdout.trim()])
	}
}

async function shutdown(exitCode) {
	if (shutdownPromise) {
		return shutdownPromise
	}
	stopping = true
	shutdownPromise = (async () => {
		const container = getContainer()
		let running = false
		try {
			await mkdir(logDirectory, { recursive: true })
			const { State: state } = await container.inspect()
			running = state.Running
			await writeFile(resolve(logDirectory, 'container-state.json'), JSON.stringify(state, null, 2))
			const logs = await container.logs({ stdout: true, stderr: true, timestamps: true })
			await writeFile(resolve(logDirectory, 'docker.log'), logs)
		} catch (error) {
			process.stderr.write('Unable to collect container diagnostics: ' + String(error) + '\n')
		}
		// The helper reads the log using exec, which is unavailable after a crash.
		await stopNextcloud(running ? { saveLogTo: resolve(logDirectory, 'nextcloud.log') } : {})
		try {
			await container.inspect()
			process.stderr.write('Nextcloud container remains after cleanup\n')
			exitCode = 1
		} catch (error) {
			if (error.statusCode !== 404) {
				process.stderr.write(inspect(error, { depth: 4 }) + '\n')
				exitCode = 1
			}
		}
		if (exitCode !== 0) {
			await mkdir(logDirectory, { recursive: true })
			await writeFile(resolve(logDirectory, 'infrastructure-failure'), String(exitCode))
		}
		process.exit(exitCode)
	})()
	return shutdownPromise
}

function requestShutdown() {
	// Do not exit while startNextcloud is still creating the container.
	stopping = true
	if (started) {
		void shutdown(0)
	}
}

process.once('SIGTERM', requestShutdown)
process.once('SIGINT', requestShutdown)

try {
	const startedAt = Date.now()
	if (!Number.isInteger(port) || port < 1024 || port > 65535) {
		throw new Error('NEXTCLOUD_PORT must be an integer between 1024 and 65535')
	}
	// The public helper mounts app sources read-only. LibreSign's installer
	// writes its binary installation manifests under appinfo, so copy the
	// mounted checkout into the disposable writable apps volume.
	const ip = await startNextcloud(branch, false, {
		exposePort: port,
		forceRecreate: true,
		mounts: { 'libresign-source': process.cwd() },
	})
	started = true
	if (stopping) {
		await shutdown(0)
	}
	const container = getContainer()
	// An unexpected exit must fail the infrastructure, never restart it.
	void container.wait({ condition: 'not-running' }).then(({ StatusCode }) => {
		if (!stopping) {
			process.stderr.write('Nextcloud container terminated unexpectedly, exit code: ' + StatusCode + '\n')
			void shutdown(1)
		}
	}).catch((error) => {
		if (!stopping) {
			process.stderr.write('Unable to monitor Nextcloud container: ' + String(error) + '\n')
			void shutdown(1)
		}
	})
	await connectToActionsNetwork()
	await waitOnNextcloud(ip)
	if ((await runExec(['test', '-r', 'libresign-source/appinfo/info.xml'], { failOnError: false })).exitCode !== 0) {
		throw new Error('The mounted LibreSign checkout is not readable by the Nextcloud container')
	}
	// The helper has not yet configured ownership of the writable apps path.
	await runExec(['chown', 'www-data:www-data', 'apps-writable'], { user: 'root' })
	await runExec(['sh', '-ec', [
		'mkdir apps-writable/libresign',
		'tar --exclude=.git --exclude=node_modules --exclude=vendor-bin --exclude=test-results --exclude=blob-report --exclude=playwright-report -C libresign-source -cf - . | tar --no-same-owner -C apps-writable/libresign -xf -',
		'test -w apps-writable/libresign/appinfo',
	].join('\n')])
	await configureLibreSign()
	if (stopping) {
		await shutdown(0)
	}
	process.stdout.write('Nextcloud startup and LibreSign configuration: ' + (Date.now() - startedAt) + ' ms\n')
	process.stdout.write('LibreSign Nextcloud container ready for Playwright\n')
	while (!stopping) {
		await new Promise((resolvePromise) => setTimeout(resolvePromise, 5000))
	}
} catch (error) {
	process.stderr.write(inspect(error, { depth: 4 }) + '\n')
	await shutdown(1)
}
