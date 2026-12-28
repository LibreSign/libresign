<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\DataObjects\VisibleElementAssoc;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningStampTextUnsupportedException;
use OCA\Libresign\Exception\ExternalSigningStampUnusableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\DocMdp\ConfigService;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Signature\SignatureStampContext;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\Signing\External\AuthorizedRequest;
use OCA\Libresign\Service\Signing\External\ContextFactory;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Vendor\SignerPHP\PdfCore\SignatureObject;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificationLevel;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureProfile;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCP\IDateTimeZone;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContextFactoryTest extends TestCase {
	private const string UNREADABLE_CERTIFICATE = 'synthetic-certificate';

	private string $renderedStamp = '';
	private ?\Exception $stampFailure = null;

	public function testSignsWithTheBasicPdfProfileOfTheNativeFlow(): void {
		$certificate = new SigningCertificateDto(self::UNREADABLE_CERTIFICATE, ['synthetic-issuer', 'synthetic-root']);

		$context = $this->contextFor($certificate);

		self::assertSame('%PDF-1.4', $context->pdf->content);
		self::assertSame(self::UNREADABLE_CERTIFICATE, $context->certificate->certificatePem);
		self::assertSame(['synthetic-issuer', 'synthetic-root'], $context->certificate->chainPem);
		self::assertSame(SignatureProfile::PdfBasic, $context->options->signatureProfile);
		self::assertFalse($context->options->useDefaultAppearance);
	}

	public function testTheSignerIsNamedAfterTheCertificateLikeTheNativeFlow(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('Name In The Certificate')), 'Name In The Request');

		self::assertSame('Name In The Certificate', $context->options->metadata?->actor?->name);
	}

	public function testTheNameInTheRequestIsUsedWhenTheCertificateHasNone(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf(null)), 'Name In The Request');

		self::assertSame('Name In The Request', $context->options->metadata?->actor?->name);
	}

	public function testABlankSignerNameLeavesTheSignerOutOfTheMetadataLikeTheNativeFlow(): void {
		$context = $this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), '  ');

		self::assertNull($context->options->metadata?->actor);
	}

	public function testALongSignerNameIsShortened(): void {
		$context = $this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), str_repeat('é', 200));

		self::assertSame(str_repeat('é', 128), $context->options->metadata?->actor?->name);
	}

	public function testTheNameCannotBreakTheSignatureDictionary(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('ACME ) /Key (\\ Ltd')));

		self::assertSame('ACME \\051 \\057Key \\050\\134 Ltd', $context->options->metadata?->actor?->name);
	}

	public function testANameThatStartsWithASlashIsWrittenAsText(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('/Admin')));

		$signature = (string)(new SignatureObject(1))->withName($context->options->metadata?->actor?->name);

		self::assertStringContainsString('/Name(\\057Admin)', $signature);
	}

	public function testALongNameIsShortenedBeforeItIsEscaped(): void {
		$context = $this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), str_repeat('(', 200));

		self::assertSame(str_repeat('\\050', 128), $context->options->metadata?->actor?->name);
	}

	/** @return array<string, array{?string, ?string, string, ?string}> */
	public static function signerEmails(): array {
		return [
			'the certificate comes first' => ['certificate@example.org', 'account@example.org', 'email', 'certificate@example.org'],
			'then the account of the signer' => [null, 'account@example.org', 'account', 'account@example.org'],
			'then the invited address' => [null, null, 'email', 'invited@example.org'],
			'the invited address wins over an unrelated account' => [null, 'account@example.org', 'email', 'invited@example.org'],
			'an unrelated account is not the signer invited by phone' => [null, 'account@example.org', 'sms', null],
			'an identity that is not an email address is left out' => [null, null, 'account', null],
		];
	}

	#[DataProvider('signerEmails')]
	public function testTheSignerEmailBelongsToTheSigner(?string $certificateEmail, ?string $accountEmail, string $identifyMethod, ?string $expected): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('Signer', $certificateEmail)), 'Signer', $accountEmail, $identifyMethod);

		self::assertSame($expected, $context->options->metadata?->actor?->contactInfo);
	}

	/** @return array<string, array{?DocMdpLevel, DocMdpLevel, ?CertificationLevel}> */
	public static function certificationLevels(): array {
		return [
			'the level stored in the request' => [DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, DocMdpLevel::CERTIFIED_FORM_FILLING, CertificationLevel::NoChangesAllowed],
			'a request stored without certification' => [DocMdpLevel::NOT_CERTIFIED, DocMdpLevel::CERTIFIED_FORM_FILLING, null],
			'the current level when the request stores none' => [null, DocMdpLevel::CERTIFIED_FORM_FILLING, CertificationLevel::FormFillAndSignatures],
			'no certification anywhere' => [null, DocMdpLevel::NOT_CERTIFIED, null],
		];
	}

	#[DataProvider('certificationLevels')]
	public function testTheFirstSignatureCertifiesTheDocumentLikeTheNativeFlow(?DocMdpLevel $storedLevel, DocMdpLevel $currentLevel, ?CertificationLevel $expected): void {
		$context = $this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), storedLevel: $storedLevel, currentLevel: $currentLevel);

		self::assertSame($expected, $context->options->certificationLevel);
	}

	public function testALaterSignatureDoesNotCertifyTheDocument(): void {
		$context = $this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), currentLevel: DocMdpLevel::CERTIFIED_FORM_FILLING,
			pdf: '%PDF-1.4 << /Type /Sig /ByteRange [0 1 2 3] >>');

		self::assertNull($context->options->certificationLevel);
	}

	public function testASignerWithoutAVisibleSignatureGetsNoAppearance(): void {
		self::assertNull($this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE))->options->appearance);
	}

	public function testTheVisibleSignatureIsPlacedInTheFieldOfTheSigner(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('Certificate Name')), visibleElement: $this->visibleElement());

		self::assertSame([10.0, 742.0, 210.0, 822.0], $context->options->appearance?->rect);
		self::assertSame(0, $context->options->appearance?->page);
		self::assertStringContainsString('Certificate Name', $this->renderedStamp);
	}

	public function testTheStampNamesTheSignerOfTheRequestWhenTheCertificateHasNoName(): void {
		$this->contextFor(new SigningCertificateDto($this->certificateOf(null)), 'Name In The Request', visibleElement: $this->visibleElement());

		self::assertStringContainsString('Name In The Request', $this->renderedStamp);
	}

	public function testTheStampTextIsNotEscapedTwice(): void {
		$context = $this->contextFor(new SigningCertificateDto($this->certificateOf('ACME (Ltd)')), visibleElement: $this->visibleElement());

		self::assertStringContainsString('ACME (Ltd)', $this->renderedStamp);
		self::assertStringContainsString('ACME \\(Ltd\\)', (string)$context->options->appearance?->xObject?->stream);
	}

	public function testAStampTextTheFontCannotWriteIsReported(): void {
		$this->expectException(ExternalSigningStampTextUnsupportedException::class);
		$this->contextFor(new SigningCertificateDto($this->certificateOf('山田太郎')), visibleElement: $this->visibleElement());
	}

	/** @return array<string, array{\Exception}> */
	public static function stampFailures(): array {
		return [
			'program that shapes complex scripts is missing' => [new \InvalidArgumentException('A working HarfBuzz/FriBidi runtime is required.')],
			'template of the policy is not supported' => [new LibresignException('The configured signature stamp template is not supported.')],
		];
	}

	#[DataProvider('stampFailures')]
	public function testAStampThatCannotBeCreatedIsReportedWithItsReason(\Exception $failure): void {
		$this->stampFailure = $failure;
		try {
			$this->contextFor(new SigningCertificateDto(self::UNREADABLE_CERTIFICATE), visibleElement: $this->visibleElement());
			self::fail('A document must not be prepared without its stamp');
		} catch (ExternalSigningStampUnusableException $exception) {
			self::assertSame($failure, $exception->getPrevious());
		}
	}

	private function visibleElement(): VisibleElementAssoc {
		$fileElement = new FileElement();
		$fileElement->setPage(1);
		$fileElement->setLlx(10);
		$fileElement->setLly(20);
		$fileElement->setUrx(210);
		$fileElement->setUry(100);
		return new VisibleElementAssoc($fileElement);
	}

	private function contextFor(SigningCertificateDto $certificate, string $displayName = 'Signer', ?string $accountEmail = null, string $identifyMethodName = 'account',
		?DocMdpLevel $storedLevel = null, DocMdpLevel $currentLevel = DocMdpLevel::NOT_CERTIFIED, string $pdf = '%PDF-1.4', ?VisibleElementAssoc $visibleElement = null): SigningContextDto {
		$identifier = new IdentifyMethod();
		$identifier->setIdentifierValue(match ($identifyMethodName) {
			'account' => 'signer',
			'email' => 'invited@example.org',
			default => '+5521999999999',
		});
		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getName')->willReturn($identifyMethodName);
		$identifyMethod->method('getEntity')->willReturn($identifier);
		$identifyMethods = $this->createMock(IdentifyMethodService::class);
		$identifyMethods->method('getIdentifiedMethod')->with(171)->willReturn($identifyMethod);
		$accounts = $this->createMock(AccountResolver::class);
		$userSession = $this->createMock(IUserSession::class);
		if ($accountEmail !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('signer');
			$user->method('getEMailAddress')->willReturn($accountEmail);
			$userSession->method('getUser')->willReturn($user);
			$accounts->method('resolve')->with('signer', $user)->willReturn($user);
		}
		$signRequest = new SignRequest();
		$signRequest->setId(171);
		$signRequest->setDisplayName($displayName);
		$file = new File();
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		if ($storedLevel instanceof \OCA\Libresign\Enum\DocMdpLevel) {
			$file->setDocmdpLevelEnum($storedLevel);
			$file->setMetadata(['policy_snapshot' => [DocMdpPolicy::KEY => ['effectiveValue' => $storedLevel->value]]]);
		}
		$currentConfiguration = $this->createMock(ConfigService::class);
		$currentConfiguration->method('isEnabled')->willReturn($currentLevel->isCertifying());
		$currentConfiguration->method('getLevel')->willReturn($currentLevel);
		$file->setMetadata(($file->getMetadata() ?? []) + ['d' => [['w' => 595, 'h' => 842]]]);
		$signerIdentity = new SignerIdentity(new SubjectAlternativeNameService($this->createMock(IUserManager::class)), $identifyMethods, $accounts);
		$timeZone = $this->createMock(IDateTimeZone::class);
		$timeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));
		$signatureText = $this->createMock(SignatureTextService::class);
		$signatureText->method('getRenderMode')->willReturn(SignerElementsService::RENDER_MODE_DESCRIPTION_ONLY);
		$signatureText->method('parse')->willReturnCallback(function (string $template, array $stampContext): array {
			if ($this->stampFailure instanceof \Exception) {
				throw $this->stampFailure;
			}
			$this->renderedStamp = 'Signed by ' . $stampContext['SignerCommonName'];
			return ['parsed' => $this->renderedStamp, 'templateFontSize' => 9.0];
		});
		$factory = new ContextFactory(
			$signerIdentity,
			$userSession,
			new CertificationLevelResolver($currentConfiguration),
			new SignatureStampContext($signerIdentity, $timeZone, $this->createMock(IURLGenerator::class),
				new FooterPolicyResolver($this->createMock(FileMapper::class), $this->createMock(PolicyService::class))),
			new VisibleSignatureAppearance($signatureText, new SignatureStampAppearanceBuilder($signatureText), $this->createMock(SignatureBackgroundService::class)),
		);

		return $factory->create($pdf, new AuthorizedRequest($file, $signRequest, 'sign-request:171'), $certificate, $visibleElement);
	}

	private function certificateOf(?string $commonName, ?string $email = null): string {
		$config = tempnam(sys_get_temp_dir(), 'ls-context-');
		self::assertIsString($config);
		try {
			file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[v3_signer]\nbasicConstraints = critical,CA:FALSE\n"
				. ($email === null ? '' : "subjectAltName = email:$email\n"));
			$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
			$request = openssl_csr_new($commonName === null ? ['organizationName' => 'LibreCode'] : ['commonName' => $commonName], $key, ['config' => $config, 'digest_alg' => 'sha256']);
			self::assertNotFalse($request);
			$certificate = openssl_csr_sign($request, null, $key, 1, ['config' => $config, 'x509_extensions' => 'v3_signer', 'digest_alg' => 'sha256']);
			self::assertNotFalse($certificate);
			self::assertTrue(openssl_x509_export($certificate, $pem));
			return $pem;
		} finally {
			@unlink($config);
		}
	}
}
