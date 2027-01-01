<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\File\SettingsLoader;
use OCA\Libresign\Service\IdentifyMethod\Account;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthorizationTest extends TestCase {
	private const string REQUEST_UUID = 'e5a47a8c-7f34-4b8e-9ceb-282e454e61f1';
	private const string GUEST_EMAIL = 'external@example.org';

	private Authorization $authorization;
	private SignerValidator $signerValidator;
	private SignRequest $signRequest;
	private File $file;
	private bool $enabled = true;
	private ?IUser $currentUser = null;
	/** @var array<string, list<IIdentifyMethod>> */
	private array $boundMethods = [];
	/** @var array<string, string> */
	private array $accountIdsByEmail = [];

	protected function setUp(): void {
		parent::setUp();
		$this->enabled = true;
		$this->currentUser = null;
		$this->signRequest = new SignRequest();
		$this->signRequest->setId(12345);
		$this->signRequest->setUuid(self::REQUEST_UUID);
		$this->signRequest->setFileId(45678);
		$this->signRequest->setStatus(SignRequestStatus::ABLE_TO_SIGN->value);
		$this->file = new File();
		$this->file->setId(45678);
		$this->file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$requests = $this->createMock(SignRequestMapper::class);
		$requests->method('getByUuid')->willReturnCallback(fn (): SignRequest => $this->signRequest);
		$files = $this->createMock(FileMapper::class);
		$files->method('getById')->willReturnCallback(fn (): File => $this->file);
		$this->signerValidator = $this->createMock(SignerValidator::class);
		$workflow = $this->createMock(SigningRequestValidator::class);
		$identification = $this->createMock(IdentifyMethodService::class);
		$identification->method('getIdentifyMethodsFromSignRequestId')->willReturnCallback(
			fn (): array => $this->boundMethods,
		);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturnCallback(fn (): ?IUser => $this->currentUser);
		$this->authorization = new Authorization(
			$features, $requests, $files, $this->signerValidator, $workflow,
			$identification, $userSession,
			$this->createStub(IdentityDocumentValidator::class), $this->createStub(SettingsLoader::class), $this->createStub(IdDocsMapper::class),
		);
		$this->bind('email', self::GUEST_EMAIL, 'emailToken', 'clickToSign');
	}

	private function bind(string $factorName, string $identity, string ...$signatureMethods): void {
		$entity = new IdentifyMethod();
		$entity->setIdentifierKey($factorName);
		$entity->setIdentifierValue($identity);
		$enabledMethods = [];
		foreach ($signatureMethods as $signatureMethodName) {
			$signatureMethod = $this->createMock(ISignatureMethod::class);
			$signatureMethod->method('isEnabled')->willReturn(true);
			$enabledMethods[$signatureMethodName] = $signatureMethod;
		}
		if ($factorName === IdentifyMethodService::IDENTIFY_ACCOUNT) {
			$factor = $this->createMock(Account::class);
			$factor->method('belongsTo')->willReturnCallback(
				fn (IUser $user): bool => $user->getUID() === ($this->accountIdsByEmail[$identity] ?? $identity),
			);
		} else {
			$factor = $this->createMock(IIdentifyMethod::class);
		}
		$factor->method('getEntity')->willReturn($entity);
		$factor->method('getSignatureMethods')->willReturn($enabledMethods);
		$this->boundMethods = [$factorName => [$factor]];
	}

	private function authenticateAs(string $userId): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$this->currentUser = $user;
	}

	/** @return array<string, array{string, string}> */
	public static function emailIdentityCases(): array {
		return [
			'exact identity' => [self::GUEST_EMAIL, self::GUEST_EMAIL],
			'mixed case persisted identity' => ['External@Example.ORG', self::GUEST_EMAIL],
			'mixed case supplied identity' => [self::GUEST_EMAIL, 'External@Example.ORG'],
		];
	}

	#[DataProvider('emailIdentityCases')]
	public function testInvitedSignerWithVerifiedMethodAndTokenHasStableRequestIdentity(string $stored, string $input): void {
		$this->bind('email', $stored, 'emailToken');
		$this->signerValidator->expects($this->once())->method('validateSigner')
			->with(self::REQUEST_UUID, null);
		$this->signerValidator->expects($this->once())->method('validateCredentials')
			->with($this->signRequest, 'emailToken', $stored, 'verified-one-time-code');
		$context = $this->authorization->authorize(self::REQUEST_UUID, 'emailToken',
			$input, 'verified-one-time-code');
		self::assertSame($this->signRequest, $context->signRequest);
		self::assertSame($this->file, $context->file);
		self::assertSame('sign-request:12345', $context->actorId);
	}

	public function testInvitationUuidWithoutSigningTokenCannotRevealCredentials(): void {
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->expectExceptionMessage('requires verified signer authorization');
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL);
	}

	public function testForgedIdentificationValueFailsBeforeTokenValidation(): void {
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken',
			'another-person@example.org', 'some-token');
	}

	public function testSignatureMethodNotEnabledForTheFactorDoesNotFallbackToAnotherMethod(): void {
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'smsToken', self::GUEST_EMAIL, 'some-token');
	}

	public function testGuestCannotUseClickToSignAsExternalCredentialAuthorization(): void {
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'clickToSign', self::GUEST_EMAIL, 'anything');
	}

	public function testAuthenticatedAccountSignerCanUseClickToSign(): void {
		$this->bind('account', 'alice', 'clickToSign');
		$this->authenticateAs('alice');
		$this->signerValidator->expects($this->once())->method('validateCredentials')
			->with($this->signRequest, 'clickToSign', 'alice', '');
		$context = $this->authorization->authorize(self::REQUEST_UUID, 'clickToSign', 'alice');
		self::assertSame('sign-request:12345', $context->actorId);
	}

	public function testAccountInvitedByEmailIsValidatedWithTheStoredIdentifier(): void {
		$this->accountIdsByEmail = ['alice@example.org' => 'alice'];
		$this->bind('account', 'alice@example.org', 'clickToSign');
		$this->authenticateAs('alice');
		$this->signerValidator->expects($this->once())->method('validateCredentials')
			->with($this->signRequest, 'clickToSign', 'alice@example.org', '');
		$context = $this->authorization->authorize(self::REQUEST_UUID, 'clickToSign', 'alice@example.org');
		self::assertSame('sign-request:12345', $context->actorId);
	}

	public function testAuthenticatedDifferentAccountIsDeniedBeforeCredentials(): void {
		$this->bind('account', 'alice', 'clickToSign');
		$this->authenticateAs('bob');
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'clickToSign', 'alice');
	}

	public function testGuestCannotImpersonateAccountFactor(): void {
		$this->bind('account', 'alice', 'clickToSign', 'emailToken');
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken', 'alice', 'some-token');
	}

	public function testLocalCertificatePasswordIsNeverExternalCredentialAuthorization(): void {
		$this->bind('account', 'alice', 'password');
		$this->authenticateAs('alice');
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'password', 'alice', 'correct-certificate-password');
	}

	public function testInvalidTokenRejectedByExistingSignerValidation(): void {
		$this->signerValidator->expects($this->once())->method('validateCredentials')
			->willThrowException(new \DomainException('Invalid verification code'));
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->expectExceptionMessage('External signing authorization denied');
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL, 'invalid');
	}

	public function testSignedRequestIsNeverReauthorized(): void {
		$this->signRequest->setStatus(SignRequestStatus::SIGNED->value);
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(\DomainException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL, 'valid');
	}

	public function testFeatureDisabledFailsClosedBeforeIdentityChecks(): void {
		$this->enabled = false;
		$this->signerValidator->expects($this->never())->method('validateSigner');
		$this->signerValidator->expects($this->never())->method('validateCredentials');
		$this->expectException(\DomainException::class);
		$this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL, 'valid');
	}

	public function testGuestAccessMustBeRevalidatedEachTime(): void {
		$this->signerValidator->expects($this->exactly(2))->method('validateCredentials');
		$first = $this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL, 'code');
		$second = $this->authorization->authorize(self::REQUEST_UUID, 'emailToken', self::GUEST_EMAIL, 'code');
		self::assertSame($first->actorId, $second->actorId);
	}
}
