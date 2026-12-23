<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\SessionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\IHasher;
use Psr\Log\LoggerInterface;

class Account extends AbstractIdentifyMethod {
	public array $availableSignatureMethods = [
		ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN,
		ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN,
		ISignatureMethod::SIGNATURE_METHOD_PASSWORD,
	];
	public string $defaultSignatureMethod = ISignatureMethod::SIGNATURE_METHOD_PASSWORD;
	public function __construct(
		protected IdentifyService $identifyService,
		private IUserManager $userManager,
		private IEventDispatcher $eventDispatcher,
		private IdentifyMethodMapper $identifyMethodMapper,
		private IUserSession $userSession,
		private IURLGenerator $urlGenerator,
		private IRootFolder $root,
		private IHasher $hasher,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private SessionService $sessionService,
		private MailService $mail,
	) {
		// TRANSLATORS Name of possible authenticator method. This signalize that the signer could be identified by Nextcloud acccount
		$this->setFriendlyName($this->identifyService->getL10n()->t('Account'));
		parent::__construct(
			$identifyService,
		);
	}

	#[\Override]
	public function validateToRequest(): void {
		$signer = $this->getSigner();
		$this->validateSignatureMethodsForRequest($signer);
	}

	private function validateSignatureMethodsForRequest(IUser $signer): void {
		foreach ($this->getSignatureMethods() as $signatureMethod) {
			if (!$signatureMethod->isEnabled()) {
				continue;
			}
			if ($signatureMethod->getName() === ISignatureMethod::SIGNATURE_METHOD_EMAIL_TOKEN) {
				$this->validateEmailForEmailToken($signer);
			}
		}
	}

