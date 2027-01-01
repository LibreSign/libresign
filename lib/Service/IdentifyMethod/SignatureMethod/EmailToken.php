<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod\SignatureMethod;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Vendor\Wobeto\EmailBlur\Blur;

class EmailToken extends AbstractSignatureMethod implements IToken {
	public function __construct(
		protected IdentifyService $identifyService,
		protected TokenService $tokenService,
	) {
		// TRANSLATORS Name of possible authenticator method. This signalize that the signer could be identified by email
		$this->setFriendlyName($this->identifyService->getL10n()->t('Email token'));
		parent::__construct(
			$identifyService,
		);
	}

	#[\Override]
	public function validateToSign(): void {
		$this->throwIfInvalidToken();
	}

	#[\Override]
	public function toArray(): array {
		$entity = $this->getEntity();

		$email = $this->getEmail();

		$emailLowercase = strtolower($email);

		$code = $entity->getCode();
		$identifiedAt = $entity->getIdentifiedAtDate();
		$codeSentByUser = $this->codeSentByUser;

		$hasConfirmCode = !empty($code);
		$needCode = empty($code)
			|| empty($identifiedAt)
			|| empty($codeSentByUser);

		return [
			'label' => $this->getFriendlyName(),
			'identifyMethod' => match ($entity->getIdentifierKey()) {
				'emailToken' => 'email',
				default => $entity->getIdentifierKey(),
			},
			'needCode' => $needCode,
			'hasConfirmCode' => $hasConfirmCode,
			'blurredEmail' => $emailLowercase ? $this->blurEmail($emailLowercase) : '',
			'hashOfEmail' => $emailLowercase ? md5($emailLowercase) : '',
		];
	}

	private function getEmail(): string {
		$entity = $this->getEntity();

		return match ($entity->getIdentifierKey()) {
			'email', 'emailToken' => $entity->getIdentifierValue(),
			'account' => $this->identifyService->getUserManager()->get($entity->getIdentifierValue())
				?->getEMailAddress() ?? '',
			default => '',
		};
	}

	private function blurEmail(string $email): string {
		$blur = new Blur($email);
		return $blur->make();
	}

	#[\Override]
	public function requestCode(): void {
		$identifier = $this->getEmail();
		if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
			// TRANSLATORS Generic error shown when a verification code cannot be delivered.
			throw new LibresignException($this->identifyService->getL10n()->t('Unable to send verification code.'));
		}

		$this->throwIfCodeRequestRefused();

		$signRequestMapper = $this->identifyService->getSignRequestMapper();
		$signRequest = $signRequestMapper->getById($this->getEntity()->getSignRequestId());
		$displayName = $signRequest->getDisplayName();
		if ($identifier === $displayName) {
			$displayName = '';
		}
		$code = $this->tokenService->sendCodeByEmail($identifier, $displayName);
		$this->getEntity()->setCode($code);
		$this->identifyService->save($this->getEntity());
	}
}
