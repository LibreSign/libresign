<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\EmailToken;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\SessionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class Email extends AbstractIdentifyMethod {
	public array $availableSignatureMethods = [
		ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN,
		ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN,
	];
	public string $defaultSignatureMethod = ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN;
	public function __construct(
		protected IdentifyService $identifyService,
		private IdentifyMethodMapper $identifyMethodMapper,
		private IRootFolder $root,
		private ITimeFactory $timeFactory,
		private SessionService $sessionService,
		private FileElementMapper $fileElementMapper,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
		// TRANSLATORS Name of possible authenticator method. This signalize that the signer could be identified by email
		$this->setFriendlyName($this->identifyService->getL10n()->t('Email'));
		parent::__construct(
			$identifyService,
		);
	}

	#[\Override]
	public function validateToRequest(): void {
		$this->throwIfInvalidEmail();
	}

	#[\Override]
	public function validateToIdentify(): void {
		$this->throwIfAccountAlreadyExists();
		$this->throwIfIsAuthenticatedWithDifferentAccount();
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfNeedToCreateAccount();
		$this->throwIfFileNotFound();
		$this->throwIfAlreadySigned();
		$this->renewSession();
		$this->updateIdentifiedAt();
	}

	#[\Override]
	public function validateToSign(): void {
		$this->throwIfAccountAlreadyExists();
		$this->throwIfIsAuthenticatedWithDifferentAccount();
		$this->throwIfInvalidToken();
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfNeedToCreateAccount();
		$this->throwIfFileNotFound();
		$this->throwIfAlreadySigned();
		$this->renewSession();
		$this->updateIdentifiedAt();
	}

	protected function throwIfNeedToCreateAccount(): void {
		$user = $this->userSession->getUser();
		if ($user instanceof IUser) {
			return;
		}
		$settings = $this->getSettings();
		if (!$settings['enabled']) {
			$this->logger->debug('Email identification method is disabled');
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_SHOW_ERROR,
				// TRANSLATORS This signalize that the identification method by email is disabled and the signer can't be identified
				'errors' => [['message' => $this->identifyService->getL10n()->t('Invalid identification method')]],
			]));
			return;
		}
		if (!$settings['can_create_account']) {
			return;
		}
		if ($this->identifyService->getSessionService()->getSignStartTime()) {
			return;
		}
		$email = $this->getEntity()->getIdentifierValue();

		$signer = $this->identifyService->getUserManager()->getByEmail($email);
		if (!$signer) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_CREATE_ACCOUNT,
				// TRANSLATORS Message inviting a guest signer identified by email to create a Nextcloud account before signing.
				'message' => $this->identifyService->getL10n()->t('You need to create an account to sign this file.'),
			]));
		}
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		// TRANSLATORS Error shown when the email already belongs to an existing account and the guest must log in to sign.
		$errors = [$this->identifyService->getL10n()->t('User already exists. Please login.')];
		if ($this->userSession->isLoggedIn()) {
			// TRANSLATORS Error shown when the logged-in user tries to sign a document that was not requested for them.
			$errors[] = $this->identifyService->getL10n()->t('This is not your file');
			$this->userSession->logout();
		}
		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_REDIRECT,
			'errors' => $errors,
			'redirect' => $this->identifyService->getUrlGenerator()->linkToRoute('core.login.showLoginForm', [
				'redirect_url' => $this->identifyService->getUrlGenerator()->linkToRoute(
					'libresign.page.sign',
					['uuid' => $signRequest->getUuid()]
				),
			]),
		]));
	}

	private function throwIfIsAuthenticatedWithDifferentAccount(): void {
		$user = $this->userSession->getUser();
		if (!$user instanceof IUser) {
			return;
		}
		$email = $this->entity->getIdentifierValue();
		if (!empty($user->getEMailAddress()) && $user->getEMailAddress() === $email) {
			return;
		}
		if ($this->getEntity()->getCode() && !$this->getEntity()->getIdentifiedAtDate()) {
			return;
		}
		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_DO_NOTHING,
			'page_state' => 'authentication_required',
			'page_state_data' => [
				// TRANSLATORS Title shown when a signing link is opened while a different authenticated Nextcloud session is active. This is an expected security check, not a system failure.
				'title' => $this->identifyService->getL10n()->t('Authentication required'),
				// TRANSLATORS Description shown when the current authenticated Nextcloud session cannot be used to sign a document because it does not match the authorized signer.
				'description' => $this->identifyService->getL10n()->t('The current authenticated session cannot be used to sign this document.'),
				'noteType' => 'info',
				'icon' => 'info',
			],
			'errors' => [[
				// TRANSLATORS Guidance shown when the current authenticated Nextcloud session cannot be used to sign a document because it does not match the authorized signer. Keep it generic and do not mention emails or delivery channels.
				'message' => $this->identifyService->getL10n()->t('To continue, sign out from the current account and open the signing link again, or open the signing link in a browser session where this account is not active.'),
			]],
		]));
	}

	private function throwIfAccountAlreadyExists(): void {
		$user = $this->userSession->getUser();
		if (!$user instanceof IUser) {
			return;
		}
		$email = $this->entity->getIdentifierValue();
		$signer = $this->identifyService->getUserManager()->getByEmail($email);
		if (!$signer) {
			return;
		}
		foreach ($signer as $s) {
			if ($s->getUID() === $user->getUID()) {
				return;
			}
		}
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		// TRANSLATORS Error shown when the email already belongs to an existing account and the guest must log in to sign.
		$errors = [$this->identifyService->getL10n()->t('User already exists. Please login.')];
		if ($this->userSession->isLoggedIn()) {
			// TRANSLATORS Error shown when the logged-in user tries to sign a document that was not requested for them.
			$errors[] = $this->identifyService->getL10n()->t('This is not your file');
			$this->userSession->logout();
		}
		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_REDIRECT,
			'errors' => $errors,
			'redirect' => $this->identifyService->getUrlGenerator()->linkToRoute('core.login.showLoginForm', [
				'redirect_url' => $this->identifyService->getUrlGenerator()->linkToRoute(
					'libresign.page.sign',
					['uuid' => $signRequest->getUuid()]
				),
			]),
		]));
	}

	#[\Override]
	public function validateToCreateAccount(string $value): void {
		$this->throwIfInvalidEmail();
		$this->throwIfNotAllowedToCreateAccount();
		// The signing link can be forwarded: only who reads the mailbox can own an account with this email.
		$this->throwIfInvalidToken();
		if ($this->identifyService->getUserManager()->userExists($value)) {
			// TRANSLATORS Error shown when creating a guest account for signing and that email is already registered.
			throw new LibresignException($this->identifyService->getL10n()->t('User already exists'));
		}
		if ($this->getEntity()->getIdentifierValue() !== $value) {
			// TRANSLATORS Error shown when the logged-in user tries to sign a document that was not requested for them.
			throw new LibresignException($this->identifyService->getL10n()->t('This is not your file'));
		}
	}

	public function requestCodeToCreateAccount(): void {
		$this->throwIfInvalidEmail();
		$this->throwIfNotAllowedToCreateAccount();
		$this->throwIfMaximumValidityExpired();
		$this->throwIfFileNotFound();
		$this->throwIfAlreadySigned();
		/** @var EmailToken $emailToken */
		$emailToken = $this->getEmptyInstanceOfSignatureMethodByName(ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN);
		$emailToken->setEntity($this->getEntity());
		$emailToken->requestCode();
	}

	private function throwIfNotAllowedToCreateAccount(): void {
		$settings = $this->getSettings();
		if (!$settings['can_create_account']) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_SHOW_ERROR,
				// TRANSLATORS Error shown when guest account creation is disabled and the signer cannot register to sign.
				'errors' => [['message' => $this->identifyService->getL10n()->t('It is not possible to create new accounts.')]],
			]));
		}
	}

	private function throwIfInvalidEmail(): void {
		if (!filter_var($this->entity->getIdentifierValue(), FILTER_VALIDATE_EMAIL)) {
			// TRANSLATORS Error shown when the email address used to identify the signer is invalid.
			throw new LibresignException($this->identifyService->getL10n()->t('Invalid email'));
		}
	}

	#[\Override]
	public function getSettings(): array {
		if (!empty($this->settings)) {
			return $this->settings;
		}
		$this->settings = parent::getSettingsFromDatabase(
			default: [
				'enabled' => false,
				'can_create_account' => false,
			],
			immutable: [
				'test_url' => $this->identifyService->getUrlGenerator()->linkToRoute('settings.MailSettings.sendTestMail'),
			]
		);
		return $this->settings;
	}

	#[\Override]
	public function getDefaultSettings(): array {
		$settings = parent::getDefaultSettings();
		$settings['enabled'] = false;
		$settings['can_create_account'] = false;
		$settings['test_url'] = $this->identifyService->getUrlGenerator()->linkToRoute('settings.MailSettings.sendTestMail');
		return $settings;
	}
}
