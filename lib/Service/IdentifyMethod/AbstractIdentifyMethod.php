<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdentifyMethod;

use DateTime;
use InvalidArgumentException;
use OC\AppFramework\Http as AppFrameworkHttp;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Events\SendSignNotificationEvent;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\AbstractSignatureMethod;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\MaximumValidityPolicyValue;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Vendor\Wobeto\EmailBlur\Blur;
use OCP\Files\NotFoundException;
use OCP\IUser;

abstract class AbstractIdentifyMethod implements IIdentifyMethod {
	/**
	 * Semantic error code of the invalid verification code error: the closest
	 * HTTP status with one extra digit (401 -> 4010), so it is not mistaken
	 * for an HTTP status code.
	 */
	public const int CODE_INVALID_TOKEN = 4010;

	protected IdentifyMethod $entity;
	protected string $name;
	protected string $friendlyName;
	protected ?IUser $user = null;
	protected string $codeSentByUser = '';
	private bool $hasCodeSentByUser = false;
	protected array $settings = [];
	protected bool $willNotify = true;
	/**
	 * @var string[]
	 */
	public array $availableSignatureMethods = [];
	protected string $defaultSignatureMethod = '';
	/**
	 * @var AbstractSignatureMethod[]
	 */
	protected array $signatureMethods = [];
	public function __construct(
		protected IdentifyService $identifyService,
	) {
		$className = (new \ReflectionClass($this))->getShortName();
		$this->name = lcfirst($className);
		$this->cleanEntity();
	}

	#[\Override]
	public static function getId(): string {
		return lcfirst(substr(strrchr(static::class, '\\'), 1));
	}

	#[\Override]
	public function getName(): string {
		return $this->name;
	}

	#[\Override]
	public function getFriendlyName(): string {
		return $this->friendlyName;
	}

	#[\Override]
	public function setFriendlyName(string $friendlyName): void {
		$this->friendlyName = $friendlyName;
	}

	#[\Override]
	public function setCodeSentByUser(string $code): void {
		$this->codeSentByUser = $code;
		$this->hasCodeSentByUser = true;
	}

	#[\Override]
	public function cleanEntity(): void {
		$this->entity = new IdentifyMethod();
		$this->entity->setIdentifierKey($this->name);
	}

	#[\Override]
	public function setEntity(IdentifyMethod $entity): void {
		$this->entity = $entity;
	}

	#[\Override]
	public function getEntity(): IdentifyMethod {
		return $this->entity;
	}

	#[\Override]
	public function signatureMethodsToArray(): array {
		return array_map(fn (AbstractSignatureMethod $method): array => $method->toArray(), $this->signatureMethods);
	}

	/**
	 * @return string[]
	 */
	public function getAvailableSignatureMethods(): array {
		return $this->availableSignatureMethods;
	}

	#[\Override]
	public function getEmptyInstanceOfSignatureMethodByName(string $name): AbstractSignatureMethod {
		if (!in_array($name, $this->getAvailableSignatureMethods())) {
			throw new InvalidArgumentException(sprintf('%s is not a valid signature method of identify method %s', $name, $this->getName()));
		}
		$className = 'OCA\Libresign\Service\IdentifyMethod\\SignatureMethod\\' . ucfirst($name);
		if (!class_exists($className)) {
			throw new InvalidArgumentException('Invalid signature method. Set at identify method the list  of available signature methdos with right values.');
		}
		/** @var AbstractSignatureMethod */
		$signatureMethod = clone \OCP\Server::get($className);
		$signatureMethod->cleanEntity();
		return $signatureMethod;
	}

	/**
	 * @return AbstractSignatureMethod[]
	 */
	#[\Override]
	public function getSignatureMethods(): array {
		return $this->signatureMethods;
	}

	#[\Override]
	public function getSettings(): array {
		$this->getSettingsFromDatabase();
		return $this->settings;
	}

	#[\Override]
	public function getDefaultSettings(): array {
		$this->signatureMethods = [];
		foreach ($this->availableSignatureMethods as $signatureMethodName) {
			$signatureMethod = $this->getEmptyInstanceOfSignatureMethodByName($signatureMethodName);
			if ($signatureMethodName === $this->defaultSignatureMethod) {
				$signatureMethod->enable();
			}
			$this->signatureMethods[$signatureMethodName] = $signatureMethod;
		}

		return [
			'name' => $this->name,
			'friendly_name' => $this->getFriendlyName(),
			'enabled' => true,
			'requirement' => IdentifyMethodRequirement::REQUIRED->value,
			'signatureMethods' => $this->signatureMethodsToArray(),
		];
	}

