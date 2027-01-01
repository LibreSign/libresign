<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\CertificateType;
use OCA\Libresign\Enum\CRLStatus;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Schema\ColumnType;

/**
 * @method void setId(int $id)
 * @method int getId()
 * @method void setSerialNumber(string $serialNumber)
 * @method string getSerialNumber()
 * @method void setOwner(string $owner)
 * @method string getOwner()
 * @method void setReasonCode(?int $reasonCode)
 * @method ?int getReasonCode()
 * @method void setRevokedBy(?string $revokedBy)
 * @method ?string getRevokedBy()
 * @method void setRevokedAt(?\DateTime $revokedAt)
 * @method ?\DateTime getRevokedAt()
 * @method void setInvalidityDate(?\DateTime $invalidityDate)
 * @method ?\DateTime getInvalidityDate()
 * @method void setCrlNumber(?int $crlNumber)
 * @method ?int getCrlNumber()
 * @method void setIssuedAt(\DateTime $issuedAt)
 * @method \DateTime getIssuedAt()
 * @method void setValidTo(?\DateTime $validTo)
 * @method ?\DateTime getValidTo()
 * @method void setComment(?string $comment)
 * @method ?string getComment()
 * @method void setEngine(string $engine)
 * @method string getEngine()
 * @method void setInstanceId(?string $instanceId)
 * @method ?string getInstanceId()
 * @method void setGeneration(?int $generation)
 * @method ?int getGeneration()
 * @method void setIssuer(?string $issuer)
 * @method ?string getIssuer()
 * @method void setSubject(?string $subject)
 * @method ?string getSubject()
 */
class Crl extends Entity {
	protected string $serialNumber = '';
	protected string $owner = '';
	protected string $status = 'issued';
	protected ?int $reasonCode = null;
	protected ?string $revokedBy = null;
	protected ?\DateTime $revokedAt = null;
	protected ?\DateTime $invalidityDate = null;
	protected ?int $crlNumber = null;
	protected ?\DateTime $issuedAt = null;
	protected ?\DateTime $validTo = null;
	protected ?string $comment = null;
	protected string $engine = '';
	protected ?string $instanceId = null;
	protected ?int $generation = null;
	protected ?string $issuer = null;
	protected ?string $subject = null;
	protected string $certificateType = 'leaf';

	public function __construct() {
		$this->addType('id', ColumnType::Bigint);
		$this->addType('serialNumber', ColumnType::String);
		$this->addType('status', ColumnType::String);
		$this->addType('reasonCode', ColumnType::Smallint);
		$this->addType('crlNumber', ColumnType::Bigint);
		$this->addType('revokedAt', ColumnType::Datetime);
		$this->addType('invalidityDate', ColumnType::Datetime);
		$this->addType('issuedAt', ColumnType::Datetime);
		$this->addType('validTo', ColumnType::Datetime);
		$this->addType('comment', ColumnType::String);
		$this->addType('engine', ColumnType::String);
		$this->addType('instanceId', ColumnType::String);
		$this->addType('generation', ColumnType::Bigint);
		$this->addType('issuer', ColumnType::Text);
		$this->addType('subject', ColumnType::Text);
		$this->addType('certificateType', ColumnType::String);
	}

	public function getStatus(): string {
		return $this->status;
	}

	public function setStatus(CRLStatus|string $status): void {
		$value = $status instanceof CRLStatus ? $status->value : $status;
		$this->setter('status', [$value]);
	}

	public function getCertificateTypeEnum(): CertificateType {
		return CertificateType::from($this->certificateType);
	}

	public function getCertificateType(): string {
		return $this->certificateType;
	}

	public function setCertificateType(CertificateType|string $type): void {
		$value = $type instanceof CertificateType ? $type->value : $type;
		$this->setter('certificateType', [$value]);
	}

	public function getIssuer(): ?string {
		return $this->issuer;
	}

	public function getIssuerData(): ?array {
		if ($this->issuer === null) {
			return null;
		}
		$decoded = json_decode($this->issuer, true);
		return is_array($decoded) ? $decoded : null;
	}

	public function setIssuer(?string $issuer): void {
		$this->setter('issuer', [$issuer]);
	}

	public function setIssuerFromArray(?array $issuer): void {
		if ($issuer === null) {
			$this->setter('issuer', [null]);
			return;
		}
		$this->setter('issuer', [json_encode($issuer)]);
	}

	public function getSubject(): ?string {
		return $this->subject;
	}

	public function getSubjectData(): ?array {
		if ($this->subject === null) {
			return null;
		}
		$decoded = json_decode($this->subject, true);
		return is_array($decoded) ? $decoded : null;
	}

	public function setSubject(?string $subject): void {
		$this->setter('subject', [$subject]);
	}

	public function setSubjectFromArray(?array $subject): void {
		if ($subject === null) {
			$this->setter('subject', [null]);
			return;
		}
		$this->setter('subject', [json_encode($subject)]);
	}

	public function isRevoked(): bool {
		return CRLStatus::from($this->status) === CRLStatus::REVOKED;
	}

	public function isExpired(): bool {
		if (!$this->validTo instanceof \DateTime) {
			return false;
		}
		return $this->validTo < new \DateTime();
	}

	public function isValid(): bool {
		return !$this->isRevoked() && !$this->isExpired();
	}
}
