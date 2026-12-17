// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

module.exports = {
	extends: ['@commitlint/config-conventional'],
	rules: {
		'signed-off-by': [2, 'always', 'Signed-off-by:'],
	},
}
