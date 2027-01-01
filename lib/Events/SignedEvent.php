<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Events;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCP\EventDispatcher\Event;
use OCP\Files\File;
use OCP\IUser;

class SignedEvent extends Event {
	public const string FILE_SIGNED = 'libresign_file_signed';
	public function __construct(
		private SignRequest $signRequest,
		private FileEntity $libreSignFile,
		private IIdentifyMethod $identifyMethod,
		private IUser $user,
		private File $signedFile,
		private bool $signedWithoutPassword = false,
		private ?string $certificateSerialNumber = null,
	) {
	}

	public function getDeliveryEventId(): string {
		// Idempotent for a repeat of the same completed signature.
		return 'signed:' . $this->signRequest->getUuid() . ':' . ($this->signRequest->getSignedHash() ?? '');
	}

	public function getLibreSignFile(): FileEntity {
		return $this->libreSignFile;
	}

	public function getSignRequest(): SignRequest {
		return $this->signRequest;
	}

	public function getIdentifyMethod(): IIdentifyMethod {
		return $this->identifyMethod;
	}

	public function getUser(): IUser {
		return $this->user;
	}

	public function getSignedFile(): File {
		return $this->signedFile;
	}

	public function wasSignedWithoutPassword(): bool {
		return $this->signedWithoutPassword;
	}

	public function getCertificateSerialNumber(): ?string {
		return $this->certificateSerialNumber;
	}
}
