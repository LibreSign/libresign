<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethod\Email;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Vendor\Wobeto\EmailBlur\Blur;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class EmailTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private IdentifyService&MockObject $identifyService;
	private IdentifyMethodMapper&MockObject $identifyMethodMapper;
	private IRootFolder&MockObject $root;
	private ITimeFactory&MockObject $timeFactory;
	private SessionService&MockObject $sessionService;
	private FileElementMapper&MockObject $fileElementMapper;
	private IUserSession&MockObject $userSession;
	private LoggerInterface&MockObject $logger;
	private IL10N $l10n;

	#[\Override]
	public function setUp(): void {
		$this->identifyService = $this->createMock(IdentifyService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
		$this->identifyService->method('getL10n')->willReturn($this->l10n);
		$this->identifyService->method('getAppConfig')->willReturn($this->getMockAppConfig());
		$this->identifyMethodMapper = $this->createMock(IdentifyMethodMapper::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->sessionService = $this->createMock(SessionService::class);
		$this->fileElementMapper = $this->createMock(FileElementMapper::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function getClass(): Email {
		return new Email(
			$this->identifyService,
			$this->identifyMethodMapper,
			$this->root,
			$this->timeFactory,
			$this->sessionService,
			$this->fileElementMapper,
			$this->userSession,
			$this->logger,
		);
	}

	public function testGetDefaultSettings(): void {
		$settings = $this->getClass()->getDefaultSettings();

		self::assertArrayHasKey('name', $settings);
		self::assertArrayHasKey('friendly_name', $settings);
		self::assertArrayHasKey('requirement', $settings);
		self::assertArrayHasKey('signatureMethods', $settings);
		self::assertSame('email', $settings['name']);
		self::assertSame(false, $settings['enabled']);
		self::assertSame(false, $settings['can_create_account']);
		self::assertSame(
			$this->identifyService->getUrlGenerator()->linkToRoute('settings.MailSettings.sendTestMail'),
			$settings['test_url'],
		);
	}

	#[DataProvider('providerValidateToRequest')]
	public function testValidateToRequest(string $email, bool $isValid): void {
		if (!$isValid) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessageMatches('/.*Invalid email.*/');
		} else {
			$this->expectNotToPerformAssertions();
		}

		$identifyMethod = $this->getClass();
		$identifyMethod->getEntity()->setIdentifierValue($email);
		$identifyMethod->validateToRequest();
	}

	public static function providerValidateToRequest(): array {
		return [
			'valid email' => ['email' => 'a@b.c', 'isValid' => true],
			'invalid email' => ['email' => 'invalid-email', 'isValid' => false],
		];
	}

	#[DataProvider('providerThrowIfNeedToCreateAccount')]
	public function testThrowIfNeedToCreateAccount(
		bool $isAuthenticated,
		bool $enabled,
		bool $canCreateAccount,
		bool $signTimeStarted,
		bool $emailExists,
		bool $isLoggedIn,
		string $errorMessage = '',
	): void {
		if ($errorMessage) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessageMatches("/.*$errorMessage.*/");
		} else {
			$this->expectNotToPerformAssertions();
		}
		$user = $this->createMock(IUser::class);
		if ($isAuthenticated) {
			$this->userSession->method('getUser')->willReturn($user);
		} else {
			$this->userSession->method('getUser')->willReturn(null);
		}
		$this->identifyService->method('getSavedSettings')->willReturn([
			'email' => [
				'name' => 'email',
				'enabled' => $enabled,
				'can_create_account' => $canCreateAccount,
			],
		]);
		$this->sessionService->method('getSignStartTime')->willReturn($signTimeStarted ? 1 : 0);
		$this->identifyService->method('getSessionService')->willReturn($this->sessionService);
		$userByEmail = $this->createMock(IUserManager::class);
		$userByEmail->method('getByEmail')->willReturn($emailExists ? $user : null);
		$this->identifyService->method('getUserManager')->willReturn($userByEmail);
		$this->userSession->method('isLoggedIn')->willReturn($isLoggedIn);

		$identifyMethod = $this->getClass();
		self::invokePrivate($identifyMethod, 'throwIfNeedToCreateAccount');
	}

	public static function providerThrowIfNeedToCreateAccount(): array {
		return [
			'authenticated_user' => [true, false, false, false, false, false, ''],
			'invalid_method' => [false, false, false, false, false, false, 'Invalid identification method'],
			'method_enabled_no_account_creation' => [false, true, false, false, false, false, ''],
			'method_enabled_sign_time_started' => [false, true, true, true, false, false, ''],
			'method_enabled_account_creation_required' => [false, true, true, false, false, false, 'You need to create an account to sign this file.'],
			'method_enabled_file_not_owned' => [false, true, true, false, true, true, 'This is not your file'],
			'method_enabled_user_exists_not_logged_in' => [false, true, true, false, true, false, 'User already exists. Please login.'],
		];
	}

	#[DataProvider('providerThrowIfIsAuthenticatedWithDifferentAccount')]
	public function testThrowIfIsAuthenticatedWithDifferentAccount(
		?string $userEmail,
		string $signerEmail,
		?string $code,
		bool $identified,
		string $errorMessage = '',
	): void {
		if ($errorMessage) {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessageMatches("/.*$errorMessage.*/");
		} else {
			$this->expectNotToPerformAssertions();
		}

		if ($userEmail !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getEMailAddress')->willReturn($userEmail);
			$this->userSession->method('getUser')->willReturn($user);
		} else {
			$this->userSession->method('getUser')->willReturn(null);
		}

		$identifyMethod = $this->getClass();
		$identifyMethod->getEntity()->setIdentifierValue($signerEmail);
		if ($code !== null) {
			$identifyMethod->getEntity()->setCode($code);
		}
		if ($identified) {
			$identifyMethod->getEntity()->setIdentifiedAtDate(new \DateTime());
		}

		self::invokePrivate($identifyMethod, 'throwIfIsAuthenticatedWithDifferentAccount');
	}

	public static function providerThrowIfIsAuthenticatedWithDifferentAccount(): array {
		return [
			'not_authenticated' => [
				'userEmail' => null,
				'signerEmail' => 'signer@example.com',
				'code' => null,
				'identified' => false,
				'errorMessage' => '',
			],
			'authenticated_email_matches' => [
				'userEmail' => 'signer@example.com',
				'signerEmail' => 'signer@example.com',
				'code' => null,
				'identified' => false,
				'errorMessage' => '',
			],
			'authenticated_no_email_on_user' => [
				'userEmail' => '',
				'signerEmail' => 'signer@example.com',
				'code' => null,
				'identified' => false,
				'errorMessage' => 'open the signing link again',
			],
			'authenticated_wrong_email' => [
				'userEmail' => 'admin@example.com',
				'signerEmail' => 'signer@example.com',
				'code' => null,
				'identified' => false,
				'errorMessage' => 'open the signing link again',
			],
			'authenticated_wrong_email_token_in_progress' => [
				'userEmail' => 'admin@example.com',
				'signerEmail' => 'signer@example.com',
				'code' => 'abc123',
				'identified' => false,
				'errorMessage' => '',
			],
			'authenticated_wrong_email_token_already_identified' => [
				'userEmail' => 'admin@example.com',
				'signerEmail' => 'signer@example.com',
				'code' => 'abc123',
				'identified' => true,
				'errorMessage' => 'open the signing link again',
			],
		];
	}

	public function testThrowIfIsAuthenticatedWithDifferentAccountProvidesAuthenticationRequiredPageState(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('admin@example.com');
		$this->userSession->method('getUser')->willReturn($user);

		$identifyMethod = $this->getClass();
		$identifyMethod->getEntity()->setIdentifierValue('signer@example.com');

		try {
			self::invokePrivate($identifyMethod, 'throwIfIsAuthenticatedWithDifferentAccount');
			self::fail('Expected LibresignException to be thrown');
		} catch (LibresignException $exception) {
			$payload = json_decode($exception->getMessage(), true, flags: JSON_THROW_ON_ERROR);

			self::assertSame(2000, $payload['action']);
			self::assertSame('authentication_required', $payload['page_state']);
			self::assertSame('Authentication required', $payload['page_state_data']['title']);
			self::assertSame('The current authenticated session cannot be used to sign this document.', $payload['page_state_data']['description']);
			self::assertSame('info', $payload['page_state_data']['noteType']);
			self::assertSame('info', $payload['page_state_data']['icon']);
			self::assertSame(
				'To continue, sign out from the current account and open the signing link again, or open the signing link in a browser session where this account is not active.',
				$payload['errors'][0]['message']
			);
		}
	}

	public function testThrowIfFileNotFoundThrowsControlledErrorWhenNodeIdIsInvalid(): void {
		[$identifyMethod] = $this->setupFileNotFoundContext(nodeId: null);

		try {
			self::invokePrivate($identifyMethod, 'throwIfFileNotFound');
			self::fail('Expected LibresignException to be thrown');
		} catch (LibresignException $exception) {
			self::assertSame(404, $exception->getCode());
			self::assertStringContainsString('File not found', $exception->getMessage());
		}
	}

	public function testThrowIfFileNotFoundRestoresFolderUserIdOnNotFoundException(): void {
		$setUserIdCalls = [];
		[$identifyMethod] = $this->setupFileNotFoundContext(
			nodeId: 42,
			configureFolderService: static function (FolderService&MockObject $folderService) use (&$setUserIdCalls): void {
				$folderService->method('getUserId')->willReturn('previous-user');
				$folderService->expects(self::exactly(2))
					->method('setUserId')
					->willReturnCallback(static function (?string $userId) use (&$setUserIdCalls): void {
						$setUserIdCalls[] = $userId;
					});
				$folderService->method('getFileByNodeId')->willThrowException(new NotFoundException());
			}
		);

		try {
			self::invokePrivate($identifyMethod, 'throwIfFileNotFound');
			self::fail('Expected LibresignException to be thrown');
		} catch (LibresignException $exception) {
			self::assertSame(404, $exception->getCode());
			self::assertStringContainsString('File not found', $exception->getMessage());
		}

		self::assertSame(['storage-user', 'previous-user'], $setUserIdCalls);
	}

	#[DataProvider('providerThrowIfMaximumValidityExpired')]
	public function testThrowIfMaximumValidityExpired(int $maximumValidity, string $now, bool $expired): void {
		$identifyMethod = $this->setupExpirationContext(
			policies: [ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => $maximumValidity],
			createdAt: '2026-01-01 00:00:00 UTC',
			now: $now,
		);

		if (!$expired) {
			// The policy is resolved for the requester, which the stub asserts.
			self::invokePrivate($identifyMethod, 'throwIfMaximumValidityExpired');
			return;
		}

		try {
			self::invokePrivate($identifyMethod, 'throwIfMaximumValidityExpired');
			self::fail('Expected LibresignException to be thrown');
		} catch (LibresignException $exception) {
			$payload = json_decode($exception->getMessage(), true, flags: JSON_THROW_ON_ERROR);

			self::assertSame(['action', 'errors'], array_keys($payload));
			self::assertSame(JSActions::ACTION_DO_NOTHING, $payload['action']);
			self::assertSame(
				[['message' => 'This signing request has expired and can no longer be used.']],
				$payload['errors'],
			);
			self::assertStringNotContainsString(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, $exception->getMessage());
			self::assertStringNotContainsString((string)$maximumValidity, $exception->getMessage());
		}
	}

	public static function providerThrowIfMaximumValidityExpired(): array {
		return [
			'no maximum validity' => [0, '2030-01-01 00:00:00 UTC', false],
			'within maximum validity' => [3600, '2026-01-01 00:30:00 UTC', false],
			'maximum validity expired' => [3600, '2026-01-01 02:00:00 UTC', true],
		];
	}

	#[DataProvider('providerStoredMaximumValidity')]
	public function testASentRequestKeepsTheMaximumValidityItWasSentWith(int $stored, int $current, bool $expired): void {
		$identifyMethod = $this->setupExpirationContext(
			policies: [ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => $current],
			createdAt: '2026-01-01 00:00:00 UTC',
			now: '2026-01-01 02:00:00 UTC',
			fileMetadata: self::storedMaximumValidity($stored),
		);

		if (!$expired) {
			$this->expectNotToPerformAssertions();
		} else {
			$this->expectException(LibresignException::class);
			$this->expectExceptionMessage('This signing request has expired and can no longer be used.');
		}
		self::invokePrivate($identifyMethod, 'throwIfMaximumValidityExpired');
	}

	public static function providerStoredMaximumValidity(): array {
		return [
			'policy extended after sending' => [3600, 86400, true],
			'policy shortened after sending' => [86400, 3600, false],
			'policy removed after sending' => [3600, 0, true],
			'sent without maximum validity, policy added later' => [0, 3600, false],
		];
	}

	public function testARequestNotSentYetUsesTheRequestersCurrentMaximumValidity(): void {
		$identifyMethod = $this->setupExpirationContext(
			policies: [ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => 3600],
			createdAt: '2026-01-01 00:00:00 UTC',
			now: '2026-01-01 02:00:00 UTC',
			fileMetadata: self::storedMaximumValidity(86400),
			fileStatus: FileStatus::DRAFT,
		);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('This signing request has expired and can no longer be used.');
		self::invokePrivate($identifyMethod, 'throwIfMaximumValidityExpired');
	}

	/** @return array<string, mixed> */
	private static function storedMaximumValidity(int $seconds): array {
		return ['policy_snapshot' => [ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => [
			'effectiveValue' => $seconds,
			'sourceScope' => 'group',
		]]];
	}

	public function testThrowIfRenewalIntervalExpiredOffersRenewalWhileSigningRequestIsValid(): void {
		$identifyMethod = $this->setupExpirationContext(
			policies: [
				ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => 86400,
				ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => 3600,
			],
			createdAt: '2026-01-01 00:00:00 UTC',
			now: '2026-01-01 02:00:00 UTC',
		);

		self::invokePrivate($identifyMethod, 'throwIfMaximumValidityExpired');
		try {
			self::invokePrivate($identifyMethod, 'throwIfRenewalIntervalExpired');
			self::fail('Expected LibresignException to be thrown');
		} catch (LibresignException $exception) {
			$payload = json_decode($exception->getMessage(), true, flags: JSON_THROW_ON_ERROR);

			self::assertSame(['action', 'title', 'body', 'uuid', 'renewButton'], array_keys($payload));
			self::assertSame(JSActions::ACTION_RENEW_EMAIL, $payload['action']);
			self::assertSame('Link expired', $payload['title']);
			self::assertStringContainsString('The link to sign the document has expired.', $payload['body']);
			self::assertStringContainsString((new Blur('signer@example.com'))->make(), $payload['body']);
			self::assertSame('sign-request-uuid', $payload['uuid']);
			self::assertSame('Renew', $payload['renewButton']);
			self::assertStringNotContainsString('signer@example.com', $exception->getMessage());
			self::assertStringNotContainsString(ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL, $exception->getMessage());
			self::assertStringNotContainsString(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, $exception->getMessage());
		}
	}

	public function testValidateToRenewIsBlockedAfterMaximumValidityExpired(): void {
		$identifyMethod = $this->setupExpirationContext(
			policies: [
				ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY => 3600,
				ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL => 600,
			],
			createdAt: '2026-01-01 00:00:00 UTC',
			now: '2026-01-01 02:00:00 UTC',
		);

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('This signing request has expired and can no longer be used.');
		$identifyMethod->validateToRenew();
	}

	/**
	 * @param array<string, int> $policies the requester's current policies
	 * @param array<string, mixed> $fileMetadata
	 */
	private function setupExpirationContext(
		array $policies,
		string $createdAt,
		string $now,
		array $fileMetadata = [],
		FileStatus $fileStatus = FileStatus::ABLE_TO_SIGN,
	): Email {
		$identifyMethod = $this->getClass();
		$identifyMethod->getEntity()->setSignRequestId(500);
		$identifyMethod->getEntity()->setIdentifierValue('signer@example.com');

		$signRequest = new SignRequest();
		$signRequest->setUuid('sign-request-uuid');
		$signRequest->setFileId(700);
		$signRequest->setCreatedAt(new \DateTime($createdAt));

		$signRequestMapper = $this->createMock(SignRequestMapper::class);
		$signRequestMapper->method('getById')->with(500)->willReturn($signRequest);

		$file = new File();
		$file->setId(700);
		$file->setUserId('requester');
		$file->setNodeType('file');
		$file->setStatusEnum($fileStatus);
		$file->setMetadata($fileMetadata);
		$fileMapper = $this->createMock(FileMapper::class);
		$fileMapper->method('getById')->with(700)->willReturn($file);
		$fileMapper->method('findEnvelope')->willReturn(null);
		$this->identifyService->method('getFileMapper')->willReturn($fileMapper);

		$policyService = $this->createMock(PolicyService::class);
		$policyService->method('resolve')->willReturnCallback(
			static function (string $key) use ($policies): ResolvedPolicy {
				// The signer's own policies must not decide when the request expires.
				Assert::assertNotSame(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, $key);
				return (new ResolvedPolicy())->setEffectiveValue($policies[$key] ?? null);
			}
		);
		$policyService->method('resolveForUserId')->willReturnCallback(
			static function (string $key, ?string $userId) use ($policies): ResolvedPolicy {
				Assert::assertSame('requester', $userId);
				return (new ResolvedPolicy())->setEffectiveValue($policies[$key] ?? null);
			}
		);

		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime($now));
		$this->sessionService->method('getSignStartTime')->willReturn(0);

		$this->identifyService->method('getSignRequestMapper')->willReturn($signRequestMapper);
		$this->identifyService->method('getPolicyService')->willReturn($policyService);
		$this->identifyService->method('getTimeFactory')->willReturn($this->timeFactory);
		$this->identifyService->method('getSessionService')->willReturn($this->sessionService);

		return $identifyMethod;
	}

	/**
	 * @param null|callable(FolderService&MockObject):void $configureFolderService
	 * @return array{Email, FolderService&MockObject}
	 */
	private function setupFileNotFoundContext(?int $nodeId, ?callable $configureFolderService = null): array {
		$identifyMethod = $this->getClass();
		$identifyMethod->getEntity()->setSignRequestId(500);

		$signRequest = new SignRequest();
		$signRequest->setFileId(700);

		$file = new File();
		$file->setUuid('file-uuid');
		$file->setNodeType('file');
		$file->setNodeId($nodeId);

		$signRequestMapper = $this->createMock(SignRequestMapper::class);
		$signRequestMapper->method('getById')->with(500)->willReturn($signRequest);

		$fileMapper = $this->createMock(FileMapper::class);
		$fileMapper->method('getById')->with(700)->willReturn($file);
		$fileMapper->method('getStorageUserIdByUuid')->with('file-uuid')->willReturn('storage-user');

		$folderService = $this->createMock(FolderService::class);
		if ($configureFolderService !== null) {
			$configureFolderService($folderService);
		}

		$this->identifyService->method('getSignRequestMapper')->willReturn($signRequestMapper);
		$this->identifyService->method('getFileMapper')->willReturn($fileMapper);
		$this->identifyService->method('getFolderService')->willReturn($folderService);

		return [$identifyMethod, $folderService];
	}
}
