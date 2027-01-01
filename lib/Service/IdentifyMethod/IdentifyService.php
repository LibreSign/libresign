<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicyValue;
use OCA\Libresign\Service\SessionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\IHasher;
use Psr\Log\LoggerInterface;

class IdentifyService {
	private const int MAX_CODE_ATTEMPTS = 5;
	private const string CODE_LOCK_INTERVAL = 'PT15M';

	private ?array $savedSettings = null;
	public function __construct(
		private IdentifyMethodMapper $identifyMethodMapper,
		private SessionService $sessionService,
		private ITimeFactory $timeFactory,
		private IEventDispatcher $eventDispatcher,
		private IRootFolder $root,
		private IAppConfig $appConfig,
		private SignRequestMapper $signRequestMapper,
		private IL10N $l10n,
		private FileMapper $fileMapper,
		private IHasher $hasher,
		private IUserManager $userManager,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		private FolderService $folderService,
		private PolicyService $policyService,
	) {
	}

	public function save(IdentifyMethod $identifyMethod): void {
		$this->refreshIdFromDatabaseIfNecessary($identifyMethod);
		if ($identifyMethod->getId()) {
			$this->identifyMethodMapper->update($identifyMethod);
			$this->propagateIdentifiedDateToEnvelopeChildren($identifyMethod);
			return;
		}
		$this->identifyMethodMapper->insertOrUpdate($identifyMethod);
		$this->propagateIdentifiedDateToEnvelopeChildren($identifyMethod);
		return;
	}

	/**
	 * Count the attempt of using a verification code.
	 *
	 * A code accepts a few attempts. After that a new one is necessary, and it
	 * is only sent some time later. The count belongs to the signer and not to
	 * the network address, that an attacker can change.
	 *
	 * @return bool true when the attempt has to be refused without verifying the code
	 */
	public function isCodeAttemptRefused(IdentifyMethod $identifyMethod): bool {
		return !$this->identifyMethodMapper->registerCodeAttempt(
			$identifyMethod->getId(),
			self::MAX_CODE_ATTEMPTS,
			$this->timeFactory->getDateTime(),
		);
	}

	/**
	 * @return bool true when the attempts were exceeded a short time ago
	 */
	public function isCodeRequestRefused(IdentifyMethod $identifyMethod): bool {
		$this->identifyMethodMapper->resetCodeAttempts(
			$identifyMethod->getId(),
			$this->timeFactory->getDateTime()->sub(new \DateInterval(self::CODE_LOCK_INTERVAL)),
		);
		return $this->identifyMethodMapper->countCodeAttempts($identifyMethod->getId()) >= self::MAX_CODE_ATTEMPTS;
	}

	public function resetCodeAttempts(IdentifyMethod $identifyMethod): void {
		$this->identifyMethodMapper->resetCodeAttempts($identifyMethod->getId());
	}

	private function propagateIdentifiedDateToEnvelopeChildren(IdentifyMethod $identifyMethod): void {
		if (!$identifyMethod->getIdentifiedAtDate()) {
			return;
		}

		if (!$identifyMethod->getSignRequestId()) {
			return;
		}

		$signRequest = $this->signRequestMapper->getById($identifyMethod->getSignRequestId());
		$fileEntity = $this->fileMapper->getById($signRequest->getFileId());

		if ($fileEntity->getNodeType() === 'envelope') {
			$envelopeId = $fileEntity->getId();
		} elseif ($fileEntity->hasParent()) {
			$envelopeId = $fileEntity->getParentFileId();
		} else {
			return;
		}

		$children = $this->signRequestMapper->getByEnvelopeChildrenAndIdentifyMethod(
			$envelopeId,
			$signRequest->getId(),
		);

		foreach ($children as $childSignRequest) {
			// Skip the current sign request to avoid updating it twice
			if ($childSignRequest->getId() === $signRequest->getId()) {
				continue;
			}

			$childMethods = $this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($childSignRequest->getId());

			foreach ($childMethods as $childEntity) {
				if (
					$childEntity->getIdentifierKey() === $identifyMethod->getIdentifierKey()
					&& $childEntity->getIdentifierValue() === $identifyMethod->getIdentifierValue()
				) {
					$childEntity->setIdentifiedAtDate($identifyMethod->getIdentifiedAtDate());
					$this->identifyMethodMapper->update($childEntity);
				}
			}
		}
	}

	public function delete(IdentifyMethod $identifyMethod): void {
		if ($identifyMethod->getId()) {
			$this->identifyMethodMapper->delete($identifyMethod);
		}
	}

	private function refreshIdFromDatabaseIfNecessary(IdentifyMethod $identifyMethod): void {
		if ($identifyMethod->getId()) {
			return;
		}
		if (!$identifyMethod->getSignRequestId() || !$identifyMethod->getIdentifierKey()) {
			return;
		}

		$identifyMethods = $this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($identifyMethod->getSignRequestId());
		$exists = array_filter($identifyMethods, fn (IdentifyMethod $current): bool => $current->getIdentifierKey() === $identifyMethod->getIdentifierKey());
		if ($exists === []) {
			return;
		}
		$exists = current($exists);
		$identifyMethod->setId($exists->getId());
	}

	public function getSavedSettings(): array {
		if ($this->savedSettings !== null) {
			return $this->savedSettings;
		}

		$resolved = $this->getPolicyService()->resolve(IdentifyMethodsPolicy::KEY)->getEffectiveValue();
		$normalizedPayload = IdentifyMethodsPolicyValue::normalize($resolved);
		$settings = IdentifyMethodsPolicyValue::extractFactors($normalizedPayload);
		$globalCanCreateAccount = IdentifyMethodsPolicyValue::resolveGlobalCanCreateAccount($normalizedPayload);

		if ($globalCanCreateAccount !== null) {
			foreach ($settings as &$setting) {
				if (($setting['name'] ?? null) === IdentifyMethodService::IDENTIFY_EMAIL) {
					$setting['can_create_account'] = $globalCanCreateAccount;
				}
			}
			unset($setting);
		}

		$this->savedSettings = $settings;
		return $this->savedSettings;
	}

	public function getEventDispatcher(): IEventDispatcher {
		return $this->eventDispatcher;
	}

	public function getSessionService(): SessionService {
		return $this->sessionService;
	}

	public function getTimeFactory(): ITimeFactory {
		return $this->timeFactory;
	}

	public function getRootFolder(): IRootFolder {
		return $this->root;
	}

	public function getAppConfig(): IAppConfig {
		return $this->appConfig;
	}

	public function getSignRequestMapper(): SignRequestMapper {
		return $this->signRequestMapper;
	}

	public function getL10n(): IL10N {
		return $this->l10n;
	}

	public function getFileMapper(): FileMapper {
		return $this->fileMapper;
	}

	public function getHasher(): IHasher {
		return $this->hasher;
	}

	public function getUserManager(): IUserManager {
		return $this->userManager;
	}

	public function getUrlGenerator(): IURLGenerator {
		return $this->urlGenerator;
	}

	public function getLogger(): LoggerInterface {
		return $this->logger;
	}

	public function getFolderService(): FolderService {
		return $this->folderService;
	}

	public function getPolicyService(): PolicyService {
		return $this->policyService;
	}
}
