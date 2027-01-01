<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\ExternalSignerIntegrationAuthorizationService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSignerIntegration\ExternalSignerIntegrationPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ExternalSignerIntegrationAuthorizationServiceTest extends TestCase {
	private PolicyService&MockObject $policyService;
	private ExternalSignerIntegrationAuthorizationService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->service = new ExternalSignerIntegrationAuthorizationService($this->policyService);
	}

	public function testIsUserAuthorizedDeniesUnauthenticatedUser(): void {
		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->assertFalse($this->service->isUserAuthorized(null));
	}

	public function testIsUserAuthorizedDeniesByDefaultWhenPolicyResolvesFalse(): void {
		$user = $this->createUser('alice');
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn((new ResolvedPolicy())->setEffectiveValue(false));

		$this->assertFalse($this->service->isUserAuthorized($user));
	}

	#[DataProvider('provideAuthorizedTargetScopes')]
	public function testIsUserAuthorizedAllowsWhenPolicyResolvesTrueFromTargetedGrant(string $sourceScope): void {
		$user = $this->createUser('alice');
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope($sourceScope),
			);

		$this->assertTrue($this->service->isUserAuthorized($user));
	}

	/** @return iterable<string, array{0: string}> */
	public static function provideAuthorizedTargetScopes(): iterable {
		yield 'group policy grant' => [PolicySpec::SCOPE_GROUP];
		yield 'assigned user policy grant' => ['user_policy'];
	}

	#[DataProvider('provideUntargetedScopes')]
	public function testIsUserAuthorizedDeniesUntargetedScopesEvenWhenEffectiveValueIsTrue(string $sourceScope): void {
		$user = $this->createUser('alice');
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope($sourceScope),
			);

		$this->assertFalse($this->service->isUserAuthorized($user));
	}

	/** @return iterable<string, array{0: string}> */
	public static function provideUntargetedScopes(): iterable {
		yield 'global system rule' => ['global'];
		yield 'default system scope' => [PolicySpec::SCOPE_SYSTEM];
		yield 'user preference scope' => [PolicySpec::SCOPE_USER];
		yield 'request override scope' => ['request'];
		yield 'empty scope' => [''];
	}

	#[DataProvider('provideNonTrueEffectiveValues')]
	public function testIsUserAuthorizedRequiresStrictBooleanTrue(mixed $effectiveValue): void {
		$user = $this->createUser('alice');
		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue($effectiveValue)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->isUserAuthorized($user));
	}

	/** @return iterable<string, array{0: mixed}> */
	public static function provideNonTrueEffectiveValues(): iterable {
		yield 'integer 1' => [1];
		yield 'string true' => ['true'];
		yield 'string 1' => ['1'];
		yield 'null' => [null];
	}

	public function testIsUserAuthorizedReflectsRevocationAcrossCalls(): void {
		$user = $this->createUser('alice');
		$this->policyService
			->expects($this->exactly(2))
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturnOnConsecutiveCalls(
				(new ResolvedPolicy())->setEffectiveValue(true)->setSourceScope(PolicySpec::SCOPE_GROUP),
				(new ResolvedPolicy())->setEffectiveValue(false)->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertTrue($this->service->isUserAuthorized($user));
		$this->assertFalse($this->service->isUserAuthorized($user));
	}

	public function testIsRequesterOwnerDeniesNullUser(): void {
		$file = $this->createFile('alice');

		$this->assertFalse($this->service->isRequesterOwner(null, $file));
	}

	public function testIsRequesterOwnerDeniesUnownedFileEvenWhenUserUidIsEmpty(): void {
		$unownedFile = $this->createFile(null);
		$emptyStringOwnerFile = $this->createFile('');

		$this->assertFalse($this->service->isRequesterOwner($this->createUser(''), $unownedFile));
		$this->assertFalse($this->service->isRequesterOwner($this->createUser(''), $emptyStringOwnerFile));
		$this->assertFalse($this->service->isRequesterOwner($this->createUser('alice'), $unownedFile));
	}

	public function testIsRequesterOwnerDeniesDifferentOwner(): void {
		$file = $this->createFile('bob');

		$this->assertFalse($this->service->isRequesterOwner($this->createUser('alice'), $file));
	}

	public function testIsRequesterOwnerAllowsMatchingOwner(): void {
		$file = $this->createFile('alice');

		$this->assertTrue($this->service->isRequesterOwner($this->createUser('alice'), $file));
	}

	public function testIsRequesterOwnerDeniesDeletedAccountFileEvenWhenStoredAccountMatches(): void {
		$file = $this->createFile(null);
		$file->setMetadata([
			'deleted_account' => [
				'account' => 'alice',
				'display_name' => 'Alice',
			],
		]);

		$this->assertSame('alice', $file->getUserId());
		$this->assertFalse($this->service->isRequesterOwner($this->createUser('alice'), $file));
	}

	public function testIsExternalSignerEligibleDeniesEmptyIdentifyMethods(): void {
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER);

		$this->assertFalse($this->service->isExternalSignerEligible($signRequest, []));
	}

	public function testIsExternalSignerEligibleDeniesObserverRole(): void {
		$signRequest = $this->createSignRequest(ParticipantRole::OBSERVER);

		$this->assertFalse($this->service->isExternalSignerEligible(
			$signRequest,
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testIsExternalSignerEligibleDeniesAccountSigner(): void {
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER);

		$this->assertFalse($this->service->isExternalSignerEligible(
			$signRequest,
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT)],
		));
	}

	public function testIsExternalSignerEligibleDeniesWhenAccountMethodIsCombinedWithExternalMethod(): void {
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER);

		$this->assertFalse($this->service->isExternalSignerEligible(
			$signRequest,
			[
				$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL),
				$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT),
			],
		));
	}

	public function testIsExternalSignerEligibleDeniesNonIdentifyMethodEntry(): void {
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER);

		$this->assertFalse($this->service->isExternalSignerEligible(
			$signRequest,
			[new \stdClass()],
		));
	}

	#[DataProvider('provideEligibleExternalIdentifyMethods')]
	public function testIsExternalSignerEligibleAllowsExternalSigners(array $identifierKeys): void {
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER);
		$methods = array_map(
			$this->createIdentifyMethod(...),
			$identifierKeys,
		);
		$this->policyService->method('resolveForUser')->willReturn(self::identifyMethodsPolicy([]));

		$this->assertTrue($this->service->isExternalSignerEligible($signRequest, $methods));
	}

	/** @return iterable<string, array{0: list<string>}> */
	public static function provideEligibleExternalIdentifyMethods(): iterable {
		yield 'email' => [[IdentifyMethodService::IDENTIFY_EMAIL]];
		yield 'sms' => [[IdentifyMethodService::IDENTIFY_SMS]];
		yield 'whatsapp' => [[IdentifyMethodService::IDENTIFY_WHATSAPP]];
		yield 'whatsappbusiness' => [[IdentifyMethodService::IDENTIFY_WHATSAPP_BUSINESS]];
		yield 'signal' => [[IdentifyMethodService::IDENTIFY_SIGNAL]];
		yield 'telegram' => [[IdentifyMethodService::IDENTIFY_TELEGRAM]];
		yield 'xmpp' => [[IdentifyMethodService::IDENTIFY_XMPP]];
		yield 'password' => [[IdentifyMethodService::IDENTIFY_PASSWORD]];
		yield 'clickToSign' => [[IdentifyMethodService::IDENTIFY_CLICK_TO_SIGN]];
		yield 'multiple non-account methods' => [[
			IdentifyMethodService::IDENTIFY_EMAIL,
			IdentifyMethodService::IDENTIFY_SMS,
		]];
	}

	#[DataProvider('provideEmailAccountCreationSettings')]
	public function testIsExternalSignerEligibleFollowsEmailAccountCreation(array $identifyMethodsSettings, bool $expected): void {
		$this->policyService
			->method('resolveForUser')
			->with(IdentifyMethodsPolicy::KEY, null)
			->willReturn(self::identifyMethodsPolicy($identifyMethodsSettings));

		$this->assertSame($expected, $this->service->isExternalSignerEligible(
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	/** @return iterable<string, array{0: array<array-key, mixed>, 1: bool}> */
	public static function provideEmailAccountCreationSettings(): iterable {
		$email = ['name' => IdentifyMethodService::IDENTIFY_EMAIL, 'enabled' => true];

		yield 'enabled' => [['factors' => [$email], 'can_create_account' => true], false];
		yield 'disabled' => [['factors' => [$email], 'can_create_account' => false], true];
		yield 'not configured' => [[$email], true];
	}

	public function testIsExternalSignerEligibleIgnoresEmailAccountCreationForOtherMethods(): void {
		$this->policyService
			->method('resolveForUser')
			->willReturn(self::identifyMethodsPolicy(['factors' => [], 'can_create_account' => true]));

		$this->assertTrue($this->service->isExternalSignerEligible(
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_SMS)],
		));
	}

	/** @param array<array-key, mixed> $settings */
	private static function identifyMethodsPolicy(array $settings): ResolvedPolicy {
		return (new ResolvedPolicy())->setEffectiveValue($settings);
	}

	public function testCanAccessExternalSignerAllowsWhenAllChecksPass(): void {
		$user = $this->createUser('alice');
		$file = $this->createFile('alice', 42);
		$signRequest = $this->createSignRequest(ParticipantRole::SIGNER, 42);
		$methods = [$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)];

		$this->policyService
			->method('resolveForUser')
			->willReturnCallback(static fn (string $policyKey): ResolvedPolicy => match ($policyKey) {
				ExternalSignerIntegrationPolicy::KEY => (new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
				IdentifyMethodsPolicy::KEY => self::identifyMethodsPolicy([]),
			});

		$this->assertTrue($this->service->canAccessExternalSigner($user, $file, $signRequest, $methods));
	}

	public function testCanAccessExternalSignerDeniesUnauthenticatedUser(): void {
		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->assertFalse($this->service->canAccessExternalSigner(
			null,
			$this->createFile('alice'),
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testCanAccessExternalSignerDeniesUnauthorizedUser(): void {
		$user = $this->createUser('alice');
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(false)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$this->createFile('alice'),
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testCanAccessExternalSignerDeniesGlobalTrueWithoutTargetedGrant(): void {
		$user = $this->createUser('alice');
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope('global'),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$this->createFile('alice'),
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testCanAccessExternalSignerDeniesNonOwner(): void {
		$user = $this->createUser('alice');
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$this->createFile('bob'),
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testCanAccessExternalSignerDeniesDeletedAccountOwner(): void {
		$user = $this->createUser('alice');
		$file = $this->createFile(null, 42);
		$file->setMetadata([
			'deleted_account' => [
				'account' => 'alice',
				'display_name' => 'Alice',
			],
		]);
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$file,
			$this->createSignRequest(ParticipantRole::SIGNER, 42),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	public function testCanAccessExternalSignerDeniesIneligibleSigner(): void {
		$user = $this->createUser('alice');
		$file = $this->createFile('alice');
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$file,
			$this->createSignRequest(ParticipantRole::OBSERVER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$file,
			$this->createSignRequest(ParticipantRole::SIGNER),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_ACCOUNT)],
		));

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$file,
			$this->createSignRequest(ParticipantRole::SIGNER),
			[],
		));
	}

	#[DataProvider('provideInvalidFileBindingCases')]
	public function testCanAccessExternalSignerDeniesUnboundOrMismatchedFileAndSignRequest(?int $fileId, ?int $signRequestFileId): void {
		$user = $this->createUser('alice');
		$this->policyService
			->method('resolveForUser')
			->with(ExternalSignerIntegrationPolicy::KEY, $user)
			->willReturn(
				(new ResolvedPolicy())
					->setEffectiveValue(true)
					->setSourceScope(PolicySpec::SCOPE_GROUP),
			);

		$this->assertFalse($this->service->canAccessExternalSigner(
			$user,
			$this->createFile('alice', $fileId),
			$this->createSignRequest(ParticipantRole::SIGNER, $signRequestFileId),
			[$this->createIdentifyMethod(IdentifyMethodService::IDENTIFY_EMAIL)],
		));
	}

	/** @return iterable<string, array{0: ?int, 1: ?int}> */
	public static function provideInvalidFileBindingCases(): iterable {
		yield 'mismatched file id' => [42, 99];
		yield 'missing file id' => [null, 1];
		yield 'zero file id' => [0, 0];
		yield 'negative file id' => [-1, -1];
		yield 'missing sign request file id' => [42, null];
	}

	private function createUser(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}

	private function createFile(?string $userId, ?int $id = 1): File {
		$file = new File();
		if ($id !== null) {
			$file->setId($id);
		}
		$file->setUserId($userId);

		return $file;
	}

	private function createSignRequest(ParticipantRole $role, ?int $fileId = 1): SignRequest {
		$signRequest = new SignRequest();
		if ($fileId !== null) {
			$signRequest->setFileId($fileId);
		}
		$signRequest->setParticipantRoleEnum($role);

		return $signRequest;
	}

	private function createIdentifyMethod(string $identifierKey): IdentifyMethod {
		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setIdentifierKey($identifierKey);

		return $identifyMethod;
	}
}
