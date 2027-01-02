<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Enum;

/** Identification document events that notify someone, besides rejection. */
enum IdDocEvent: string {
	case Submitted = 'id_doc_submitted';
	case Approved = 'id_doc_approved';

	public function notificationSubject(): string {
		return match ($this) {
			self::Submitted => 'identification_document_submitted',
			self::Approved => 'identification_document_approved',
		};
	}

	/** Activity setting that lets people turn this notice off. */
	public function activityType(): string {
		return 'libresign_' . $this->value;
	}

	/** Stable per document, so a repeated event is not delivered twice. */
	public function sourceEventId(int $idDocId): string {
		return str_replace('_', '-', $this->value) . ':' . $idDocId;
	}
}
