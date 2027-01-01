<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Db;

use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Schema\ColumnType;

/**
 * @method void setSignRequestId(int $signRequestId)
 * @method int getSignRequestId()
 * @method void setAttempts(int $attempts)
 * @method int getAttempts()
 * @method void setMandatory(int $mandatory)
 * @method int getMandatory()
 * @method void setIdentifierKey(string $identifierKey)
 * @method string getIdentifierKey()
 * @method void setIdentifierValue(string $identifierValue)
 * @method void setCode(?string $code)
 * @method ?string getCode()
 * @method ?\DateTime getIdentifiedAtDate()
 * @method ?\DateTime getLastAttemptDate()
 * @method void setCodeAttemptAt(?\DateTime $codeAttemptAt)
 * @method ?\DateTime getCodeAttemptAt()
 * @method void setMetadata(array $metadata)
 * @method array getMetadata()
 */
class IdentifyMethod extends Entity {
	public int $signRequestId = 0;
	public int $mandatory = 0;
	public string $identifierKey = '';
	public string $identifierValue = '';
	public int $attempts = 0;
	public ?string $code = null;
	public ?\DateTime $identifiedAtDate = null;
	public ?\DateTime $lastAttemptDate = null;
	protected ?\DateTime $codeAttemptAt = null;
	protected ?array $metadata = null;

	public function __construct() {
		$this->addType('signRequestId', ColumnType::Integer);
		$this->addType('mandatory', ColumnType::Integer);
		$this->addType('code', ColumnType::String);
		$this->addType('identifierKey', ColumnType::String);
		$this->addType('identifierValue', ColumnType::String);
		$this->addType('attempts', ColumnType::Integer);
		$this->addType('identifiedAtDate', ColumnType::Datetime);
		$this->addType('lastAttemptDate', ColumnType::Datetime);
		$this->addType('codeAttemptAt', ColumnType::Datetime);
		$this->addType('metadata', ColumnType::Json);
	}

	public function setIdentifiedAtDate(null|string|\DateTime $identifiedAtDate): void {
		if ($identifiedAtDate) {
			if (!$identifiedAtDate instanceof \DateTime) {
				$this->identifiedAtDate = new \DateTime($identifiedAtDate, new \DateTimeZone('UTC'));
			} else {
				$this->identifiedAtDate = $identifiedAtDate;
			}
		} else {
			$this->identifiedAtDate = null;
		}
		$this->markFieldUpdated('identifiedAtDate');
	}

	public function isDeletedAccount(): bool {
		$metadata = $this->getMetadata();
		return isset($metadata['deleted_account']);
	}

	public function getIdentifierValue(): string {
		$metadata = $this->getMetadata();
		if (isset($metadata['deleted_account'])) {
			return $metadata['deleted_account']['email'] ?? $metadata['deleted_account']['account'];
		}
		return $this->identifierValue;
	}

	public function setLastAttemptDate(null|string|\DateTime $lastAttemptDate): void {
		if ($lastAttemptDate) {
			if (!$lastAttemptDate instanceof \DateTime) {
				$this->lastAttemptDate = new \DateTime($lastAttemptDate, new \DateTimeZone('UTC'));
			} else {
				$this->lastAttemptDate = $lastAttemptDate;
			}
		} else {
			$this->lastAttemptDate = null;
		}
		$this->markFieldUpdated('lastAttemptDate');
	}

	public function getUniqueIdentifier(): string {
		return $this->getIdentifierKey() . ':' . $this->getIdentifierValue();
	}

	public function getRequirement(): string {
		$metadata = $this->getMetadata();
		if (is_array($metadata) && isset($metadata['requirement']) && is_string($metadata['requirement'])) {
			$requirement = IdentifyMethodRequirement::tryFrom($metadata['requirement']);
			if ($requirement !== null) {
				return $requirement->value;
			}
		}

		return $this->mandatory === 1
			? IdentifyMethodRequirement::REQUIRED->value
			: IdentifyMethodRequirement::OPTIONAL->value;
	}

	public function setRequirement(string $requirement): void {
		$normalized = IdentifyMethodRequirement::tryFrom($requirement) ?? IdentifyMethodRequirement::OPTIONAL;
		$metadata = $this->getMetadata() ?? [];
		$metadata['requirement'] = $normalized->value;
		$this->setMetadata($metadata);
		$this->setMandatory($normalized === IdentifyMethodRequirement::REQUIRED ? 1 : 0);
	}
}
