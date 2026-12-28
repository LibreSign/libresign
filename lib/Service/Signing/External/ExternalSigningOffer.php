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
use Psr\Log\LoggerInterface;

class ExternalSigningOffer {
	public function __construct(
		private ExperimentalFeaturesService $experimentalFeatures,
		private IntegrationAccess $integrationAccess,
		private SessionStore $sessions,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{offered: bool, unresolved: bool}|null */
	public function forSigner(File $file, SignRequest $signRequest, bool $signersTurn): ?array {
		if (!$this->experimentalFeatures->isEnabled()) {
			return null;
		}
		return [
			'offered' => $signersTurn && $this->isOffered($file, $signRequest),
			'unresolved' => $this->holdsTheSigner($signRequest),
		];
	}

	private function isOffered(File $file, SignRequest $signRequest): bool {
		try {
			return $this->integrationAccess->isOfferedTo($file, $signRequest);
		} catch (\Throwable $exception) {
			$this->logger->error('Could not check whether external signing is offered', ['exceptionClass' => $exception::class]);
			return false;
		}
	}

	private function holdsTheSigner(SignRequest $signRequest): bool {
		try {
			return $this->sessions->holdsSignRequest((int)$signRequest->getId());
		} catch (\Throwable $exception) {
			$this->logger->error('Could not check whether an external signature holds the signer', ['exceptionClass' => $exception::class]);
			return true;
		}
	}
}
