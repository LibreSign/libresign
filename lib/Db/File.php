<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Enum\SignatureFlow;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Schema\ColumnType;

/**
 * @method void setId(int $id)
 * @method int getId()
 * @method void setNodeId(?int $nodeId)
 * @method ?int getNodeId()
 * @method void setSignedNodeId(?int $nodeId)
 * @method ?int getSignedNodeId()
 * @method void setSignedHash(?string $hash)
 * @method ?string getSignedHash()
 * @method void setUserId(?string $userId)
 * @method string getUserId()
 * @method void setUuid(string $uuid)
 * @method string getUuid()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getCreatedAt()
 * @method void setName(string $name)
 * @method non-falsy-string getName()
 * @method void setStatus(int $status)
 * @method int getStatus()
 * @method void setMetadata(array $metadata)
 * @method ?array getMetadata()
 * @method void setModificationStatus(int $modificationStatus)
 * @method int getModificationStatus()
 * @method void setSignatureFlow(int $signatureFlow)
 * @method int getSignatureFlow()
 * @method void setDocmdpLevel(int $docmdpLevel)
 * @method int getDocmdpLevel()
 * @method void setNodeType(string $nodeType)
 * @method 'file'|'envelope' getNodeType()
 * @method void setParentFileId(?int $parentFileId)
 * @method ?int getParentFileId()
 */
class File extends Entity {
	protected ?int $nodeId = null;
	protected string $uuid = '';
	protected ?\DateTime $createdAt = null;
	protected string $name = '';
	protected ?int $status = null;
	protected ?string $userId = null;
	protected ?int $signedNodeId = null;
	protected ?string $signedHash = null;
	protected ?array $metadata = null;
	protected int $modificationStatus = 0;
	protected int $signatureFlow = SignatureFlow::NUMERIC_NONE;
	protected int $docmdpLevel = 0;
	protected string $nodeType = 'file';
	protected ?int $parentFileId = null;

	public const int MODIFICATION_UNCHECKED = 0;
	public const int MODIFICATION_UNMODIFIED = 1;
	public const int MODIFICATION_ALLOWED = 2;
	public const int MODIFICATION_VIOLATION = 3;

	public function __construct() {
		$this->addType('id', ColumnType::Integer);
		$this->addType('nodeId', ColumnType::Integer);
		$this->addType('signedNodeId', ColumnType::Integer);
		$this->addType('signedHash', ColumnType::String);
		$this->addType('userId', ColumnType::String);
		$this->addType('uuid', ColumnType::String);
		$this->addType('createdAt', ColumnType::Datetime);
		$this->addType('name', ColumnType::String);
		$this->addType('status', ColumnType::Integer);
		$this->addType('metadata', ColumnType::Json);
		$this->addType('modificationStatus', ColumnType::Smallint);
		$this->addType('signatureFlow', ColumnType::Smallint);
		$this->addType('docmdpLevel', ColumnType::Smallint);
		$this->addType('nodeType', ColumnType::String);
		$this->addType('parentFileId', ColumnType::Integer);
	}

	public function isDeletedAccount(): bool {
		$metadata = $this->getMetadata();
		return isset($metadata['deleted_account']);
	}

	public function getUserId(): string {
		$metadata = $this->getMetadata();
		return $metadata['deleted_account']['account'] ?? $this->userId ?? '';
	}

	public function getStatusEnum(): FileStatus {
		return FileStatus::from($this->getStatus());
	}

	public function getStatus(): int {
		return $this->status ?? FileStatus::DRAFT->value;
	}

	public function setStatus(int $status): void {
		if (FileStatus::tryFrom($status) === null) {
			throw new \InvalidArgumentException(sprintf('Invalid file status code: %d', $status));
		}

		$this->status = $status;
		$this->markFieldUpdated('status');
	}

	public function setStatusEnum(FileStatus $status): void {
		$this->setStatus($status->value);
	}

	public function getSignatureFlowEnum(): \OCA\Libresign\Enum\SignatureFlow {
		return \OCA\Libresign\Enum\SignatureFlow::fromNumeric($this->signatureFlow);
	}

	public function setSignatureFlowEnum(\OCA\Libresign\Enum\SignatureFlow $flow): void {
		$this->setSignatureFlow($flow->toNumeric());
	}

	public function getDocmdpLevelEnum(): \OCA\Libresign\Enum\DocMdpLevel {
		return \OCA\Libresign\Enum\DocMdpLevel::tryFrom($this->docmdpLevel) ?? \OCA\Libresign\Enum\DocMdpLevel::NOT_CERTIFIED;
	}

	public function setDocmdpLevelEnum(\OCA\Libresign\Enum\DocMdpLevel $level): void {
		$this->setDocmdpLevel($level->value);
	}

	public function getNodeTypeEnum(): NodeType {
		return NodeType::from($this->nodeType);
	}

	public function setNodeTypeEnum(NodeType $nodeType): void {
		$this->setNodeType($nodeType->value);
	}

	public function isEnvelope(): bool {
		return $this->getNodeTypeEnum()->isEnvelope();
	}

	public function hasParent(): bool {
		return $this->parentFileId !== null;
	}
}
