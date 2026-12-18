<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Files;

use OCA\Files\Event\LoadSidebar;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\AccountService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\SignRequest\SignerLanguageService;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @template-implements IEventListener<Event>
 */
class TemplateLoader implements IEventListener {
	public function __construct(
		private IRequest $request,
		private IUserSession $userSession,
		private AccountService $accountService,
		private IInitialState $initialState,
		private SigningRequestValidator $signingRequestValidator,
		private IdentifyMethodService $identifyMethodService,
		private CertificateEngineFactory $certificateEngineFactory,
		private PolicyService $policyService,
		private IAppManager $appManager,
		private TemplateLoaderAssets $assets,
		private SignerLanguageService $signerLanguageService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof LoadSidebar)) {
			return;
		}

		if (!$this->appManager->isEnabledForUser('libresign')) {
			return;
		}

		$initialStatePayload = $this->getInitialStatePayload();
		foreach ($initialStatePayload as $key => $value) {
			$this->initialState->provideInitialState($key, $value);
		}

		if ($initialStatePayload['certificate_ok'] === true) {
			$this->assets->addInitScript(Application::APP_ID, 'libresign-init');
		}

		$this->assets->addScript(Application::APP_ID, 'libresign-tab');
		$this->assets->addStyle(Application::APP_ID, 'libresign-tab');
	}

	protected function getInitialStatePayload(): array {
		return [
			'config' => $this->accountService->getConfig($this->userSession->getUser()),
			'certificate_ok' => $this->certificateEngineFactory->getEngine()->isSetupOk(),
			'effective_policies' => [
				'policies' => $this->policyService->resolveKnownPolicyStates(),
			],
			'can_request_sign' => $this->canRequestSign(),
			'signer_languages' => $this->signerLanguageService->getAvailableLanguages(),
		];
	}

	private function canRequestSign(): bool {
		try {
			$this->signingRequestValidator->canRequestSign($this->userSession->getUser());
			return true;
		} catch (LibresignException) {
			return false;
		}
	}
}
