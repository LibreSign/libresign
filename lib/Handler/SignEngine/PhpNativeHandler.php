<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine;

use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureHashAlgorithm\SignatureHashAlgorithmPolicy;
use OCA\Libresign\Service\Signature\TimestampOptionsFactory;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificateCredentialsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificationLevel;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignPdfRequestDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfSigningService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslCertificateValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSigningEngine;
use OCP\Files\File;

class PhpNativeHandler extends Pkcs12Handler {
	public function __construct(
		private CertificationLevelResolver $certificationLevels,
		private VisibleSignatureAppearance $appearance,
		private TimestampOptionsFactory $timestampOptions,
		private PolicyService $policyService,
		protected CertificateEngineFactory $certificateEngineFactory,
	) {
	}

	#[\Override]
	public function sign(): File {
		$this->beforeSign();
		$signedContent = $this->getSignedContent();
		$this->getInputFile()->putContent($signedContent);
		return $this->getInputFile();
	}

	#[\Override]
	public function getSignedContent(): string {
		$pdfContent = $this->getInputFile()->getContent();
		$certificate = CertificateCredentialsDto::fromContent(
			$this->getCertificate(),
			$this->getPassword(),
		);
		$service = new PdfSigningService(
			new OpenSslCertificateValidator(),
			new NativePdfSigningEngine(),
		);

		$visibleElements = $this->getVisibleElements();
		$metadata = $this->buildMetadata();
		$timestamp = $this->timestampOptions->create();
		$hashAlgorithm = $this->resolveHashAlgorithm();
		$certificationLevel = $this->resolveCertificationLevel($pdfContent);

		if ($visibleElements === []) {
			return $service->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdfContent),
				$certificate,
				new SigningOptionsDto(
					metadata: $metadata,
					timestamp: $timestamp,
					certificationLevel: $certificationLevel,
					useDefaultAppearance: false,
					hashAlgorithm: $hashAlgorithm,
				),
			));
		}

		$applyOnce = $certificationLevel;
		$fallbackCommonName = $this->readCertificate()['subject']['CN'] ?? null;
		foreach ($visibleElements as $element) {
			$appearance = $this->appearance->create(
				$element->getFileElement(),
				$this->getSignatureParams(),
				$element->getTempFile(),
				is_string($fallbackCommonName) ? $fallbackCommonName : null,
			);
			$pdfContent = $service->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdfContent),
				$certificate,
				new SigningOptionsDto(
					metadata: $metadata,
					appearance: $appearance,
					timestamp: $timestamp,
					// DocMDP only applies once (the first signature certifies)
					certificationLevel: $applyOnce,
					hashAlgorithm: $hashAlgorithm,
				),
			));
			$applyOnce = null;
		}

		return $pdfContent;
	}

	#[\Override]
	public function readCertificate(): array {
		$normalizedCertificate = null;
		$result = $this->certificateEngineFactory
			->getEngine()
			->readCertificate(
				$this->getCertificate(),
				$this->getPassword(),
				$normalizedCertificate,
			);

		if ($normalizedCertificate !== null) {
			$this->setCertificate($normalizedCertificate);
		}
		return $result;
	}

	private function buildMetadata(): SignatureMetadataDto {
		$params = $this->getSignatureParams();
		$name = !empty($params['SignerCommonName']) ? (string)$params['SignerCommonName'] : null;
		$email = !empty($params['SignerEmail']) ? (string)$params['SignerEmail'] : null;

		return new SignatureMetadataDto(
			actor: ($name !== null || $email !== null)
				? new SignatureActorDto(
					name: $this->escapePdfString($name),
					contactInfo: $this->escapePdfString($email),
				)
				: null,
		);
	}

	/**
	 * The library writes the text between parentheses without escaping it, and
	 * whoever issued the certificate chose this text: a parenthesis would close
	 * the string and what comes after it would become part of the signature.
	 */
	private function escapePdfString(?string $text): ?string {
		if ($text === null) {
			return null;
		}
		return preg_replace_callback(
			'~[\x00-\x1F\x7F\\\\()/<>\[\]{}%]~',
			static fn (array $match): string => sprintf('\\%03o', ord($match[0])),
			$text,
		);
	}

	/** Of the algorithms the policy offers, only RIPEMD160 is unknown to the library: SHA-256 takes its place. */
	private function resolveHashAlgorithm(): HashAlgorithm {
		$algorithm = (string)$this->policyService->resolve(SignatureHashAlgorithmPolicy::KEY)->getEffectiveValue();

		return HashAlgorithm::tryFrom(strtolower($algorithm)) ?? HashAlgorithm::Sha256;
	}

	private function resolveCertificationLevel(string $pdfContent): ?CertificationLevel {
		return $this->certificationLevels->resolve($this->getDocMdpLevel(), $pdfContent);
	}
}
