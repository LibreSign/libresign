/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Disposable Nextcloud for Playwright, following the @nextcloud/e2e-test-server
// pattern used by other Nextcloud apps. Only LibreSign-specific setup lives here.
import {
	configureNextcloud,
	docker,
	getContainer,
	runExec,
	runOcc,
	startNextcloud,
	stopNextcloud,
	waitOnNextcloud,
} from '@nextcloud/e2e-test-server/docker'
import process from 'node:process'

const branch = process.env.BRANCH ?? 'master'
const port = Number(process.env.NEXTCLOUD_PORT ?? 8089)

async function stop() {
	process.stderr.write('Stopping Nextcloud server…\n')
	await stopNextcloud()
	process.exit(0)
}

process.on('SIGTERM', stop)
process.on('SIGINT', stop)

// In GitHub Actions Mailpit is a service container. Join its network so
// Nextcloud reaches it by the service name "mailpit".
async function joinMailpitNetwork() {
	const network = (await docker.listNetworks()).find(({ Name }) => Name.startsWith('github_network'))
	if (network) {
		await docker.getNetwork(network.Id).connect({ Container: getContainer().id })
	}
}

// The shallow server image has no poppler and Apache runs without mod_rewrite.
async function prepareContainer() {
	await runExec(['sh', '-c', 'command -v pdfsig || (apt-get update && apt-get install -y --no-install-recommends poppler-utils)'], { user: 'root', verbose: true })
	await runExec(['a2enmod', 'rewrite'], { user: 'root', verbose: true })
	await runOcc(['config:system:set', 'htaccess.RewriteBase', '--value', '/'])
	await runOcc(['maintenance:update:htaccess'])
	await runExec(['apache2ctl', 'graceful'], { user: 'root' })
	await runExec(['php', '-r', '(new SQLite3("data/owncloud.db"))->exec("PRAGMA journal_mode = wal;");'])
}

// Upstream files_pdfviewer registers a CSS entry its build does not emit.
// Fail loudly when upstream fixes it, so this workaround gets removed.
async function patchPdfViewerCss() {
	await runExec(['sh', '-ec', [
		'dir=apps-writable/files_pdfviewer; [ -d "$dir" ] || dir=apps/files_pdfviewer',
		'css="$dir/css/files_pdfviewer-main.css"',
		'if [ -f "$css" ] || ! grep -Fq "files_pdfviewer-main" "$dir/lib/Listeners/LoadViewerListener.php"; then echo "Review files_pdfviewer CSS workaround" >&2; exit 1; fi',
		'touch "$css"',
	].join('\n')])
}

async function configureLibreSign() {
	for (const [key, value, type] of [
		['allow_local_remote_servers', 'true', 'boolean'],
		['auth.bruteforce.protection.enabled', 'false', 'boolean'],
		['ratelimit.protection.enabled', 'false', 'boolean'],
		['debug', 'true', 'boolean'],
		// Policy fixtures write AppConfig directly; do not serve stale APCu copies.
		['cache_app_config', 'false', 'boolean'],
		['mail_smtphost', 'mailpit', 'string'],
		['mail_smtpport', '1025', 'integer'],
		['overwrite.cli.url', `http://localhost:${port}`, 'string'],
		['overwritehost', `localhost:${port}`, 'string'],
	]) {
		await runOcc(['config:system:set', key, '--value', value, '--type', type])
	}
	await runOcc(['user:setting', 'admin', 'settings', 'email', 'admin@email.tld'])

	for (const tool of ['java', 'jsignpdf', 'pdftk']) {
		await runOcc(['libresign:install', '--use-local-cert', `--${tool}`], { verbose: true })
	}
	await runOcc([
		'libresign:configure:openssl',
		'--cn=Common Name',
		'--c=BR',
		'--ou=Organization Unit',
		'--st=Rio de Janeiro',
		'--o=LibreSign',
		'--l=Rio de Janeiro',
	], { verbose: true })

	// The data directory is a noexec tmpfs, so run Java from a copy outside it.
	const { stdout } = await runOcc(['config:app:get', 'libresign', 'java_path'])
	const javaHome = stdout.trim().replace(/\/bin\/java$/, '')
	await runExec(['cp', '-a', javaHome, '/tmp/libresign-java'])
	await runOcc(['config:app:set', 'libresign', 'java_path', '--value', '/tmp/libresign-java/bin/java'])
	await runExec(['/tmp/libresign-java/bin/java', '-version'], { verbose: true })
}

// libresign:install --use-local-cert writes signed manifests into appinfo/,
// so the app cannot use the default read-only mount. Copy it instead.
async function copyAppSource() {
	await runExec(['chown', 'www-data:www-data', 'apps-writable'], { user: 'root' })
	await runExec(['sh', '-ec', [
		'mkdir apps-writable/libresign',
		'tar -C libresign-source --exclude=./node_modules --exclude=./.git --exclude=./tests --exclude=./playwright --exclude=./test-results -cf - . | tar -C apps-writable/libresign -xf -',
	].join('\n')])
}

try {
	const ip = await startNextcloud(branch, false, { exposePort: port, mounts: { 'libresign-source': process.cwd() } })
	await waitOnNextcloud(ip)
	await joinMailpitNetwork()
	await copyAppSource()
	await prepareContainer()
	await configureNextcloud(['notifications', 'activity', 'files_pdfviewer', 'libresign'], branch)
	await patchPdfViewerCss()
	await configureLibreSign()
} catch (error) {
	process.stderr.write(`Nextcloud setup failed: ${error?.stack ?? error}\n`)
	await stopNextcloud()
	process.exit(1)
}

process.stdout.write('LibreSign Nextcloud container ready for Playwright\n')

// Keep the process alive until Playwright stops it.
while (true) {
	await new Promise((resolve) => setTimeout(resolve, 5000))
}
