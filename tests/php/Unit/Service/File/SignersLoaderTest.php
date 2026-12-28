<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use DateTime;
use DateTimeInterface;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\CrlValidationStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\File\FileResponseOptions;
use OCA\Libresign\Service\File\SignersLoader;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\EmailToken;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\TokenService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Provider\SignatureRejection\SignatureRejectionPolicyConfig;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionPolicyService;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionVisibilityService;
use OCA\Libresign\Service\Signing\External\ExternalSigningOffer;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\Accounts\IAccountManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class SignersLoaderTest extends TestCase {
	private SignRequestMapper&MockObject $signRequestMapper;
	private IdentifyMethodService&MockObject $identifyMethodService;
	private SubjectAlternativeNameService&Stub $subjectAlternativeNameService;
	private IAccountManager&Stub $accountManager;
	private IUserManager&MockObject $userManager;
	private ExternalSigningOffer&MockObject $externalSigningOffer;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethodService = $this->createMock(IdentifyMethodService::class);
		$this->subjectAlternativeNameService = $this->createStub(SubjectAlternativeNameService::class);
		$this->accountManager = $this->createStub(IAccountManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->externalSigningOffer = $this->createMock(ExternalSigningOffer::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function getService(): SignersLoader {
		return new SignersLoader(
			$this->signRequestMapper,
			$this->identifyMethodService,
			$this->subjectAlternativeNameService,
			$this->accountManager,
			$this->userManager,
			$this->realVisibilityService(),
			$this->externalSigningOffer,
			$this->logger,
		);
	}

	/** @var array<string, mixed> */
	private ?SignatureRejectionPolicyConfig $rejectionPolicy = null;

	private function realVisibilityService(): SignatureRejectionVisibilityService {
		$policyService = $this->createMock(SignatureRejectionPolicyService::class);
		$policyService->method('getConfig')->willReturn($this->rejectionPolicy ?? SignatureRejectionPolicyConfig::defaults());
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		return new SignatureRejectionVisibilityService($policyService, $l10n);
	}

	public function testLoadLibreSignSignersUsesCanonicalSignerUuidWithoutSettingsLeak(): void {
		$file = new File();
		$file->setId(10);

		$signRequest = new SignRequest();
		$signRequest->setId(52);
		$signRequest->setFileId(10);
		$signRequest->setUuid('sign-request-uuid');
		$signRequest->setDisplayName('Signer User');
		$signRequest->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$signRequest->setStatus(1);

		$identifyEntity = new IdentifyMethod();
		$identifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$identifyEntity->setIdentifierValue('signer@example.com');
		$identifyEntity->setMandatory(1);

		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($identifyEntity);

		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([]);

		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('signer-user');
		$currentUser->method('getEMailAddress')->willReturn('signer@example.com');

		$options = new FileResponseOptions();
		$options->setMe($currentUser);

		$fileData = new \stdClass();
		$fileData->settings = [
			'canSign' => false,
			'canRequestSign' => false,
			'phoneNumber' => '',
		];

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn([$signRequest]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			52 => [
				IdentifyMethodService::IDENTIFY_EMAIL => [$identifyMethod],
			],
		]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertCount(1, $fileData->signers);
		$this->assertSame('sign-request-uuid', $fileData->signers[0]->sign_request_uuid);
		$this->assertObjectNotHasProperty('sign_uuid', $fileData->signers[0]);
		$this->assertTrue($fileData->settings['canSign']);
		$this->assertArrayNotHasKey('signerFileUuid', $fileData->settings);
	}

	public function testLoadLibreSignSignersKeepsSignRequestUuidScopedToCurrentRouteSigner(): void {
		$file = new File();
		$file->setId(10);

		$routeSigner = new SignRequest();
		$routeSigner->setId(52);
		$routeSigner->setFileId(10);
		$routeSigner->setUuid('route-signer-uuid');
		$routeSigner->setDisplayName('Route signer');
		$routeSigner->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$routeSigner->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);

		$otherSigner = new SignRequest();
		$otherSigner->setId(53);
		$otherSigner->setFileId(10);
		$otherSigner->setUuid('other-signer-uuid');
		$otherSigner->setDisplayName('Other signer');
		$otherSigner->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$otherSigner->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);

		$routeIdentifyEntity = new IdentifyMethod();
		$routeIdentifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$routeIdentifyEntity->setIdentifierValue('route@example.com');
		$routeIdentifyEntity->setMandatory(1);
		$routeIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$routeIdentifyMethod->method('getEntity')->willReturn($routeIdentifyEntity);

		$otherIdentifyEntity = new IdentifyMethod();
		$otherIdentifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$otherIdentifyEntity->setIdentifierValue('other@example.com');
		$otherIdentifyEntity->setMandatory(1);
		$otherIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$otherIdentifyMethod->method('getEntity')->willReturn($otherIdentifyEntity);

		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([]);

		$options = new FileResponseOptions();
		$options->setSignRequest($routeSigner);

		$fileData = new \stdClass();
		$fileData->settings = [
			'canSign' => false,
			'canRequestSign' => false,
			'phoneNumber' => '',
		];

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn([$routeSigner, $otherSigner]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			52 => [IdentifyMethodService::IDENTIFY_EMAIL => [$routeIdentifyMethod]],
			53 => [IdentifyMethodService::IDENTIFY_EMAIL => [$otherIdentifyMethod]],
		]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertTrue($fileData->signers[0]->me);
		$this->assertSame('route-signer-uuid', $fileData->signers[0]->sign_request_uuid);
		$this->assertFalse($fileData->signers[1]->me);
		$this->assertObjectNotHasProperty('sign_request_uuid', $fileData->signers[1]);
	}

	public function testOnlyTheCurrentSignerIsToldAboutExternalSigning(): void {
		[$file, $routeSigner, $fileData, $options] = $this->routeAndOtherSigner(SignRequestStatus::ABLE_TO_SIGN);
		$this->externalSigningOffer->expects($this->once())
			->method('forSigner')
			->with($file, $routeSigner, true)
			->willReturn(['offered' => true, 'unresolved' => false]);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertSame(['offered' => true, 'unresolved' => false], $fileData->signers[0]->externalSigning);
		$this->assertObjectNotHasProperty('externalSigning', $fileData->signers[1]);
	}

	public function testExternalSigningIsAskedForASignerWhoseTurnItIsNot(): void {
		[$file, $routeSigner, $fileData, $options] = $this->routeAndOtherSigner(SignRequestStatus::DRAFT);
		$this->externalSigningOffer->expects($this->once())
			->method('forSigner')
			->with($file, $routeSigner, false)
			->willReturn(['offered' => false, 'unresolved' => true]);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertSame(['offered' => false, 'unresolved' => true], $fileData->signers[0]->externalSigning);
	}

	public function testNothingAboutExternalSigningIsToldWhileItIsUnavailable(): void {
		[$file, , $fileData, $options] = $this->routeAndOtherSigner(SignRequestStatus::ABLE_TO_SIGN);
		$this->externalSigningOffer->method('forSigner')->willReturn(null);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertObjectNotHasProperty('externalSigning', $fileData->signers[0]);
	}

	public function testTheSignerStillLoadsWhenExternalSigningCannotBeChecked(): void {
		[$file, , $fileData, $options] = $this->routeAndOtherSigner(SignRequestStatus::ABLE_TO_SIGN);
		$this->externalSigningOffer->method('forSigner')->willThrowException(new \RuntimeException('integration store unavailable'));
		$this->logger->expects($this->once())->method('error');

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertTrue($fileData->signers[0]->me);
		$this->assertObjectNotHasProperty('externalSigning', $fileData->signers[0]);
	}

	/** @return array{File, SignRequest, \stdClass, FileResponseOptions} */
	private function routeAndOtherSigner(SignRequestStatus $routeSignerStatus): array {
		$file = new File();
		$file->setId(10);

		$signers = [];
		$identifyMethods = [];
		foreach ([52 => 'route', 53 => 'other'] as $id => $name) {
			$signer = new SignRequest();
			$signer->setId($id);
			$signer->setFileId(10);
			$signer->setUuid($name . '-signer-uuid');
			$signer->setDisplayName($name);
			$signer->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
			$signer->setStatusEnum($id === 52 ? $routeSignerStatus : SignRequestStatus::ABLE_TO_SIGN);
			$signers[] = $signer;

			$identifyEntity = new IdentifyMethod();
			$identifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
			$identifyEntity->setIdentifierValue($name . '@example.com');
			$identifyEntity->setMandatory(1);
			$identifyMethod = $this->createMock(IIdentifyMethod::class);
			$identifyMethod->method('getEntity')->willReturn($identifyEntity);
			$identifyMethods[$id] = [IdentifyMethodService::IDENTIFY_EMAIL => [$identifyMethod]];
		}

		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([]);

		$options = new FileResponseOptions();
		$options->setSignRequest($signers[0]);

		$fileData = new \stdClass();
		$fileData->settings = [
			'canSign' => false,
			'canRequestSign' => false,
			'phoneNumber' => '',
		];

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn($signers);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn($identifyMethods);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);

		return [$file, $signers[0], $fileData, $options];
	}

	public function testLoadLibreSignSignersStillAsksForEmailCodeAfterItWasRequested(): void {
		$file = new File();
		$file->setId(10);

		$signRequest = new SignRequest();
		$signRequest->setId(52);
		$signRequest->setFileId(10);
		$signRequest->setUuid('sign-request-uuid');
		$signRequest->setDisplayName('Signer User');
		$signRequest->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$signRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);

		$identifyEntity = new IdentifyMethod();
		$identifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$identifyEntity->setIdentifierValue('signer@example.com');
		$identifyEntity->setMandatory(1);
		$identifyEntity->setCode('hashed-code');
		$identifyEntity->setIdentifiedAtDate('2026-01-01 00:00:00');

		$identifyMethod = $this->createMock(IIdentifyMethod::class);
		$identifyMethod->method('getEntity')->willReturn($identifyEntity);

		$identifyService = $this->getMockBuilder(IdentifyService::class)
			->disableOriginalConstructor()
			->onlyMethods(['getL10n'])
			->getMock();
		$identifyService->method('getL10n')->willReturn($this->createMock(IL10N::class));
		$emailToken = new EmailToken($identifyService, $this->createStub(TokenService::class));
		$emailToken->enable();

		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getEntity')->willReturn($identifyEntity);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([$emailToken]);

		$options = new FileResponseOptions();
		$options->setSignRequest($signRequest);

		$fileData = new \stdClass();
		$fileData->settings = [
			'canSign' => false,
			'canRequestSign' => false,
			'phoneNumber' => '',
		];

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn([$signRequest]);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('pending');
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			52 => [IdentifyMethodService::IDENTIFY_EMAIL => [$identifyMethod]],
		]);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$emailTokenData = $fileData->signers[0]->signatureMethods['emailToken'];
		$this->assertTrue($emailTokenData['needCode']);
		$this->assertTrue($emailTokenData['hasConfirmCode']);
	}

	#[DataProvider('dataCanSignFollowsTheSigningRules')]
	public function testCanSignFollowsTheSigningRules(SignatureFlow $flow, array $me, ?array $other, bool $expected): void {
		$file = new File();
		$file->setId(10);
		$file->setSignatureFlowEnum($flow);

		$signRequests = [];
		$identifyMethods = [];
		foreach (array_filter([$me, $other]) as $index => $participant) {
			$signRequest = new SignRequest();
			$signRequest->setId(52 + $index);
			$signRequest->setFileId(10);
			$signRequest->setUuid('sign-request-uuid-' . $index);
			$signRequest->setDisplayName('Participant ' . $index);
			$signRequest->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
			$signRequest->setStatusEnum($participant['status']);
			$signRequest->setSigningOrder($participant['order'] ?? 1);
			$signRequest->setParticipantRole(($participant['role'] ?? ParticipantRole::SIGNER)->value);
			if ($participant['status'] === SignRequestStatus::SIGNED) {
				$signRequest->setSigned(new DateTime('2026-01-02T00:00:00Z'));
			}
			$signRequests[] = $signRequest;

			$identifyEntity = new IdentifyMethod();
			$identifyEntity->setId(72 + $index);
			$identifyEntity->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
			$identifyEntity->setIdentifierValue($index === 0 ? 'signer@example.com' : 'other@example.com');
			$identifyEntity->setMandatory(1);
			$identifyMethod = $this->createMock(IIdentifyMethod::class);
			$identifyMethod->method('getEntity')->willReturn($identifyEntity);
			$identifyMethods[52 + $index] = [IdentifyMethodService::IDENTIFY_EMAIL => [$identifyMethod]];
		}

		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([]);

		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('signer-user');
		$currentUser->method('getEMailAddress')->willReturn('signer@example.com');

		$options = new FileResponseOptions();
		$options->setMe($currentUser);

		$fileData = new \stdClass();
		$fileData->settings = [
			'canSign' => false,
			'canRequestSign' => false,
			'phoneNumber' => '',
		];

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn($signRequests);
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('status-text');
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn($identifyMethods);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$this->assertSame($expected, $fileData->settings['canSign']);
	}

	public static function dataCanSignFollowsTheSigningRules(): array {
		$parallel = SignatureFlow::PARALLEL;
		$ordered = SignatureFlow::ORDERED_NUMERIC;
		return [
			'able to sign in a parallel flow' => [$parallel, ['status' => SignRequestStatus::ABLE_TO_SIGN], null, true],
			'rejected' => [$parallel, ['status' => SignRequestStatus::REJECTED], null, false],
			'already signed' => [$parallel, ['status' => SignRequestStatus::SIGNED], null, false],
			'observer' => [$parallel, ['status' => SignRequestStatus::OBSERVING, 'role' => ParticipantRole::OBSERVER], null, false],
			'request still in draft' => [$parallel, ['status' => SignRequestStatus::DRAFT], null, false],
			'waiting for the previous signer' => [
				$ordered,
				['status' => SignRequestStatus::DRAFT, 'order' => 2],
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 1],
				false,
			],
			'able to sign while a previous signer is still pending' => [
				$ordered,
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 2],
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 1],
				false,
			],
			'previous signer signed' => [
				$ordered,
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 2],
				['status' => SignRequestStatus::SIGNED, 'order' => 1],
				true,
			],
			'previous signer rejected and the workflow continues' => [
				$ordered,
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 2],
				['status' => SignRequestStatus::REJECTED, 'order' => 1],
				true,
			],
			'an observer with a lower order does not block the signer' => [
				$ordered,
				['status' => SignRequestStatus::ABLE_TO_SIGN, 'order' => 2],
				['status' => SignRequestStatus::OBSERVING, 'order' => 1, 'role' => ParticipantRole::OBSERVER],
				true,
			],
		];
	}

	/**
	 * @return array{0: File, 1: array<int, array<string, array<IIdentifyMethod>>>}
	 */
	private function fileWithRejectedPendingAndSignedSigners(): array {
		$file = new File();
		$file->setId(10);
		$file->setUserId('requester');

		$signers = [];
		foreach ([[71, 'rejecter', SignRequestStatus::REJECTED], [72, 'pending', SignRequestStatus::ABLE_TO_SIGN], [73, 'done', SignRequestStatus::SIGNED]] as [$id, $uid, $status]) {
			$signRequest = new SignRequest();
			$signRequest->setId($id);
			$signRequest->setFileId(10);
			$signRequest->setUuid('uuid-' . $id);
			$signRequest->setDisplayName($uid);
			$signRequest->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
			$signRequest->setStatusEnum($status);
			if ($status === SignRequestStatus::REJECTED) {
				$signRequest->setRejectedAt(new DateTime('2026-09-13T12:00:00Z'));
				$signRequest->setRejectionComment('Not for me');
			}
			if ($status === SignRequestStatus::SIGNED) {
				$signRequest->setSigned(new DateTime('2026-09-12T12:00:00Z'));
			}
			$signers[] = $signRequest;
		}

		$identifyMethods = [];
		foreach ($signers as $signRequest) {
			$entity = new IdentifyMethod();
			$entity->setId($signRequest->getId() + 100);
			$entity->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
			$entity->setIdentifierValue($signRequest->getDisplayName());
			$identifyMethod = $this->createMock(IIdentifyMethod::class);
			$identifyMethod->method('getEntity')->willReturn($entity);
			$identifyMethods[$signRequest->getId()] = [IdentifyMethodService::IDENTIFY_ACCOUNT => [$identifyMethod]];
		}

		$this->signRequestMapper->method('getByFileId')->with(10)->willReturn($signers);
		$this->identifyMethodService->method('setIsRequest')->willReturnSelf();
		$this->identifyMethodService->method('getIdentifyMethodsFromSignRequestIds')->willReturn($identifyMethods);
		$this->identifyMethodService->method('setCurrentIdentifyMethod')->willReturnSelf();
		$currentIdentifyMethod = $this->createMock(IIdentifyMethod::class);
		$currentIdentifyMethod->method('getSignatureMethods')->willReturn([]);
		$this->identifyMethodService->method('getInstanceOfIdentifyMethod')->willReturn($currentIdentifyMethod);
		$this->userManager->method('get')->willReturn(null);

		return [$file, $identifyMethods];
	}

	private function userNamed(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getEMailAddress')->willReturn($uid . '@example.com');
		return $user;
	}

	/** @return array<int, array{displayStatus: string, status: int|null, statusText: string, rejection: array|null}> */
	private function presentedByIdAfterLoad(?IUser $viewer): array {
		[$file] = $this->fileWithRejectedPendingAndSignedSigners();
		$options = (new FileResponseOptions())->setMe($viewer);
		$fileData = new \stdClass();
		$fileData->settings = ['canSign' => false];

		$this->getService()->loadLibreSignSigners($file, $fileData, $options);

		$byId = [];
		foreach ($fileData->signers as $signer) {
			$byId[$signer->signRequestId] = [
				'displayStatus' => $signer->displayStatus,
				'status' => $signer->status ?? null,
				'statusText' => $signer->statusText,
				'rejection' => $signer->rejection ?? null,
			];
		}
		return $byId;
	}

	/**
	 * Regression #8388: with a private rejection status, an anonymous viewer
	 * or another signer sees every unsigned signer the same way, without the
	 * real status, so the rejecter cannot be told apart. That includes the
	 * pending signer's own entry: knowing they did not reject, a real status
	 * there would tell them who did. Signed signers keep their state.
	 */
	#[DataProvider('viewersWhoMayNotSeeTheRejection')]
	public function testAHiddenRejectionRedactsEveryUnsignedSignerForTheViewer(?string $viewerUid): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');

		$byId = $this->presentedByIdAfterLoad($viewerUid === null ? null : $this->userNamed($viewerUid));

		$this->assertSame(['displayStatus' => 'not_signed', 'status' => null, 'statusText' => 'Not signed', 'rejection' => null], $byId[71]);
		$this->assertSame(['displayStatus' => 'not_signed', 'status' => null, 'statusText' => 'Not signed', 'rejection' => null], $byId[72]);
		$this->assertSame(['displayStatus' => 'signed', 'status' => 2, 'statusText' => 'Signed', 'rejection' => null], $byId[73]);
	}

	public static function viewersWhoMayNotSeeTheRejection(): array {
		return [
			'anonymous' => [null],
			'another authenticated user' => ['someone'],
			'the pending signer' => ['pending'],
		];
	}

	public function testTheRequesterSeesTheRealStateAndTheRejection(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');

		$byId = $this->presentedByIdAfterLoad($this->userNamed('requester'));

		$this->assertSame(['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00', 'comment' => 'Not for me', 'commentPrivate' => false]], $byId[71]);
		$this->assertSame(['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null], $byId[72]);
		$this->assertSame(['displayStatus' => 'signed', 'status' => 2, 'statusText' => 'Signed', 'rejection' => null], $byId[73]);
	}

	public function testTheRejecterSeesTheirOwnRejectionAndNothingIsRedacted(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'requester', commentVisibility: 'requester');

		$byId = $this->presentedByIdAfterLoad($this->userNamed('rejecter'));

		$this->assertSame('rejected', $byId[71]['displayStatus']);
		$this->assertSame(['rejectedAt' => '2026-09-13T12:00:00+00:00', 'comment' => 'Not for me', 'commentPrivate' => false], $byId[71]['rejection']);
		$this->assertSame(['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null], $byId[72]);
	}

	public function testAPublicRejectionStatusIsPresentedAsRejectedToEverybody(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'public', commentVisibility: 'requester');

		$byId = $this->presentedByIdAfterLoad(null);

		$this->assertSame(['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00']], $byId[71]);
		$this->assertSame(['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null], $byId[72]);
	}

	/**
	 * A rejection shared with the participants reaches the other signers,
	 * comment included when that is shared too, while anybody outside the
	 * workflow still cannot tell who rejected.
	 */
	public function testARejectionSharedWithTheParticipantsReachesTheOtherSigners(): void {
		$this->rejectionPolicy = SignatureRejectionPolicyConfig::fromValues(enabled: true, commentMode: 'optional', visibility: 'participants', commentVisibility: 'participants');

		$byId = $this->presentedByIdAfterLoad($this->userNamed('pending'));

		$this->assertSame(['displayStatus' => 'rejected', 'status' => 3, 'statusText' => 'Rejected', 'rejection' => ['rejectedAt' => '2026-09-13T12:00:00+00:00', 'comment' => 'Not for me', 'commentPrivate' => false]], $byId[71]);
		$this->assertSame(['displayStatus' => 'ready_to_sign', 'status' => 1, 'statusText' => 'Ready to sign', 'rejection' => null], $byId[72]);

		foreach ([null, $this->userNamed('someone')] as $outsider) {
			$byId = $this->presentedByIdAfterLoad($outsider);
			$this->assertSame(['displayStatus' => 'not_signed', 'status' => null, 'statusText' => 'Not signed', 'rejection' => null], $byId[71]);
			$this->assertSame(['displayStatus' => 'not_signed', 'status' => null, 'statusText' => 'Not signed', 'rejection' => null], $byId[72]);
		}
	}

	#[DataProvider('dataLoadSignersFromCertData')]
	public function testLoadSignersFromCertData(array $certData, string $host, string $resolveUidReturn, array $expected): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('status-text');
		$this->identifyMethodService->method('resolveUid')->willReturn($resolveUidReturn);

		$fileData = new \stdClass();

		$this->getService()->loadSignersFromCertData($fileData, $certData, $host);

		$this->assertTrue(isset($fileData->signers), 'signers not set');
		$this->assertIsArray($fileData->signers);
		foreach ($expected as $index => $checks) {
			$this->assertArrayHasKey($index, $fileData->signers);
			$signer = $fileData->signers[$index];

			if (isset($checks['status'])) {
				$this->assertEquals($checks['status'], $signer->status);
			}
			if (isset($checks['statusText'])) {
				$this->assertEquals($checks['statusText'], $signer->statusText);
			}
			if (isset($checks['uid'])) {
				$this->assertEquals($checks['uid'], $signer->uid);
			}
			if (isset($checks['displayName'])) {
				$this->assertEquals($checks['displayName'], $signer->displayName);
			}
			if (isset($checks['signed'])) {
				$this->assertEquals($checks['signed'], $signer->signed);
			}
			if (isset($checks['timestamp_genTime'])) {
				$this->assertEquals($checks['timestamp_genTime'], $signer->timestamp['genTime']);
			}
			if (isset($checks['chain_displayName'])) {
				$this->assertEquals($checks['chain_displayName'], $signer->chain[0]['displayName']);
			}
			if (isset($checks['chain_valid_from'])) {
				$this->assertEquals($checks['chain_valid_from'], $signer->chain[0]['valid_from']);
			}
			if (isset($checks['chain_valid_to'])) {
				$this->assertEquals($checks['chain_valid_to'], $signer->chain[0]['valid_to']);
			}
		}
	}

	public static function dataLoadSignersFromCertData(): array {
		return [
			'chain with numeric timestamps' => [
				[
					[
						'chain' => [
							[
								'name' => 'CA Root',
								'subject' => ['CN' => 'CA Root CN'],
								'validFrom_time_t' => 1609459200, // 2021-01-01
								'validTo_time_t' => 1640995200,   // 2022-01-01
							],
						],
					],
				],
				'example.com',
				'cert:resolved',
				[
					0 => [
						'status' => 2,
						'statusText' => 'status-text',
						'uid' => 'cert:resolved',
						'displayName' => 'CA Root',
						'chain_displayName' => 'CA Root',
						'chain_valid_from' => (new DateTime('@1609459200', new \DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
						'chain_valid_to' => (new DateTime('@1640995200', new \DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
					],
				],
			],
			'timestamp and signingTime as DateTime plus explicit uid' => [
				[
					[
						'timestamp' => ['genTime' => new DateTime('2023-01-01T12:00:00Z')],
						'signingTime' => new DateTime('2023-02-02T10:00:00Z'),
						'chain' => [ [ 'subject' => ['CN' => 'User CN'] ] ],
						'uid' => 'explicit:uid',
					],
				],
				'example.org',
				'should-not-be-used',
				[
					0 => [
						'status' => 2,
						'statusText' => 'status-text',
						'uid' => 'explicit:uid',
						'displayName' => 'User CN',
						'signed' => (new DateTime('2023-02-02T10:00:00Z'))->format(DateTimeInterface::ATOM),
						'timestamp_genTime' => (new DateTime('2023-01-01T12:00:00Z'))->format(DateTimeInterface::ATOM),
						'chain_displayName' => 'User CN',
					],
				],
			],
			'LibreSign certificate with isLibreSignRootCA flag' => [
				[
					[
						'chain' => [
							[
								'isLibreSignRootCA' => true,
								'name' => '/C=BR/UID=account:admin/CN=admin',
								'subject' => [
									'C' => 'BR',
									'UID' => 'account:admin',
									'CN' => 'admin',
								],
								'issuer' => ['CN' => 'LibreSign'],
								'hash' => 'abc123',
								'version' => 2,
							],
						],
						'signingTime' => new DateTime('2026-01-28T19:56:57Z'),
					],
				],
				'example.com',
				'not-called-for-libresign',
				[
					0 => [
						'status' => 2,
						'statusText' => 'status-text',
						'uid' => 'account:admin',
						'displayName' => 'admin',
					],
				],
			],
		];
	}

	public function testLoadSignersFromCertDataMatchesExistingSigner(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('status-text');
		$this->identifyMethodService->method('resolveUid')->willReturn('account:admin');

		$fileData = new \stdClass();
		$fileData->signers = [];
		$fileData->signers[0] = (object)[
			'uid' => 'account:admin',
			'displayName' => 'admin',
			'email' => '',
		];
		$fileData->signers[1] = (object)[
			'uid' => 'account:leon',
			'displayName' => 'Leon Green',
			'email' => 'leon@example.com',
		];

		$certData = [
			[
				'chain' => [
					[
						'name' => 'Admin Cert',
						'subject' => ['CN' => 'admin'],
					],
				],
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertCount(2, $fileData->signers);
		$this->assertSame('admin', $fileData->signers[0]->displayName);
		$this->assertSame('Admin Cert', $fileData->signers[0]->chain[0]['displayName']);
		$this->assertObjectNotHasProperty('chain', $fileData->signers[1]);
	}

	public function testLoadSignersFromCertDataDeduplicatesByUid(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('status-text');
		$this->identifyMethodService->method('resolveUid')->willReturn('account:admin');

		$fileData = new \stdClass();
		$certData = [
			[
				'chain' => [
					[
						'name' => '/C=BR/UID=account:admin/CN=admin',
						'subject' => ['CN' => 'admin'],
					],
				],
				'signingTime' => new DateTime('2023-02-02T10:00:00Z'),
			],
			[
				'chain' => [
					[
						'name' => '/C=BR/UID=account:admin/CN=admin',
						'subject' => ['CN' => 'admin'],
					],
				],
				'signingTime' => new DateTime('2023-02-03T10:00:00Z'),
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertCount(1, $fileData->signers);
		$this->assertSame('account:admin', $fileData->signers[0]->uid);
	}

	public function testLoadSignersFromCertDataUsesUserDisplayNameForAccountUid(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('status-text');
		$this->identifyMethodService->method('resolveUid')->willReturn('account:admin');

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getDisplayName')->willReturn('Admin Display');
		$this->userManager->method('get')->with('admin')->willReturn($user);

		$fileData = new \stdClass();
		$certData = [
			[
				'chain' => [
					[
						'name' => '/C=BR/UID=account:admin/CN=admin',
						'subject' => ['CN' => 'admin'],
					],
				],
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertSame('Admin Display', $fileData->signers[0]->displayName);
		$this->assertSame('account:admin', $fileData->signers[0]->uid);
	}

	public function testLoadSignersFromCertDataMatchesLibreSignSignerByUid(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->expects($this->never())->method('resolveUid');

		$fileData = new \stdClass();
		$fileData->signers = [
			(object)[
				'uid' => 'account:admin',
				'displayName' => 'Admin User',
				'signRequestId' => 52,
			],
		];

		$certData = [
			[
				'chain' => [
					[
						'isLibreSignRootCA' => true,
						'name' => '/C=BR/UID=account:admin/CN=admin',
						'subject' => [
							'C' => 'BR',
							'UID' => 'account:admin',
							'CN' => 'admin',
						],
						'issuer' => ['CN' => 'LibreSign'],
						'hash' => 'abc123',
						'version' => 2,
					],
				],
				'signingTime' => new DateTime('2026-01-28T19:56:57Z'),
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertCount(1, $fileData->signers);
		$signer = $fileData->signers[0];
		$this->assertSame('Admin User', $signer->displayName);
		$this->assertSame('account:admin', $signer->uid);
		$this->assertTrue(isset($signer->chain));
		$this->assertTrue(isset($signer->name));
	}

	public function testLoadSignersFromCertDataDoesNotAppendUnmatchedTsaEntryWhenContractSignersExist(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->method('resolveUid')->willReturn('email:external@example.com');

		$fileData = new \stdClass();
		$fileData->signers = [
			(object)[
				'signRequestId' => 638,
				'uid' => 'whatsapp:+5521976887906',
				'displayName' => 'Daiane Alves',
			],
		];

		$certData = [
			[
				'chain' => [
					[
						'subject' => [
							'UID' => 'whatsapp:+5521976887906',
							'CN' => 'Daiane Alves',
						],
					],
				],
				'signingTime' => new DateTime('2026-04-25T18:36:27Z'),
			],
			[
				'status' => 2,
				'statusText' => 'Signed',
				'timestamp' => [
					'genTime' => new DateTime('2026-04-25T18:36:28Z'),
				],
				'chain' => [
					[
						'subject' => [
							'CN' => 'www.freetsa.org',
						],
					],
				],
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertCount(1, $fileData->signers);
		$this->assertSame(638, $fileData->signers[0]->signRequestId);
		$this->assertSame('Daiane Alves', $fileData->signers[0]->displayName);
		$this->assertArrayHasKey('timestamp', (array)$fileData->signers[0]);
		$this->assertSame('2026-04-25T18:36:28+00:00', $fileData->signers[0]->timestamp['genTime']);
		$this->assertObjectNotHasProperty('tsa', $fileData);
	}

	public function testLoadSignersFromCertDataDoesNotExportTopLevelTsaWithoutTimestamp(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->method('resolveUid')->willReturn('email:signer@example.com');

		$fileData = new \stdClass();

		$certData = [
			[
				'chain' => [
					[
						'subject' => [
							'CN' => 'Signer CN',
						],
					],
				],
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$this->assertObjectNotHasProperty('tsa', $fileData);
	}

	public function testLoadSignersFromCertDataPreventsDuplicateFormattedDates(): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->expects($this->never())->method('resolveUid');

		$fileData = new \stdClass();

		$certData = [
			[
				'signingTime' => new DateTime('2026-01-28T23:58:51Z'),
				'chain' => [
					[
						'name' => '/C=BR/ST=RJ/L=Rio de Janeiro/O=LibreCode/OU=Libresign, libresign-ca-id:g0sm1ngk87_g:29_e:o/UID=email:leon@example.com/CN=Leon Green (leon@example.com)',
						'subject' => [
							'C' => 'BR',
							'ST' => 'RJ',
							'L' => 'Rio de Janeiro',
							'O' => 'LibreCode',
							'OU' => ['Libresign', 'libresign-ca-id:g0sm1ngk87_g:29_e:o'],
							'UID' => 'email:leon@example.com',
							'CN' => 'Leon Green (leon@example.com)',
						],
						'hash' => '97f8c8c6',
						'issuer' => [
							'C' => 'BR',
							'ST' => 'RJ',
							'L' => 'Rio de Janeiro',
							'O' => 'LibreCode',
							'OU' => ['Libresign', 'libresign-ca-id:g0sm1ngk87_g:29_e:o'],
							'CN' => 'LibreSign',
						],
						'version' => 2,
						'serialNumber' => '3953192966914338552',
						'serialNumberHex' => '36DC900EF9806EF8',
						'validFrom' => '260128235851Z',
						'validTo' => '260129235851Z',
						'validFrom_time_t' => 1769644731,
						'validTo_time_t' => 1769731131,
						'signatureTypeSN' => 'RSA-SHA256',
						'signatureTypeLN' => 'sha256WithRSAEncryption',
						'signatureTypeNID' => 668,
						'purposes' => [
							'1' => [true, false, 'sslclient'],
							'2' => [false, false, 'sslserver'],
						],
						'extensions' => [
							'basicConstraints' => 'CA:FALSE',
							'keyUsage' => 'Digital Signature, Non Repudiation, Key Encipherment',
						],
						// Backend already formatted these dates - this is the problem!
						'valid_from' => 'January 28, 2026, 11:58:51 PM',
						'valid_to' => 'January 29, 2026, 11:58:51 PM',
						'crl_urls' => ['http://localhost/index.php/apps/libresign/crl/libresign_g0sm1ngk87_29_o.crl'],
						'crl_validation' => CrlValidationStatus::REVOKED,
						'crl_revoked_at' => '2026-01-28T23:58:53+00:00',
						'signature_validation' => ['id' => 1, 'label' => 'Signature is valid.'],
						'isLibreSignRootCA' => true,
					],
				],
				'docmdp' => [
					'level' => 0,
					'label' => 'No certification',
					'isCertifying' => false,
				],
				'docmdp_validation' => 'DocMDP warning message',
			],
		];

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'localhost');

		$this->assertCount(1, $fileData->signers);
		$signer = $fileData->signers[0];

		// Chain should have ISO formatted dates
		$this->assertSame('2026-01-28T23:58:51+00:00', $signer->chain[0]['valid_from']);
		$this->assertSame('2026-01-29T23:58:51+00:00', $signer->chain[0]['valid_to']);

		// Root level should expose the ISO UTC validity dates (from validFrom/validTo_time_t) so the
		// validation UI and the SignerDetail API contract can read them from a stable location. The
		// locale-formatted backend strings (e.g. 'January 28, 2026, 11:58:51 PM') must NOT leak here,
		// but the ISO form IS promoted.
		$this->assertSame('2026-01-28T23:58:51+00:00', $signer->valid_from);
		$this->assertSame('2026-01-29T23:58:51+00:00', $signer->valid_to);

		// Also verify other technical fields are not duplicated
		$this->assertObjectNotHasProperty('validFrom_time_t', $signer);
		$this->assertObjectNotHasProperty('validTo_time_t', $signer);
		$this->assertObjectNotHasProperty('purposes', $signer);
		$this->assertObjectNotHasProperty('extensions', $signer);
		$this->assertObjectNotHasProperty('version', $signer);
		$this->assertObjectNotHasProperty('signatureTypeNID', $signer);
		$this->assertObjectNotHasProperty('signatureTypeLN', $signer);

		// But essential fields should be present
		$this->assertSame('97f8c8c6', $signer->hash);
		$this->assertSame('email:leon@example.com', $signer->uid);
		$this->assertSame('2026-01-28T23:58:51+00:00', $signer->signed);
		$this->assertSame('DocMDP warning message', $signer->docmdp_validation);
	}

	#[DataProvider('dataLoadSignersFromCertDataEdgeCases')]
	public function testLoadSignersFromCertDataEdgeCases(
		?array $existingSigners,
		array $certData,
		string $description,
		array $assertions,
	): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->expects($this->never())->method('resolveUid');

		$fileData = new \stdClass();
		if ($existingSigners !== null) {
			$fileData->signers = $existingSigners;
		}

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'localhost');

		foreach ($assertions as $assertion) {
			$assertion($fileData->signers);
		}
	}

	public static function dataLoadSignersFromCertDataEdgeCases(): array {
		return [
			'LibreSign UID without prefix' => [
				null,
				[
					[
						'chain' => [
							[
								'isLibreSignRootCA' => true,
								'name' => '/C=BR/UID=admin/CN=admin',
								'subject' => [
									'C' => 'BR',
									'UID' => 'admin',  // No prefix
									'CN' => 'admin',
								],
								'issuer' => ['CN' => 'LibreSign'],
								'hash' => 'abc123',
							],
						],
						'signingTime' => new DateTime('2026-01-28T19:56:57Z'),
					],
				],
				'UID without prefix should have account: added',
				[
					function (array $signers): void {
						assert(isset($signers[0]), 'signer should exist');
						\PHPUnit\Framework\Assert::assertSame('account:admin', $signers[0]->uid, "uid should be 'account:admin', got {$signers[0]->uid}");
					},
				],
			],
			'chain with multiple certificates' => [
				null,
				[
					[
						'chain' => [
							[
								'name' => 'End-Entity Cert',
								'subject' => [
									'CN' => 'User',
									'UID' => 'email:user@example.com',
								],
								'hash' => 'endentity123',
								'serialNumber' => '111',
								'isLibreSignRootCA' => true,
								'crl_validation' => CrlValidationStatus::VALID,
								'validFrom_time_t' => 1609459200,  // 2021-01-01
								'validTo_time_t' => 1640995200,    // 2022-01-01
							],
							[
								'name' => 'CA Cert',
								'subject' => ['CN' => 'LibreSign'],
								'hash' => 'cacert456',
								'serialNumber' => '222',
								'validFrom_time_t' => 1577836800,  // 2020-01-01
								'validTo_time_t' => 1672531200,    // 2023-01-01
							],
						],
						'signingTime' => new DateTime('2026-01-28T19:56:57Z'),
					],
				],
				'only end-entity (chain[0]) fields should enrich root',
				[
					function (array $signers): void {
						$signer = $signers[0];
						\PHPUnit\Framework\Assert::assertSame('endentity123', $signer->hash, 'root hash should be from chain[0]');
						\PHPUnit\Framework\Assert::assertSame('111', $signer->serialNumber, 'root serialNumber should be from chain[0]');
						\PHPUnit\Framework\Assert::assertSame(CrlValidationStatus::VALID, $signer->crl_validation, 'root crl_validation should be from chain[0]');
						\PHPUnit\Framework\Assert::assertSame('cacert456', $signer->chain[1]['hash'], 'chain[1] should retain its hash');
						\PHPUnit\Framework\Assert::assertSame('222', $signer->chain[1]['serialNumber'], 'chain[1] should retain its serialNumber');
					},
					function (array $signers): void {
						$signer = $signers[0];
						\PHPUnit\Framework\Assert::assertSame('2021-01-01T00:00:00+00:00', $signer->chain[0]['valid_from'], 'chain[0] valid_from should be ISO');
						\PHPUnit\Framework\Assert::assertSame('2022-01-01T00:00:00+00:00', $signer->chain[0]['valid_to'], 'chain[0] valid_to should be ISO');
						\PHPUnit\Framework\Assert::assertSame('2020-01-01T00:00:00+00:00', $signer->chain[1]['valid_from'], 'chain[1] valid_from should be ISO');
						\PHPUnit\Framework\Assert::assertSame('2023-01-01T00:00:00+00:00', $signer->chain[1]['valid_to'], 'chain[1] valid_to should be ISO');
					},
				],
			],
			'does not overwrite existing fields' => [
				[
					(object)[
						'hash' => 'existing_hash',
						'uid' => 'email:user@example.com',
						'displayName' => 'Existing User',
					],
				],
				[
					[
						'chain' => [
							[
								'isLibreSignRootCA' => true,
								'name' => '/C=BR/UID=email:user@example.com/CN=User',
								'subject' => [
									'UID' => 'email:user@example.com',
									'CN' => 'User',
								],
								'hash' => 'new_hash_from_cert',
								'serialNumber' => '123',
								'issuer' => ['CN' => 'LibreSign'],
							],
						],
						'signingTime' => new DateTime('2026-01-28T19:56:57Z'),
					],
				],
				'should match by uid and not overwrite existing fields',
				[
					function (array $signers): void {
						\PHPUnit\Framework\Assert::assertCount(1, $signers, 'should match existing signer');
						$signer = $signers[0];
						\PHPUnit\Framework\Assert::assertSame('existing_hash', $signer->hash, 'existing hash should NOT be overwritten');
						\PHPUnit\Framework\Assert::assertSame('123', $signer->serialNumber, 'new serialNumber should be added');
						\PHPUnit\Framework\Assert::assertSame('Existing User', $signer->displayName, 'displayName should be preserved');
					},
				],
			],
		];
	}

	#[DataProvider('dataExternalCertificateMatchingRules')]
	public function testExternalCertificateMatchingRules(
		?object $existingSigner,
		array $certData,
		bool $expectsNewSigner,
		string $expectedMatchedUid,
	): void {
		$this->signRequestMapper->method('getTextOfSignerStatus')->willReturn('Signed');
		$this->identifyMethodService->method('resolveUid')->willReturn('email:external@example.com');

		$fileData = new \stdClass();
		if ($existingSigner) {
			$fileData->signers = [$existingSigner];
		} else {
			$fileData->signers = [];
		}

		$this->getService()->loadSignersFromCertData($fileData, $certData, 'example.com');

		$initialCount = $existingSigner ? 1 : 0;
		$expectedCount = $expectsNewSigner ? $initialCount + 1 : $initialCount;
		$this->assertCount($expectedCount, $fileData->signers);

		if (!$expectsNewSigner && $expectedMatchedUid) {
			$this->assertSame($expectedMatchedUid, $fileData->signers[0]->uid);
		} elseif ($expectsNewSigner && $expectedMatchedUid) {
			$foundNewSigner = false;
			foreach ($fileData->signers as $signer) {
				if ($signer->uid === $expectedMatchedUid) {
					$foundNewSigner = true;
					break;
				}
			}
			$this->assertTrue($foundNewSigner, "Expected to find signer with uid '{$expectedMatchedUid}'");
		}
	}

	public static function dataExternalCertificateMatchingRules(): array {
		return [
			'match by serialNumber (primary rule)' => [
				(object)[
					'uid' => 'external:john',
					'metadata' => ['certificate_info' => ['serialNumber' => '111111']],
				],
				[[
					'chain' => [['subject' => ['CN' => 'John'], 'serialNumber' => '111111', 'serialNumberHex' => 'DIFFERENT', 'hash' => 'different_hash']],
					'signingTime' => new DateTime(),
				]],
				false,
				'external:john',
			],
			'match by serialNumberHex when serialNumber differs' => [
				(object)[
					'uid' => 'external:jane',
					'metadata' => ['certificate_info' => ['serialNumberHex' => 'ABCDEF']],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Jane'], 'serialNumber' => '999999', 'serialNumberHex' => 'ABCDEF', 'hash' => 'different_hash']],
					'signingTime' => new DateTime(),
				]],
				false,
				'external:jane',
			],
			'match by hash as last resort' => [
				(object)[
					'uid' => 'external:bob',
					'metadata' => ['certificate_info' => ['hash' => 'final_hash']],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Bob'], 'hash' => 'final_hash']],
					'signingTime' => new DateTime(),
				]],
				false,
				'external:bob',
			],
			'no match: metadata is null' => [
				(object)[
					'uid' => 'old:signer',
					'metadata' => null,
				],
				[[
					'chain' => [['subject' => ['CN' => 'New'], 'serialNumber' => '111111']],
					'signingTime' => new DateTime(),
				]],
				true,
				'email:external@example.com',
			],
			'no match: metadata certificate_info is empty' => [
				(object)[
					'uid' => 'old:signer2',
					'metadata' => ['certificate_info' => []],
				],
				[[
					'chain' => [['subject' => ['CN' => 'New'], 'serialNumber' => '222222']],
					'signingTime' => new DateTime(),
				]],
				true,
				'email:external@example.com',
			],
			'no match: cert has no identifiers (serialNumber, serialNumberHex, hash)' => [
				(object)[
					'uid' => 'external:alice',
					'metadata' => ['certificate_info' => ['serialNumber' => '333333']],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Alice']]],
					'signingTime' => new DateTime(),
				]],
				true,
				'email:external@example.com',
			],
			'no match: identifiers differ across all fields' => [
				(object)[
					'uid' => 'external:charlie',
					'metadata' => ['certificate_info' => [
						'serialNumber' => '111111',
						'serialNumberHex' => 'AAAAAA',
						'hash' => 'hash_a',
					]],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Charlie'], 'serialNumber' => '222222', 'serialNumberHex' => 'BBBBBB', 'hash' => 'hash_b']],
					'signingTime' => new DateTime(),
				]],
				true,
				'email:external@example.com',
			],
			'match with multiple fields succeeds on first match' => [
				(object)[
					'uid' => 'external:diana',
					'metadata' => ['certificate_info' => [
						'serialNumber' => '444444',
						'serialNumberHex' => 'CCCCCC',
						'hash' => 'matching_hash',
					]],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Diana'], 'serialNumber' => '444444', 'serialNumberHex' => 'CCCCCC', 'hash' => 'matching_hash']],
					'signingTime' => new DateTime(),
				]],
				false,
				'external:diana',
			],
			'match preserves existing signer properties' => [
				(object)[
					'uid' => 'external:eve',
					'displayName' => 'Eve Smith',
					'hash' => 'old_hash',
					'metadata' => ['certificate_info' => ['serialNumber' => '555555']],
				],
				[[
					'chain' => [['subject' => ['CN' => 'Eve'], 'serialNumber' => '555555', 'hash' => 'new_hash_from_pdf']],
					'signingTime' => new DateTime(),
				]],
				false,
				'external:eve',
			],
		];
	}
}
