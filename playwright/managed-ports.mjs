/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export function managedPorts(env) {
	const nextcloud = Number(env.NEXTCLOUD_PORT ?? '8042')
	const mailpit = Number(env.MAILPIT_PORT ?? '8025')
	for (const [name, port] of [['NEXTCLOUD_PORT', nextcloud], ['MAILPIT_PORT', mailpit]]) {
		if (!Number.isInteger(port) || port < 1024 || port > 65535) {
			throw new Error(name + ' must be an integer between 1024 and 65535')
		}
	}
	if (nextcloud === mailpit) {
		throw new Error('NEXTCLOUD_PORT and MAILPIT_PORT must be different')
	}
	return { nextcloud, mailpit }
}
