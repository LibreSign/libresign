<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\TwofactorGatewayService;

class TwofactorGateway extends AbstractIdentifyMethod {
	public function __construct(
		protected IdentifyService $identifyService,
		private TwofactorGatewayService $twofactorGatewayService,
	) {
		parent::__construct(
			$identifyService,
		);
	}

	#[\Override]
	public function validateToIdentify(): void {
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfFileNotFound();
		$this->throwIfAlreadySigned();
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
		$this->throwIfSentCodeIsInvalid();
		$this->throwIfMaximumValidityExpired();
		$this->throwIfRenewalIntervalExpired();
		$this->throwIfFileNotFound();
	}

	public function isTwofactorGatewayEnabled(): bool {
		return $this->twofactorGatewayService->isGatewayComplete($this->getGatewayName());
	}

	private function getGatewayName(): string {
		return IdentifyMethodService::resolveTwofactorGatewayName($this->getId());
	}

	#[\Override]
	public function getSettings(): array {
		if ($this->settings !== []) {
			return $this->settings;
		}
		$this->settings = parent::getSettingsFromDatabase(
			default: [
				'enabled' => false,
			],
			immutable: [
				'test_url' => $this->identifyService->getUrlGenerator()->linkToRoute('settings.PersonalSettings.index', ['section' => 'security']),
			]
		);
		return $this->settings;
	}
}
