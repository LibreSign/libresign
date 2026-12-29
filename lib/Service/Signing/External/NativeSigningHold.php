<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningHoldException;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCP\AppFramework\Http;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class NativeSigningHold {
	public const int HELD_BY_EXTERNAL_SIGNING = Http::STATUS_CONFLICT;
	public const int CHECK_UNAVAILABLE = Http::STATUS_SERVICE_UNAVAILABLE;
	public const int EXTERNAL_SIGNING_REQUIRED = Http::STATUS_UNPROCESSABLE_ENTITY;

	public function __construct(
		private SessionStore $sessions,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	public function assertNativeSigningAllowed(SignRequest $signRequest): void {
		if (!RequestedSigningMethod::forRequest($signRequest)->allowsLibreSign()) {
			throw new ExternalSigningHoldException(
				// TRANSLATORS Error shown to a signer who tries the usual LibreSign signature although the person who sent the document asked for a signature with a certificate from an external signing service.
				$this->l10n->t('The person who requested this signature asked you to sign with a certificate from an external signing service.'),
				self::EXTERNAL_SIGNING_REQUIRED,
			);
		}
		try {
			$held = $this->sessions->holdsSignRequest((int)$signRequest->getId());
		} catch (\Throwable $exception) {
			$this->logger->error('Could not check external signing before native signing', ['exceptionClass' => $exception::class]);
			throw new ExternalSigningHoldException(
				// TRANSLATORS Error shown to a signer when the server cannot confirm that no external signature of the document is pending, so signing is refused for now.
				$this->l10n->t('Signing is temporarily unavailable. Try again later.'),
				self::CHECK_UNAVAILABLE,
			);
		}
		if ($held) {
			throw new ExternalSigningHoldException(
				// TRANSLATORS Error shown to a signer who tries to sign in this browser while a signature requested from an external signing service is still pending.
				$this->l10n->t('An external signature of this document is still pending. Check its status before signing again.'),
				self::HELD_BY_EXTERNAL_SIGNING,
			);
		}
	}
}
