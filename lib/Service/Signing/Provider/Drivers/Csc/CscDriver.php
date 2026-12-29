<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\Provider\Drivers\Csc;

use OCA\Libresign\ResponseDefinitions;
use OCP\IL10N;

/**
 * Administrative metadata for the experimental CSC v1 adapter.
 *
 * No configured integration, credential, token or signing session is created here.
 *
 * @psalm-import-type LibresignExternalSigningDriver from ResponseDefinitions
 */
final class CscDriver {
	public const string ID = 'csc-v1';

	public function __construct(
		private IL10N $l10n,
	) {
	}

	/** @return LibresignExternalSigningDriver */
	public function metadata(): array {
		return [
			'id' => self::ID,
			// TRANSLATORS Name of an external signing provider.
			'name' => $this->l10n->t('Cloud Signature Consortium (CSC)'),
			// TRANSLATORS Description of an external signing provider.
			'description' => $this->l10n->t('Sign with an external CSC-compatible service using pre-discovered RSA certificates.'),
			'experimental' => true,
			// The SignerPHP adapter is bundled in 3rdparty.
			'available' => true,
			'unavailableReason' => null,
			'fields' => [
				[
					'key' => 'baseUrl',
					// TRANSLATORS Administrator field for the base URL of a CSC remote signing service.
					'label' => $this->l10n->t('CSC service URL'),
					'type' => 'url',
					'required' => true,
					'secret' => false,
					'validation' => [
						'schemes' => ['https'],
						'allowUserInfo' => false,
					],
				],
				[
					'key' => 'accessToken',
					// TRANSLATORS Optional administrator secret for CSC service authentication.
					'label' => $this->l10n->t('CSC service access token'),
					'type' => 'password',
					'required' => false,
					'secret' => true,
				],
			],
		];
	}
}
