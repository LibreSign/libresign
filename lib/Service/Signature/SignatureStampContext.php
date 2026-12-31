<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCP\IDateTimeZone;
use OCP\IURLGenerator;
use OCP\IUser;

final class SignatureStampContext {
	public function __construct(
		private SignerIdentity $signerIdentity,
		private IDateTimeZone $dateTimeZone,
		private IURLGenerator $urlGenerator,
		private FooterPolicyResolver $footerPolicies,
	) {
	}

	/**
	 * @param array<array-key, mixed> $certificateData
	 * @return array<string, mixed>
	 */
	public function create(?File $file, SignRequest $signRequest, ?IUser $user, array $certificateData): array {
		$context = [
			'DocumentUUID' => $file?->getUuid() ?? '',
			'IssuerCommonName' => SignerIdentity::displayValue($certificateData['issuer']['CN'] ?? ''),
			'SignerCommonName' => $this->signerIdentity->commonName($certificateData),
			'LocalSignerTimezone' => $this->dateTimeZone->getTimeZone()->getName(),
			'ValidationURL' => $file instanceof \OCA\Libresign\Db\File ? $this->validationUrl($file) : '',
			'LocalSignerSignatureDateTime' => (new \DateTime('now', new \DateTimeZone('UTC')))
				->format(\DateTimeInterface::ATOM),
		];
		$email = $this->signerIdentity->email($certificateData, $user, $signRequest);
		if ($email !== null || $user instanceof \OCP\IUser) {
			$context['SignerEmail'] = $email;
		}
		$signerMetadata = $signRequest->getMetadata() ?? [];
		if (isset($signerMetadata['remote-address'])) {
			$context['SignerIP'] = $signerMetadata['remote-address'];
		}
		if (isset($signerMetadata['user-agent'])) {
			$context['SignerUserAgent'] = $signerMetadata['user-agent'];
		}
		$pageDimensions = $file?->getMetadata()['d'] ?? [];
		if (!empty($pageDimensions)) {
			$context['PageDimensions'] = $pageDimensions;
		}
		return $context;
	}

	private function validationUrl(File $file): string {
		$uuid = $file->getUuid();
		if (empty($uuid)) {
			return '';
		}
		$validationSite = trim(FooterPolicyValue::normalize($this->footerPolicies->valueFor($file))['validationSite']);
		if ($validationSite !== '') {
			return rtrim($validationSite, '/') . '/' . $uuid;
		}

		return $this->urlGenerator->linkToRouteAbsolute('libresign.page.validationFileWithShortUrl', [
			'uuid' => $uuid,
		]);
	}
}
