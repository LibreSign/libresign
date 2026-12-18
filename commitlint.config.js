// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// DCO sign-off is also enforced in .husky/commit-msg so merge, revert and
// fixup messages ignored by commitlint still require a Signed-off-by trailer.
module.exports = {
	extends: ['@commitlint/config-conventional'],
	rules: {
		'signed-off-by': [2, 'always', 'Signed-off-by:'],
	},
}
