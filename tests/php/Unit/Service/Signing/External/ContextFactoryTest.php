<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\ContextFactory;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureProfile;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use PHPUnit\Framework\TestCase;

final class ContextFactoryTest extends TestCase {
	public function testSignsWithTheBasicPdfProfileOfTheNativeFlow(): void {
		$context = ContextFactory::create('%PDF-1.4', 'Signer', new SigningCertificateDto('synthetic-certificate', ['synthetic-issuer', 'synthetic-root']));

		self::assertSame('%PDF-1.4', $context->pdf->content);
		self::assertSame('synthetic-certificate', $context->certificate->certificatePem);
		self::assertSame(['synthetic-issuer', 'synthetic-root'], $context->certificate->chainPem);
		self::assertSame(SignatureProfile::PdfBasic, $context->options->signatureProfile);
		self::assertSame('Signer', $context->options->metadata?->actor?->name);
		self::assertFalse($context->options->useDefaultAppearance);
	}

	public function testABlankSignerNameLeavesTheSignerOutOfTheMetadataLikeTheNativeFlow(): void {
		$context = ContextFactory::create('%PDF-1.4', '  ', new SigningCertificateDto('synthetic-certificate'));

		self::assertNull($context->options->metadata?->actor);
	}

	public function testALongSignerNameIsShortened(): void {
		$context = ContextFactory::create('%PDF-1.4', str_repeat('é', 200), new SigningCertificateDto('synthetic-certificate'));

		self::assertSame(str_repeat('é', 128), $context->options->metadata?->actor?->name);
	}
}
