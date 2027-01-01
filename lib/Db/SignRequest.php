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
use OCP\DB\Schema\ColumnType;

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
		$this->addType('id', ColumnType::Integer);
		$this->addType('fileId', ColumnType::Integer);
		$this->addType('uuid', ColumnType::String);
		$this->addType('displayName', ColumnType::String);
		$this->addType('description', ColumnType::String);
		$this->addType('createdAt', ColumnType::Datetime);
		$this->addType('signed', ColumnType::Datetime);
		$this->addType('signedHash', ColumnType::String);
		$this->addType('metadata', ColumnType::Json);
		$this->addType('docmdpLevel', ColumnType::Smallint);
		$this->addType('signingOrder', ColumnType::Integer);
		$this->addType('status', ColumnType::Smallint);
		$this->addType('participantRole', ColumnType::String);
		$this->addType('rejectedAt', ColumnType::Datetime);
		$this->addType('rejectionComment', ColumnType::String);
		$this->addType('rejectionCommentPrivate', ColumnType::Boolean);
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

	public function hasCompletedSigning(): bool {
		return $this->getStatusEnum() === SignRequestStatus::SIGNED
			|| $this->signed instanceof \DateTime
			|| $this->signedHash !== null;
	}

	public function getStatusEnum(): SignRequestStatus {
		return SignRequestStatus::from($this->status);
	}

	public function setStatusEnum(SignRequestStatus $status): void {
		$this->setStatus($status->value);
	}
}