	private function validateEmailForEmailToken(IUser $signer): void {
		$email = $signer->getEMailAddress();
		if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new LibresignException(
				// TRANSLATORS Error shown when a signer identified by Nextcloud account has no valid email address for notifications.
				$this->identifyService->getL10n()->t('Signer without valid email address')
			);
		}
	}

	#[\Override]
	public function validateToIdentify(): void {
		$signer = $this->getSigner();
		$this->throwIfNotAuthenticated();
		$this->authenticatedUserIsTheSigner($signer);
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfAlreadySigned();
		$this->throwIfFileNotFound();
		$this->renewSession();
		$this->updateIdentifiedAt();
	}

	#[\Override]
	public function validateToSign(): void {
		$this->validateToInspect();
		$this->throwIfNoCodeWasChecked();
		$this->throwIfAlreadySigned();
		$this->renewSession();
		$this->updateIdentifiedAt();
	}

	#[\Override]
	public function validateToInspect(): void {
		$signer = $this->getSigner();
		$this->throwIfNotAuthenticated();
		$this->authenticatedUserIsTheSigner($signer);
		$this->throwIfSentCodeIsInvalid();
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfFileNotFound();
	}

	public function belongsTo(IUser $user): bool {
		$identifierValue = $this->entity->getIdentifierValue();
		$userId = $user->getUID();
		if ($this->resolveSignerUser($identifierValue)?->getUID() !== $userId) {
			return false;
		}
		return $userId === $identifierValue || count($this->userManager->getByEmail($identifierValue)) === 1;
	}

	private function getSigner(): IUser {
		$identifierValue = $this->entity->getIdentifierValue();
		$signer = $this->resolveSignerUser($identifierValue);
		if (!$signer instanceof IUser) {
			$this->logger->warning('Account identify could not resolve signer user', [
				'identifier' => $identifierValue,
				'signRequestId' => $this->entity->getSignRequestId(),
			]);
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_DO_NOTHING,
				// TRANSLATORS Error shown when the Nextcloud account used to identify the signer is invalid.
				'errors' => [['message' => $this->identifyService->getL10n()->t('Invalid user')]],
			]));
		}
		return $signer;
	}

	private function resolveSignerUser(?string $identifierValue): ?IUser {
		if ($identifierValue === null || $identifierValue === '') {
			return null;
		}

		$signer = $this->userManager->get($identifierValue);
		if ($signer instanceof IUser) {
			return $signer;
		}

		$byEmail = $this->userManager->getByEmail($identifierValue);
		if (is_array($byEmail)) {
			if (count($byEmail) === 1 && $byEmail[0] instanceof IUser) {
				return $byEmail[0];
			}
			if (count($byEmail) > 1) {
				// Shared emails cannot identify a unique Nextcloud account signer.
				return null;
			}
		}

		// Some backends can miss a direct get() while still returning the exact
		// UID through search. Never collapse case variants here: distinct
		// case-sensitive backend accounts must remain distinct identities.
		foreach ($this->userManager->search($identifierValue) as $candidate) {
			if ($candidate instanceof IUser && $candidate->getUID() === $identifierValue) {
				return $candidate;
			}
		}

		// Last resort when UserManager cannot resolve the identifier but the
		// active session already is that account (UID or unique email value).
		$sessionUser = $this->userSession->getUser();
		if ($sessionUser instanceof IUser && $this->userMatchesIdentifier($sessionUser, $identifierValue)) {
			return $sessionUser;
		}

		return null;
	}

	private function userMatchesIdentifier(IUser $user, string $identifierValue): bool {
		if ($user->getUID() === $identifierValue) {
			return true;
		}
		$email = $user->getEMailAddress();
		return is_string($email) && $email !== '' && strcasecmp($email, $identifierValue) === 0;
	}

	private function authenticatedUserIsTheSigner(IUser $signer): void {
		$user = $this->userSession->getUser();
		// Compare UIDs only: UserManager/session may return distinct IUser
		// instances for the same account. Never authorize by shared email —
		// multiple accounts can use the same address while account identify
		// still targets a single UID.
		if ($user instanceof IUser && $user->getUID() === $signer->getUID()) {
			return;
		}

		$this->logger->warning('Account identify session does not match signer', [
			'sessionUid' => $user instanceof IUser ? $user->getUID() : null,
			'signerUid' => $signer->getUID(),
			'identifier' => $this->entity->getIdentifierValue(),
			'signRequestId' => $this->entity->getSignRequestId(),
		]);
		throw new LibresignException(json_encode([
			'action' => JSActions::ACTION_DO_NOTHING,
			// TRANSLATORS Error shown when the Nextcloud account used to identify the signer is invalid.
			'errors' => [['message' => $this->identifyService->getL10n()->t('Invalid user')]],
		]));
	}

	private function throwIfNotAuthenticated(): void {
		if (!$this->userSession->getUser() instanceof IUser) {
			$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_REDIRECT,
				// TRANSLATORS Error shown when signing requires a logged-in Nextcloud account and the visitor is anonymous.
				'errors' => [$this->identifyService->getL10n()->t('You are not logged in. Please log in.')],
				'redirect' => $this->urlGenerator->linkToRoute('core.login.showLoginForm', [
					'redirect_url' => $this->urlGenerator->linkToRoute(
						'libresign.page.sign',
						['uuid' => $signRequest->getUuid()]
					),
				]),
			]));
		}
	}

	#[\Override]
	public function getSettings(): array {
		if (!empty($this->settings)) {
			return $this->settings;
		}
		$this->settings = $this->getSettingsFromDatabase(
			default: [
				'enabled' => $this->isEnabledByDefault(),
			]
		);
		return $this->settings;
	}

	private function isEnabledByDefault(): bool {
		$config = $this->identifyService->getSavedSettings();

		// Remove not enabled
		$config = array_filter($config, fn ($i): bool => isset($i['enabled']) && $i['enabled'] ? true : false);

		$current = array_reduce($config, function ($carry, $config) {
			if ($config['name'] === $this->name) {
				return $config;
			}
			return $carry;
		}, []);

		$total = count($config);

		if ($total === 0) {
			return true;
		}

		if ($total === 1 && !empty($current)) {
			return true;
		}
		return false;
	}
}