	#[\Override]
	public function notify(?string $deliveryEventId = null): bool {
		if (!$this->willNotify) {
			return false;
		}
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		$libresignFile = $this->identifyService->getFileMapper()->getById($signRequest->getFileId());
		$this->identifyService->getEventDispatcher()->dispatchTyped(new SendSignNotificationEvent(
			$signRequest,
			$libresignFile,
			$this,
			$deliveryEventId,
		));
		return true;
	}

	#[\Override]
	public function willNotifyUser(bool $willNotify): void {
		$this->willNotify = $willNotify;
	}

	#[\Override]
	public function validateToRequest(): void {
	}

	#[\Override]
	public function validateToCreateAccount(string $value): void {
	}

	#[\Override]
	public function validateToIdentify(): void {
	}

	#[\Override]
	public function validateToSign(): void {
	}

	#[\Override]
	public function validateToInspect(): void {
		throw new LibresignException('Signer identity cannot be inspected with this identification method');
	}

	protected function throwIfFileNotFound(): void {
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		$fileEntity = $this->identifyService->getFileMapper()->getById($signRequest->getFileId());

		$filesToCheck = [];

		if ($fileEntity->getNodeType() === 'envelope') {
			$children = $this->identifyService->getFileMapper()->getChildrenFiles($fileEntity->getId());
			foreach ($children as $child) {
				$filesToCheck[] = [
					'uuid' => $child->getUuid(),
					'nodeId' => $child->getNodeId(),
				];
			}
		} else {
			$filesToCheck[] = [
				'uuid' => $fileEntity->getUuid(),
				'nodeId' => $fileEntity->getNodeId(),
			];
		}

		foreach ($filesToCheck as $fileInfo) {
			if (!is_int($fileInfo['nodeId'])) {
				throw new LibresignException(json_encode([
					'action' => JSActions::ACTION_DO_NOTHING,
					// TRANSLATORS Error shown during signer identification when the related document cannot be found.
					'errors' => [['message' => $this->identifyService->getL10n()->t('File not found')]],
				]), AppFrameworkHttp::STATUS_NOT_FOUND);
			}

			$storageUserId = $this->identifyService->getFileMapper()
				->getStorageUserIdByUuid($fileInfo['uuid']);
			$folderService = $this->identifyService->getFolderService();
			$previousUserId = $folderService->getUserId();
			$folderService->setUserId($storageUserId);
			try {
				$folderService->getFileByNodeId($fileInfo['nodeId']);
			} catch (NotFoundException $e) {
				throw new LibresignException(json_encode([
					'action' => JSActions::ACTION_DO_NOTHING,
					// TRANSLATORS Error shown during signer identification when the related document cannot be found.
					'errors' => [['message' => $this->identifyService->getL10n()->t('File not found')]],
				]), AppFrameworkHttp::STATUS_NOT_FOUND, $e);
			} finally {
				$folderService->setUserId($previousUserId);
			}
		}
	}

