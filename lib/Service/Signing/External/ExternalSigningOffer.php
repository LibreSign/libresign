<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\ExperimentalFeaturesService;

class ExternalSigningOffer {
	public function __construct(
		private ExperimentalFeaturesService $experimentalFeatures,
		private IntegrationAccess $integrationAccess,
		private SessionStore $sessions,
	) {
	}

	/** @return array{offered: bool, unresolved: bool}|null */
	public function forSigner(File $file, SignRequest $signRequest, bool $signersTurn): ?array {
		if (!$this->experimentalFeatures->isEnabled()) {
			return null;
		}
		$signRequestId = $signRequest->getId();
		$session = $this->sessions->findForSignRequest($signRequestId, AuthorizedRequest::actorOf($signRequestId));
		return [
			'offered' => $signersTurn && $this->integrationAccess->isOfferedTo($file, $signRequest),
			'unresolved' => $session !== null && SessionState::from((string)$session['status'])->holdsTheSigner(),
		];
	}
}
