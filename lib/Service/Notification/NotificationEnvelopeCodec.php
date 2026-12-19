<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Notification;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\SignRequest\SignerLanguageService;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;

/**
 * Versioned, encrypted transport handoff. Never serialize PHP objects, mail
 * credentials, verification codes, or arbitrary payload classes into the queue.
 * The encrypted snapshot also supports cancellation after a signer is removed.
 */
final class NotificationEnvelopeCodec {
	private const MAX_BODY_BYTES = 16384;

	public function __construct(
		private ICrypto $crypto,
		private IManager $notifications,
	) {
	}

	public function encode(NotificationMessage $message): string {
		$payload = match (true) {
			$message->payload instanceof IdDocRejectionPayload => [
				'type' => 'id_doc_rejection',
				'reason' => $message->payload->reason,
				'accountSigner' => $message->payload->accountSigner,
				'recipientUserId' => $message->payload->recipientUserId,
			],
			$message->payload instanceof MailPayload => [
				'type' => 'mail',
				'displayName' => $message->payload->displayName,
				'firstNotification' => $message->payload->firstNotification,
			],
			$message->payload instanceof GatewayPayload => [
				'type' => 'gateway',
				'gatewayName' => $message->payload->gatewayName,
				'body' => $message->payload->body,
				'extra' => $message->payload->extra,
			],
			$message->payload instanceof InAppPayload => $this->snapshotNotification($message->payload),
			$message->payload instanceof DataPayload => [
				'type' => 'data',
				'data' => $message->payload->data,
			],
			default => throw new \LogicException('Notification payload cannot be queued'),
		};
		$encoded = json_encode([
			'v' => 1,
			'sourceEventId' => $message->sourceEventId,
			'eventType' => $message->eventType,
			'channel' => $message->channel,
			'historyMethod' => $message->historyMethod,
			'file' => [
				'id' => $message->file->getId(),
				'uuid' => $message->file->getUuid(),
				'name' => $message->file->getName(),
				'userId' => $message->file->getUserId(),
				'nodeId' => $message->file->getNodeId(),
			],
			'signRequest' => [
				'id' => $message->signRequest->getId(),
				'fileId' => $message->signRequest->getFileId(),
				'uuid' => $message->signRequest->getUuid(),
				'displayName' => $message->signRequest->getDisplayName(),
				'description' => $message->eventType === 'id_doc_rejected' ? null : $message->signRequest->getDescription(),
				'participantRole' => $message->signRequest->getParticipantRole(),
				'language' => $this->getSignerLanguage($message->signRequest),
			],
			'payload' => $payload,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		if (strlen($encoded) > self::MAX_BODY_BYTES) {
			throw new \LogicException('Notification handoff exceeds the allowed size');
		}
		return $this->crypto->encrypt($encoded);
	}

	private function getSignerLanguage(SignRequest $request): ?string {
		$language = ($request->getMetadata() ?? [])[SignerLanguageService::METADATA_KEY] ?? null;
		return is_string($language) && $language !== '' ? $language : null;
	}

	private function snapshotNotification(InAppPayload $payload): array {
		$notification = $payload->notification;
		return [
			'type' => 'nextcloud',
			'app' => $notification->getApp(),
			'user' => $notification->getUser(),
			'objectType' => $notification->getObjectType(),
			'objectId' => $notification->getObjectId(),
			'dateTime' => $notification->getDateTime()->format(DATE_ATOM),
			'subject' => $notification->getSubject(),
			'subjectParameters' => $notification->getSubjectParameters(),
		];
	}

	public function decode(NotificationDelivery $delivery): NotificationMessage {
		$encrypted = $delivery->getMessageEnc();
		if ($encrypted === null || $encrypted === '' || strlen($encrypted) > 131072) {
			throw new \UnexpectedValueException('Notification handoff is unavailable');
		}
		$data = json_decode($this->crypto->decrypt($encrypted), true, 32, JSON_THROW_ON_ERROR);
		if (!is_array($data) || ($data['v'] ?? null) !== 1
			|| ($data['channel'] ?? null) !== $delivery->getChannel()
			|| ($data['eventType'] ?? null) !== $delivery->getEventType()
			|| ($data['file']['id'] ?? null) !== $delivery->getFileId()
			|| ($data['signRequest']['id'] ?? null) !== $delivery->getSignRequestId()
		) {
			throw new \UnexpectedValueException('Notification handoff does not match its delivery');
		}
		$file = new File();
		$file->setId((int)$data['file']['id']);
		$file->setUuid((string)$data['file']['uuid']);
		$file->setName((string)$data['file']['name']);
		$file->setUserId((string)$data['file']['userId']);
		$file->setNodeId($data['file']['nodeId'] === null ? null : (int)$data['file']['nodeId']);

		$request = new SignRequest();
		$request->setId((int)$data['signRequest']['id']);
		$request->setFileId((int)$data['signRequest']['fileId']);
		$request->setUuid((string)$data['signRequest']['uuid']);
		$request->setDisplayName((string)$data['signRequest']['displayName']);
		$request->setDescription($data['signRequest']['description'] === null ? null : (string)$data['signRequest']['description']);
		$request->setParticipantRole((string)$data['signRequest']['participantRole']);
		$language = $data['signRequest']['language'] ?? null;
		if (is_string($language) && $language !== '') {
			$request->setMetadata([SignerLanguageService::METADATA_KEY => $language]);
		}

		$payload = $this->restorePayload($data['payload']);
		return new NotificationMessage(
			(string)$data['sourceEventId'],
			$delivery->getEventType(),
			$delivery->getChannel(),
			$file,
			$request,
			$this->crypto->decrypt($delivery->getRecipientEnc()),
			$payload,
			isset($data['historyMethod']) ? (string)$data['historyMethod'] : null,
		);
	}

	private function restorePayload(array $payload): NotificationPayload {
		return match ($payload['type'] ?? null) {
			'id_doc_rejection' => new IdDocRejectionPayload(
				(string)$payload['reason'],
				(bool)$payload['accountSigner'],
				isset($payload['recipientUserId']) ? (string)$payload['recipientUserId'] : null,
			),
			'mail' => new MailPayload(
				isset($payload['displayName']) ? (string)$payload['displayName'] : null,
				$payload['firstNotification'] === true,
			),
			'gateway' => new GatewayPayload(
				(string)$payload['gatewayName'],
				(string)$payload['body'],
				is_array($payload['extra'] ?? [])
					? $payload['extra'] ?? []
					: throw new \UnexpectedValueException('Invalid gateway delivery options'),
			),
			'data' => new DataPayload(
				is_array($payload['data'] ?? null)
					? $payload['data']
					: throw new \UnexpectedValueException('Invalid extension notification data'),
			),
			'nextcloud' => new InAppPayload(
				$this->notifications->createNotification()
					->setApp((string)$payload['app'])
					->setUser((string)$payload['user'])
					->setObject((string)$payload['objectType'], (string)$payload['objectId'])
					->setDateTime(new \DateTime((string)$payload['dateTime']))
					->setSubject((string)$payload['subject'], $payload['subjectParameters'] ?? []),
			),
			default => throw new \UnexpectedValueException('Unsupported queued notification payload'),
		};
	}
}
