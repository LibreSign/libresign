<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine;

interface IPkcs12SignEngineHandler extends ISignEngineHandler {
	public function setCertificate(string $certificate): self;
	public function getCertificate(): string;
	public function readCertificate(): array;
	public function setPassword(string $password): self;
	public function getPassword(): string;
	public function setLeafExpiryOverrideInDays(?int $days): self;

	/**
	 * @param array{host: string, uid: string, name: string} $user
	 */
	public function generateCertificate(array $user, string $signPassword, string $friendlyName): string;
	public function getPfxOfCurrentSigner(string $uid): string;
}
