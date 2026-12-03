<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignRequestStatus;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @method void setId(int $uid)
 * @method int getId()
 * @method void setFileId(int $fileId)
 * @method ?int getFileId()
 * @method void setUuid(string $uuid)
 * @method string getUuid()
 * @method void setDescription(?string $description)
 * @method ?string getDescription()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getCreatedAt()
 * @method void setSigned(\DateTime $signed)
 * @method ?\DateTime getSigned()
 * @method void setSignedHash(string $hash)
 * @method ?string getSignedHash()
 * @method void setDisplayName(string $displayName)
 * @method string getDisplayName()
 * @method void setMetadata(array $metadata)
 * @method ?array getMetadata()
 * @method void setDocmdpLevel(int $docmdpLevel)
 * @method int getDocmdpLevel()
 * @method void setSigningOrder(int $signingOrder)
 * @method int getSigningOrder()
 * @method void setStatus(int $status)
 * @method int getStatus()
 * @method void setParticipantRole(string $participantRole)
 * @method string getParticipantRole()
 * @method void setRejectedAt(?\DateTime $rejectedAt)
 * @method ?\DateTime getRejectedAt()
 * @method void setRejectionComment(?string $rejectionComment)
 * @method ?string getRejectionComment()
 * @method void setRejectionCommentPrivate(bool $rejectionCommentPrivate)
 * @method bool getRejectionCommentPrivate()
 */
class SignRequest extends Entity {
	public const string PENDING_SIGNATURE_PUBLICATION = 'pending_signature_publication';
	public const string PENDING_SIGNATURE_EVENTS = 'pending_signature_events';
	public const string PREPARED_SIGNATURE_WRITE = 'prepared_signature_write';

	protected ?int $fileId = null;
	protected string $uuid = '';
	protected string $displayName = '';
	protected ?string $description = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $signed = null;
	protected ?string $signedHash = null;
	protected ?array $metadata = null;
	protected int $docmdpLevel = 0;
	protected int $signingOrder = 1;
	protected int $status = 0;
	protected string $participantRole = 'signer';
	protected ?\DateTime $rejectedAt = null;
	protected ?string $rejectionComment = null;
	protected bool $rejectionCommentPrivate = false;

	public function __construct() {
		$this->addType('id', Types::INTEGER);
		$this->addType('fileId', Types::INTEGER);
		$this->addType('uuid', Types::STRING);
		$this->addType('displayName', Types::STRING);
		$this->addType('description', Types::STRING);
		$this->addType('createdAt', Types::DATETIME);
		$this->addType('signed', Types::DATETIME);
		$this->addType('signedHash', Types::STRING);
		$this->addType('metadata', Types::JSON);
		$this->addType('docmdpLevel', Types::SMALLINT);
		$this->addType('signingOrder', Types::INTEGER);
		$this->addType('status', Types::SMALLINT);
		$this->addType('participantRole', Types::STRING);
		$this->addType('rejectedAt', Types::DATETIME);
		$this->addType('rejectionComment', Types::STRING);
		$this->addType('rejectionCommentPrivate', Types::BOOLEAN);
	}

	public function getParticipantRoleEnum(): ParticipantRole {
		return ParticipantRole::fromNullable($this->participantRole);
	}

	public function setParticipantRoleEnum(ParticipantRole $role): void {
		$this->setParticipantRole($role->value);
	}

	public function isObserver(): bool {
		return $this->getParticipantRoleEnum() === ParticipantRole::OBSERVER;
	}

	/**
	 * Prepared writes always block. A publication receipt can also survive a
	 * crash after the document row was saved: matching durable identities
	 * prove publication, even if event delivery has not yet been recorded.
	 */
	public function hasPendingSignaturePublication(?File $file = null): bool {
		$metadata = $this->getMetadata() ?? [];
		if (array_key_exists(self::PREPARED_SIGNATURE_WRITE, $metadata)) {
			return true;
		}
		if (!array_key_exists(self::PENDING_SIGNATURE_PUBLICATION, $metadata)) {
			return false;
		}
		$receipt = $metadata[self::PENDING_SIGNATURE_PUBLICATION];
		return !($file !== null
			&& $this->getFileId() === $file->getId()
			&& is_array($receipt)
			&& is_int($receipt['node_id'] ?? null)
			&& $receipt['node_id'] > 0
			&& (($receipt['previous_hash'] ?? null) === null || is_string($receipt['previous_hash']))
			&& is_bool($receipt['signed_without_password'] ?? null)
			&& is_bool($receipt['signed_event_dispatched'] ?? false)
			&& is_bool($receipt['webhook_dispatched'] ?? false)
			&& $this->getSigned() !== null
			&& $this->getSignedHash()
			&& $file->getSignedNodeId() === $receipt['node_id']
			&& $file->getSignedHash() === $this->getSignedHash());
	}

	/** Move an already published receipt to the independent event state. */
	public function markSignaturePublished(): void {
		$metadata = $this->getMetadata() ?? [];
		if (array_key_exists(self::PENDING_SIGNATURE_PUBLICATION, $metadata)) {
			$metadata[self::PENDING_SIGNATURE_EVENTS] = $metadata[self::PENDING_SIGNATURE_PUBLICATION];
			unset($metadata[self::PENDING_SIGNATURE_PUBLICATION]);
			$this->setMetadata($metadata);
		}
	}

	public function hasCompletedSigning(): bool {
		return $this->getStatusEnum() === SignRequestStatus::SIGNED
			|| $this->signed !== null
			|| $this->signedHash !== null;
	}

	public function getStatusEnum(): SignRequestStatus {
		return SignRequestStatus::from($this->status);
	}

	public function setStatusEnum(SignRequestStatus $status): void {
		$this->setStatus($status->value);
	}
}