	protected function throwIfMaximumValidityExpired(): void {
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		$maximumValidity = $this->getRequestMaximumValidity($signRequest);
		if ($maximumValidity <= 0) {
			return;
		}
		$now = $this->identifyService->getTimeFactory()->getDateTime();
		$expirationDate = (clone $signRequest->getCreatedAt())
			->add(new \DateInterval('PT' . $maximumValidity . 'S'));
		if ($expirationDate < $now) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_DO_NOTHING,
				// TRANSLATORS Error shown when the signing request has reached its maximum validity and can no longer be renewed.
				'errors' => [['message' => $this->identifyService->getL10n()->t('This signing request has expired and can no longer be used.')]],
			]));
		}
	}

	protected function throwIfSentCodeIsInvalid(): void {
		if ($this->hasCodeSentByUser) {
			$this->throwIfInvalidToken();
		}
	}

	protected function throwIfNoCodeWasChecked(): void {
		if (!$this->hasCodeSentByUser) {
			$this->throwIfInvalidToken();
		}
	}

	protected function throwIfInvalidToken(): void {
		$code = $this->getEntity()->getCode();
		if ($code === null || $code === '') {
			// TRANSLATORS Error shown when the verification code entered by the signer is incorrect.
			throw new LibresignException($this->identifyService->getL10n()->t('Invalid code.'), self::CODE_INVALID_TOKEN);
		}
		if (empty($this->codeSentByUser)) {
			// TRANSLATORS Error shown when the verification code entered by the signer is incorrect.
			throw new LibresignException($this->identifyService->getL10n()->t('Invalid code.'), self::CODE_INVALID_TOKEN);
		}
		if ($this->identifyService->isCodeAttemptRefused($this->getEntity())) {
			$this->throwTooManyCodeAttempts();
		}
		if (!$this->identifyService->getHasher()->verify($this->codeSentByUser, $code)) {
			// TRANSLATORS Error shown when the verification code entered by the signer is incorrect.
			throw new LibresignException($this->identifyService->getL10n()->t('Invalid code.'), self::CODE_INVALID_TOKEN);
		}
		$this->identifyService->resetCodeAttempts($this->getEntity());
	}

	protected function throwIfCodeRequestRefused(): void {
		if ($this->identifyService->isCodeRequestRefused($this->getEntity())) {
			$this->throwTooManyCodeAttempts();
		}
	}

	private function throwTooManyCodeAttempts(): never {
		// TRANSLATORS Error shown when the signer entered a wrong verification code too many times.
		throw new LibresignException($this->identifyService->getL10n()->t('Too many invalid codes. Wait 15 minutes and request a new code.'), self::CODE_INVALID_TOKEN);
	}

	protected function renewSession(): void {
		$this->identifyService->getSessionService()->setIdentifyMethodId($this->getEntity()->getId());
		$renewalInterval = $this->getRuntimeConfigInt(ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL, SessionService::NO_RENEWAL_INTERVAL);
		if ($renewalInterval <= 0) {
			return;
		}
		$this->identifyService->getSessionService()->resetDurationOfSignPage($renewalInterval);
	}

	protected function updateIdentifiedAt(): void {
		if (!$this->getEntity()->isIdentifiedOnceValidated()) {
			return;
		}
		$this->getEntity()->setIdentifiedAtDate($this->identifyService->getTimeFactory()->getDateTime());
		$this->willNotify = false;
		$this->identifyService->save($this->getEntity());
		$this->notify();
	}

	protected function throwIfRenewalIntervalExpired(): void {
		$renewalInterval = $this->getRuntimeConfigInt(ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL, SessionService::NO_RENEWAL_INTERVAL);
		if ($renewalInterval <= 0) {
			return;
		}
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		$startTime = $this->identifyService->getSessionService()->getSignStartTime();
		if ($startTime > 0) {
			$startTime = new DateTime('@' . $startTime, new \DateTimeZone('UTC'));
		} else {
			$startTime = null;
		}
		$createdAt = $signRequest->getCreatedAt();
		$lastAttempt = $this->getEntity()->getLastAttemptDate();
		$identifiedAt = $this->getEntity()->getIdentifiedAtDate();
		$lastActionDate = max(
			$startTime,
			$createdAt,
			$lastAttempt,
			$identifiedAt,
		);
		$now = $this->identifyService->getTimeFactory()->getDateTime();
		$endRenewal = (clone $lastActionDate)
			->add(new \DateInterval('PT' . $renewalInterval . 'S'));
		if ($endRenewal < $now) {
			if ($this->getName() === 'email') {
				$blur = new Blur($this->getEntity()->getIdentifierValue());
				throw new LibresignException(json_encode([
					'action' => $this->getRenewAction(),
					// TRANSLATORS title that is displayed at screen to notify the signer that the link to sign the document expired
					'title' => $this->identifyService->getL10n()->t('Link expired'),
					'body' => $this->identifyService->getL10n()->t(
						"The link to sign the document has expired.\n"
						. 'We will send a new link to the email %1$s.' . "\n"
						. 'Click below to receive the new link and be able to sign the document.',
						[$blur->make()]
					),
					'uuid' => $signRequest->getUuid(),
					// TRANSLATORS Button to renew the link to sign the document. Renew is the action to generate a new sign link when the link expired.
					'renewButton' => $this->identifyService->getL10n()->t('Renew'),
				]));
			}
			$this->validateToRenew($this->user);
		}
	}

	private function getRenewAction(): int {
		return match ($this->name) {
			'email' => JSActions::ACTION_RENEW_EMAIL,
			default => throw new InvalidArgumentException('Invalid identify method name'),
		};
	}

	/**
	 * The maximum validity stored on the request when it was sent, resolved for
	 * the requester. Drafts, and requests sent before the value was stored, use the
	 * current policy of the requester: the signer may have no account, or belong
	 * to groups with other rules.
	 */
	private function getRequestMaximumValidity(SignRequest $signRequest): int {
		$fileId = $signRequest->getFileId();
		if ($fileId === null) {
			return $this->getRuntimeConfigInt(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, SessionService::NO_MAXIMUM_VALIDITY);
		}
		$fileMapper = $this->identifyService->getFileMapper();
		$file = $fileMapper->getById($fileId);
		if (FileStatusService::isPolicySnapshotFrozen($file, $fileMapper->findEnvelope($file))) {
			$stored = MaximumValidityPolicyValue::snapshotResolver($fileMapper)->findSnapshot($file);
			if (isset($stored['seconds'])) {
				return $stored['seconds'];
			}
		}
		return MaximumValidityPolicyValue::normalize($this->identifyService->getPolicyService()
			->resolveForUserId(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, $file->getUserId())
			->getEffectiveValue());
	}

	private function getRuntimeConfigInt(string $key, int $default): int {
		$resolved = $this->identifyService->getPolicyService()->resolve($key);
		$value = $resolved->getEffectiveValue();
		return $value !== null ? (int)$value : $default;
	}

	protected function throwIfAlreadySigned(): void {
		$signRequest = $this->identifyService->getSignRequestMapper()->getById($this->getEntity()->getSignRequestId());
		$fileEntity = $this->identifyService->getFileMapper()->getById($signRequest->getFileId());
		if ($fileEntity->getStatus() === FileStatus::SIGNED->value
			|| $signRequest->getSigned()
		) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_REDIRECT,
				// TRANSLATORS Error shown when the signer tries to sign a document that is already signed.
				'errors' => [['message' => $this->identifyService->getL10n()->t('File already signed.')]],
				'redirect' => $this->identifyService->getUrlGenerator()->linkToRoute(
					'libresign.page.validationFilePublic',
					['uuid' => $signRequest->getUuid()]
				),
			]));
		}
	}

	protected function getSettingsFromDatabase(array $default = [], array $immutable = []): array {
		if ($this->settings) {
			return $this->settings;
		}
		$this->loadSavedSettings();
		$default = array_merge(
			[
				'name' => $this->name,
				'friendly_name' => $this->getFriendlyName(),
				'enabled' => true,
				'requirement' => IdentifyMethodRequirement::REQUIRED->value,
				'signatureMethods' => $this->signatureMethodsToArray(),
			],
			$default
		);
		$this->removeKeysThatDontExists($default);
		$this->overrideImmutable($immutable);
		$this->settings = $this->applyDefault($this->settings, $default);
		$this->settings['requirement'] ??= IdentifyMethodRequirement::REQUIRED->value;
		return $this->settings;
	}

	private function overrideImmutable(array $immutable): void {
		$this->settings = array_merge($this->settings, $immutable);
	}

	private function loadSavedSettings(): void {
		$config = $this->identifyService->getSavedSettings();
		$this->settings = array_reduce($config, function (array $carry, array $config): array {
			if ($config['name'] === $this->name) {
				return $config;
			}
			return $carry;
		}, []);
		$enabled = false;
		$availableSignatureMethods = $this->getAvailableSignatureMethods();
		foreach ($availableSignatureMethods as $signatureMethodName) {
			$this->signatureMethods[$signatureMethodName]
				= $this->getEmptyInstanceOfSignatureMethodByName($signatureMethodName);
			if (isset($this->settings['signatureMethods'][$signatureMethodName]['enabled'])
				&& $this->settings['signatureMethods'][$signatureMethodName]['enabled']
			) {
				$this->signatureMethods[$signatureMethodName]->enable();
				$enabled = true;
			}
		}
		if (isset($this->settings['signatureMethods'])) {
			foreach (array_keys($this->settings['signatureMethods']) as $signatureMethodName) {
				if (!in_array($signatureMethodName, $availableSignatureMethods, true)) {
					unset($this->settings['signatureMethods'][$signatureMethodName]);
				}
			}
		}
		if (!$enabled && $this->defaultSignatureMethod) {
			$this->signatureMethods[$this->defaultSignatureMethod]->enable();
		}
	}

	private function applyDefault(array $customConfig, array $default): array {
		foreach ($default as $key => $value) {
			if (!isset($customConfig[$key])) {
				$customConfig[$key] = $value;
			} elseif (gettype($value) !== gettype($customConfig[$key])) {
				$customConfig[$key] = $value;
			} elseif (gettype($value) === 'array') {
				$customConfig[$key] = $this->applyDefault($customConfig[$key], $value);
			}
		}
		return $customConfig;
	}

	#[\Override]
	public function save(?string $deliveryEventId = null): void {
		$this->identifyService->save($this->getEntity());
		$this->notify($deliveryEventId);
	}

	#[\Override]
	public function delete(): void {
		$this->identifyService->delete($this->getEntity());
	}

	private function removeKeysThatDontExists(array $default): void {
		$diff = array_diff_key($this->settings, $default);
		foreach (array_keys($diff) as $invalidKey) {
			unset($this->settings[$invalidKey]);
		}
	}

	#[\Override]
	public function validateToRenew(?IUser $user = null): void {
		$this->throwIfMaximumValidityExpired();
		$this->throwIfAlreadySigned();
		$this->throwIfFileNotFound();
	}
}
