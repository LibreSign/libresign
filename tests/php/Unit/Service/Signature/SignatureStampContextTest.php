<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signature;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Signature\SignatureStampContext;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCP\IDateTimeZone;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class SignatureStampContextTest extends TestCase {
	public function testTheStampDescribesTheSignerTheCertificateAndTheDocument(): void {
		$context = $this->context('', ['remote-address' => '192.0.2.10', 'user-agent' => 'Browser']);

		self::assertSame('document-uuid', $context['DocumentUUID']);
		self::assertSame('Issuer', $context['IssuerCommonName']);
		self::assertSame('Signer', $context['SignerCommonName']);
		self::assertSame('invited@example.org', $context['SignerEmail']);
		self::assertSame('192.0.2.10', $context['SignerIP']);
		self::assertSame('Browser', $context['SignerUserAgent']);
		self::assertSame('UTC', $context['LocalSignerTimezone']);
		self::assertSame('https://cloud.example.org/validation', $context['ValidationURL']);
		self::assertSame([['w' => 595, 'h' => 842]], $context['PageDimensions']);
	}

	public function testDataThatWasNotCollectedIsLeftOut(): void {
		$context = $this->context('', []);

		self::assertArrayNotHasKey('SignerIP', $context);
		self::assertArrayNotHasKey('SignerUserAgent', $context);
	}

	public function testTheValidationSiteOfTheFooterIsUsed(): void {
		self::assertSame('https://validator.example.org/document-uuid', $this->context('https://validator.example.org/', [])['ValidationURL']);
	}

	/**
	 * @param array<string, string> $signerMetadata
	 * @return array<string, mixed>
	 */
	private function context(string $validationSite, array $signerMetadata): array {
		$policies = $this->createMock(PolicyService::class);
		$policies->method('resolve')->willReturn((new ResolvedPolicy())->setEffectiveValue(FooterPolicyValue::encode(['validationSite' => $validationSite])));
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example.org/validation');
		$timeZone = $this->createMock(IDateTimeZone::class);
		$timeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));
		$identifier = new IdentifyMethod();
		$identifier->setIdentifierValue('invited@example.org');
		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getName')->willReturn('email');
		$identifyMethod->method('getEntity')->willReturn($identifier);
		$identifyMethods = $this->createMock(IdentifyMethodService::class);
		$identifyMethods->method('getIdentifiedMethod')->willReturn($identifyMethod);
		$file = new File();
		$file->setUuid('document-uuid');
		$file->setMetadata(['d' => [['w' => 595, 'h' => 842]]]);
		$signRequest = new SignRequest();
		$signRequest->setId(171);
		$signRequest->setMetadata($signerMetadata);

		return (new SignatureStampContext(
			new SignerIdentity(new SubjectAlternativeNameService($this->createMock(IUserManager::class)), $identifyMethods, $this->createMock(AccountResolver::class)),
			$timeZone,
			$urlGenerator,
			new FooterPolicyResolver($this->createMock(FileMapper::class), $policies),
		))->create($file, $signRequest, null, ['issuer' => ['CN' => 'Issuer'], 'subject' => ['CN' => 'Signer']]);
	}
}
