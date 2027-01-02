<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\MailPayload;
use OCA\Libresign\Service\Notification\NotificationDeliveryRegistrar;
use OCA\Libresign\Service\Notification\NotificationEnvelopeCodec;
use OCA\Libresign\Service\Notification\NotificationMessage;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignedCopyMail\SignedCopyMailPolicy;
use OCA\Libresign\Service\Policy\Provider\SignedCopyMail\SignedCopyMailPolicyValue;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Queues the signed copy mails of a completed request in the notification
 * delivery outbox: one delivery per recipient. A recipient receives access
 * links, never the document: one link for each document the recipient
 * signed, so an envelope never widens what a signer can open.
 *
 * The delivery key is derived from the request and the recipient, so a
 * repeated completion never queues a second mail for the same recipient.
 * Nextcloud account holders who turned the notification off are skipped.
 */
class SignedCopyMailService {
	public const EVENT_TYPE = 'signed_copy';
	/** Activity setting type that account holders use to opt out of this mail. */
	public const ACTIVITY_TYPE = 'libresign_signed_copy';
	/** Sign request metadata flag set by the requester for each signer. */
	public const METADATA_KEY = 'sendSignedCopy';

	public function __construct(
		private FileMapper $fileMapper,
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodMapper $identifyMethodMapper,
		private IUserManager $userManager,
		private NotificationPreferenceResolver $preferences,
		private PolicyService $policyService,
		private NotificationDeliveryRegistrar $registrar,
		private NotificationEnvelopeCodec $codec,
		private MailChannel $mailChannel,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
	}

	/** @return int Number of deliveries queued by this call. */
	public function queue(FileEntity $file): int {
		if ($file->getStatus() !== FileStatus::SIGNED->value || $file->hasParent()) {
			return 0;
		}
		$policy = $this->resolvePolicy($file);
		if (!$policy['enabled']) {
			return 0;
		}

		$documents = $file->isEnvelope()
			? $this->fileMapper->getChildrenFiles($file->getId())
			: [$file];

		$queued = 0;
		foreach ($this->collectRecipients($documents) as $recipient) {
			$message = new NotificationMessage(
				// One stable source per request: the delivery key then only
				// differs by recipient, which makes a repeated completion a no-op.
				self::EVENT_TYPE . ':' . $file->getUuid(),
				self::EVENT_TYPE,
				'mail',
				$file,
				$recipient['signRequest'],
				$recipient['email'],
				new MailPayload(
					$recipient['displayName'],
					signRequestIds: $recipient['signRequestIds'],
					linkValidityDays: $policy['link_validity_days'],
				),
			);
			try {
				$delivery = $this->registrar->register($message, $this->mailChannel, $this->codec->encode($message));
				if ($delivery->getState() !== NotificationDeliveryState::PENDING->value) {
					continue;
				}
				$argument = ['id' => $delivery->getId()];
				if (!$this->jobList->has(DeliverNotification::class, $argument)) {
					$this->jobList->add(DeliverNotification::class, $argument);
					$queued++;
				}
			} catch (\Throwable $e) {
				$this->logger->error('Failed to register signed copy mail delivery', [
					'fileId' => $file->getId(),
					'signRequestId' => $recipient['signRequest']->getId(),
					'exception' => $e,
				]);
			}
		}
		return $queued;
	}

	/** @return array{enabled: bool, link_validity_days: int} */
	private function resolvePolicy(FileEntity $file): array {
		$userId = $file->getUserId();
		$value = $this->policyService
			->resolveForUserId(SignedCopyMailPolicy::KEY, $userId !== '' ? $userId : null)
			->getEffectiveValue();
		return SignedCopyMailPolicyValue::normalize($value);
	}

	/**
	 * @param FileEntity[] $documents
	 * @return array<string, array{email: string, displayName: string, signRequest: SignRequest, signRequestIds: list<int>}>
	 */
	private function collectRecipients(array $documents): array {
		$recipients = [];
		foreach ($documents as $document) {
			foreach ($this->signRequestMapper->getByFileId($document->getId()) as $signRequest) {
				try {
					if (!$this->wantsSignedCopy($signRequest)) {
						continue;
					}
					$email = $this->resolveEmail($signRequest);
					if ($email === null) {
						continue;
					}
					$key = strtolower($email);
					$recipients[$key] ??= [
						'email' => $email,
						'displayName' => $signRequest->getDisplayName(),
						'signRequest' => $signRequest,
						'signRequestIds' => [],
					];
					// Only this recipient's own sign request of this document.
					$recipients[$key]['signRequestIds'][] = $signRequest->getId();
				} catch (\Throwable $e) {
					$this->logger->error('Failed to resolve signed copy mail recipient', [
						'fileId' => $document->getId(),
						'signRequestId' => $signRequest->getId(),
						'exception' => $e,
					]);
				}
			}
		}
		return $recipients;
	}

	private function wantsSignedCopy(SignRequest $signRequest): bool {
		$metadata = $signRequest->getMetadata() ?? [];
		return ($metadata[self::METADATA_KEY] ?? false) === true
			&& $signRequest->getSigned() !== null;
	}

	/**
	 * Only the `email` method and the email address of an `account` can receive
	 * this mail. Account holders keep opt-out control regardless of identifier
	 * order or whether they were invited only by email, and external addresses
	 * respect the administrator's global email setting.
	 */
	private function resolveEmail(SignRequest $signRequest): ?string {
		$identifyMethods = $this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		$emailCandidates = [];
		$accountEmail = null;

		foreach ($identifyMethods as $identifyMethod) {
			if ($identifyMethod->isDeletedAccount()) {
				return null;
			}
			$key = $identifyMethod->getIdentifierKey();
			$value = $identifyMethod->getIdentifierValue();
			if ($key === IdentifyMethodService::IDENTIFY_ACCOUNT) {
				$user = $this->userManager->get($value);
				if (!$user instanceof IUser
					|| $this->preferences->isEmailNotificationDisabled($user->getUID(), self::ACTIVITY_TYPE, true)
				) {
					return null;
				}
				$candidate = (string)$user->getEMailAddress();
				if ($accountEmail === null && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
					$accountEmail = $candidate;
				}
				continue;
			}
			if ($key === IdentifyMethodService::IDENTIFY_EMAIL && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
				$emailCandidates[] = $value;
			}
		}

		if ($accountEmail !== null) {
			return $accountEmail;
		}

		if ($emailCandidates === []) {
			return null;
		}

		if ($this->preferences->isEmailNotificationGloballyDisabled(self::ACTIVITY_TYPE, true)) {
			return null;
		}

		foreach ($emailCandidates as $email) {
			if ($this->hasOptedOutUserForEmail($email)) {
				return null;
			}
		}

		return $emailCandidates[0];
	}

	private function hasOptedOutUserForEmail(string $email): bool {
		$users = $this->userManager->getByEmail($email);
		if (!is_iterable($users)) {
			return false;
		}
		foreach ($users as $user) {
			if ($user instanceof IUser
				&& $this->preferences->isEmailNotificationDisabled($user->getUID(), self::ACTIVITY_TYPE, true)
			) {
				return true;
			}
		}
		return false;
	}
}
