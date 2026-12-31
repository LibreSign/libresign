<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class AuthorizationTest extends AppDataTestCase {
	use SignRequestFixtures;

	private const string SIGNING_CODE = '481516';

	private Authorization $authorization;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->enableExternalSigningIdentification();
		Server::get(IUserSession::class)->setUser(null);
		Server::get(ISession::class)->remove('identify_method_id');
		$this->authorization = Server::get(Authorization::class);
		self::assertTrue(Server::get(ExperimentalFeaturesService::class)->isEnabled());
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->restoreReplacedConfiguration();
		} finally {
			parent::tearDown();
		}
	}

	public function testGuestWithTheSigningCodeOfThisRequestIsAuthorized(): void {
		$signRequest = $this->emailSignRequest('guest-one@example.org', self::SIGNING_CODE);

		$authorized = $this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-one@example.org', self::SIGNING_CODE);

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
		self::assertSame('sign-request:' . $signRequest->getId(), $authorized->actorId);
	}

	public function testGuestWithoutAnApprovedIdentificationDocumentIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-without-document@example.org', self::SIGNING_CODE);
		$files = Server::get(FileMapper::class);
		$file = $files->getById($signRequest->getFileId());
		$metadata = $file->getMetadata() ?? [];
		$metadata['policy_snapshot'][IdentificationDocumentsPolicy::KEY] = ['effectiveValue' => ['enabled' => true, 'approvers' => ['admin']]];
		$file->setMetadata($metadata);
		$files->update($file);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-without-document@example.org', self::SIGNING_CODE);
	}

	public function testRejectedIdentificationDocumentIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-on-rejected-document@example.org', self::SIGNING_CODE);
		$identificationDocuments = Server::get(IdDocsMapper::class);
		$identificationDocument = $identificationDocuments->save((int)$signRequest->getFileId(), null, $this->requestOwnerId, 'IDENTIFICATION');
		self::assertTrue($identificationDocuments->rejectIfPending($identificationDocument, 'admin', 'Unreadable document', new \DateTime()));

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-on-rejected-document@example.org', self::SIGNING_CODE);
	}

	public function testGuestWhoRejectedTheDocumentIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-who-rejected@example.org', self::SIGNING_CODE);
		$signRequest->setStatusEnum(SignRequestStatus::REJECTED);
		Server::get(SignRequestMapper::class)->update($signRequest);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-who-rejected@example.org', self::SIGNING_CODE);
	}

	#[DataProvider('authorizationModes')]
	public function testADocumentThatCanNoLongerBeSignedIsDenied(bool $inspecting): void {
		$signRequest = $this->emailSignRequest('guest-on-draft-document@example.org', self::SIGNING_CODE);
		$files = Server::get(FileMapper::class);
		$file = $files->getById($signRequest->getFileId());
		$file->setStatus(FileStatus::DRAFT->value);
		$files->update($file);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$inspecting
			? $this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-on-draft-document@example.org', self::SIGNING_CODE)
			: $this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-on-draft-document@example.org', self::SIGNING_CODE);
	}

	/** @return array<string, array{bool}> */
	public static function authorizationModes(): array {
		return ['signing' => [false], 'inspecting' => [true]];
	}

	public function testGuestWithAWrongSigningCodeIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-two@example.org', self::SIGNING_CODE);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-two@example.org', '000000');
	}

	public function testSigningCodeOfAnotherRequestDoesNotAuthorizeThisRequest(): void {
		$this->emailSignRequest('guest-three@example.org', self::SIGNING_CODE);
		$target = $this->emailSignRequest('guest-three@example.org', '271828');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($target->getUuid(), 'emailToken', 'guest-three@example.org', self::SIGNING_CODE);
	}

	public function testIdentityNotBoundToThisRequestIsDenied(): void {
		$this->emailSignRequest('guest-four@example.org', self::SIGNING_CODE);
		$target = $this->emailSignRequest('guest-seven@example.org', '271828');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($target->getUuid(), 'emailToken', 'guest-four@example.org', self::SIGNING_CODE);
	}

	public function testGuestWhoseCodeWasNeverSentIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-five@example.org', null);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-five@example.org', self::SIGNING_CODE);
	}

	public function testGuestWhoDidNotCompleteIdentificationIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-six@example.org', self::SIGNING_CODE, identified: false);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-six@example.org', self::SIGNING_CODE);
	}

	public function testAuthenticatedSignerOfThisRequestIsAuthorized(): void {
		$signer = $this->account('external-signing-alice');
		$signRequest = $this->accountSignRequest('external-signing-alice');
		Server::get(IUserSession::class)->setUser($signer);

		$authorized = $this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'external-signing-alice');

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
	}

	public function testAnotherAuthenticatedAccountIsDenied(): void {
		$this->account('external-signing-alice');
		$signRequest = $this->accountSignRequest('external-signing-alice');
		Server::get(IUserSession::class)->setUser($this->account('external-signing-bob'));

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'external-signing-alice');
	}

	public function testAccountSignerInvitedByTheirUniqueEmailIsAuthorized(): void {
		$signer = $this->accountWithEmail('external-signing-unique-email', 'unique-signer@example.org');
		$signRequest = $this->accountSignRequest('unique-signer@example.org');
		Server::get(IUserSession::class)->setUser($signer);

		$authorized = $this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'unique-signer@example.org');

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
	}

	public function testAnotherAccountIsDeniedWhenTheSignerWasInvitedByEmail(): void {
		$this->accountWithEmail('external-signing-invited', 'invited-signer@example.org');
		$signRequest = $this->accountSignRequest('invited-signer@example.org');
		Server::get(IUserSession::class)->setUser($this->accountWithEmail('external-signing-other', 'other-signer@example.org'));

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'invited-signer@example.org');
	}

	public function testAccountInvitedByAnEmailThatBecameSharedIsDenied(): void {
		$signer = $this->accountWithEmail('external-signing-first-owner', 'shared-signer@example.org');
		$signRequest = $this->accountSignRequest('shared-signer@example.org');
		$this->accountWithEmail('external-signing-second-owner', 'shared-signer@example.org');
		Server::get(IUserSession::class)->setUser($signer);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'shared-signer@example.org');
	}

	public function testAccountWhoseEmailIsTheUidOfTheSignerIsDenied(): void {
		$this->account('uid-signer@example.org');
		$signRequest = $this->accountSignRequest('uid-signer@example.org');
		Server::get(IUserSession::class)->setUser($this->accountWithEmail('external-signing-same-email', 'uid-signer@example.org'));

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'uid-signer@example.org');
	}

	public function testGuestCannotUseTheAccountIdentityOfTheSigner(): void {
		$this->account('external-signing-alice');
		$signRequest = $this->accountSignRequest('external-signing-alice');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'external-signing-alice', self::SIGNING_CODE);
	}

	public function testGuestCannotUseClickToSignWithOnlyTheDocumentLink(): void {
		$signRequest = $this->emailSignRequest('guest-eight@example.org', self::SIGNING_CODE);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'clickToSign', 'guest-eight@example.org', self::SIGNING_CODE);
	}

	public function testLocalCertificatePasswordNeverAuthorizesExternalSigning(): void {
		$signer = $this->account('external-signing-alice');
		$signRequest = $this->accountSignRequest('external-signing-alice');
		Server::get(IUserSession::class)->setUser($signer);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'password', 'external-signing-alice', 'certificate-password');
	}

	public function testSignatureMethodNotEnabledForTheSignerIsDenied(): void {
		$signRequest = $this->emailSignRequest('guest-nine@example.org', self::SIGNING_CODE);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorize($signRequest->getUuid(), 'smsToken', 'guest-nine@example.org', self::SIGNING_CODE);
	}

	public function testInspectingAGuestDoesNotRecordTheIdentificationAgain(): void {
		$signRequest = $this->emailSignRequest('guest-inspected@example.org', self::SIGNING_CODE);
		$identifiedAt = $this->backdateIdentification($signRequest);

		$authorized = $this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-inspected@example.org', self::SIGNING_CODE);

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
		self::assertSame($identifiedAt, $this->identifiedAt($signRequest));
		self::assertNull(Server::get(SessionService::class)->getIdentifyMethodId());
	}

	public function testInspectingAnAuthenticatedSignerDoesNotRecordTheIdentificationAgain(): void {
		$signer = $this->account('external-signing-inspected');
		$signRequest = $this->accountSignRequest('external-signing-inspected');
		$identifiedAt = $this->backdateIdentification($signRequest);
		Server::get(IUserSession::class)->setUser($signer);

		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'clickToSign', 'external-signing-inspected');

		self::assertSame($identifiedAt, $this->identifiedAt($signRequest));
		self::assertNull(Server::get(SessionService::class)->getIdentifyMethodId());
	}

	public function testInspectionChecksEveryIdentificationFactorOfTheRequest(): void {
		$this->account('external-signing-second-factor')->setSystemEMailAddress('guest-with-account-factor@example.org');
		$signRequest = $this->emailAndAccountSignRequest('guest-with-account-factor@example.org', self::SIGNING_CODE, 'external-signing-second-factor');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-with-account-factor@example.org', self::SIGNING_CODE);
	}

	public function testInspectionDoesNotAskForTheCodeOfAnotherFactor(): void {
		$signer = $this->account('external-signing-account-bound');
		$signer->setSystemEMailAddress('account-bound@example.org');
		$signRequest = $this->emailAndAccountSignRequest('account-bound@example.org', self::SIGNING_CODE, 'external-signing-account-bound');
		Server::get(IUserSession::class)->setUser($signer);

		$authorized = $this->authorization->authorizeToInspect($signRequest->getUuid(), 'clickToSign', 'external-signing-account-bound');

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
	}

	public function testInspectionAcceptsAnAccountSignerWhoWasNotIdentifiedYetWithoutRecordingIt(): void {
		$signer = $this->account('external-signing-not-identified');
		$signRequest = $this->accountSignRequest('external-signing-not-identified', identified: false);
		Server::get(IUserSession::class)->setUser($signer);

		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'clickToSign', 'external-signing-not-identified');

		self::assertSame('', $this->identifiedAt($signRequest));
		self::assertNull(Server::get(SessionService::class)->getIdentifyMethodId());
	}

	public function testSigningStillRecordsTheIdentification(): void {
		$signRequest = $this->emailSignRequest('guest-signing@example.org', self::SIGNING_CODE);
		$identifiedAt = $this->backdateIdentification($signRequest);

		$this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-signing@example.org', self::SIGNING_CODE);

		self::assertNotSame($identifiedAt, $this->identifiedAt($signRequest));
	}

	public function testInspectionStillDeniesAWrongSigningCode(): void {
		$signRequest = $this->emailSignRequest('guest-inspected-wrong@example.org', self::SIGNING_CODE);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-inspected-wrong@example.org', '000000');
	}

	public function testInspectionStillDeniesAGuestWhoDidNotCompleteIdentification(): void {
		$signRequest = $this->emailSignRequest('guest-inspected-unidentified@example.org', self::SIGNING_CODE, identified: false);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-inspected-unidentified@example.org', self::SIGNING_CODE);
	}

	public function testOnlyAStatusInspectionAcceptsASignerWhoAlreadySigned(): void {
		$signRequest = $this->emailSignRequest('guest-who-signed@example.org', self::SIGNING_CODE);
		$signRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$signRequest->setSigned(new \DateTime());
		Server::get(SignRequestMapper::class)->update($signRequest);

		$authorized = $this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-who-signed@example.org', self::SIGNING_CODE, allowCompleted: true);
		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());

		foreach ([
			fn (): \OCA\Libresign\Service\Signing\External\AuthorizedRequest => $this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-who-signed@example.org', self::SIGNING_CODE),
			fn (): \OCA\Libresign\Service\Signing\External\AuthorizedRequest => $this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-who-signed@example.org', self::SIGNING_CODE),
		] as $authorizeWithoutStatus) {
			try {
				$authorizeWithoutStatus();
				self::fail('A signer who already signed must not be authorized to sign or discover again');
			} catch (ExternalSigningAccessDeniedException) {
			}
		}
	}

	public function testAStatusInspectionOfASignerWhoAlreadySignedStillChecksTheSigningCode(): void {
		$signRequest = $this->emailSignRequest('guest-who-signed-wrong@example.org', self::SIGNING_CODE);
		$signRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$signRequest->setSigned(new \DateTime());
		Server::get(SignRequestMapper::class)->update($signRequest);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->authorization->authorizeToInspect($signRequest->getUuid(), 'emailToken', 'guest-who-signed-wrong@example.org', '000000', allowCompleted: true);
	}

	private function backdateIdentification(SignRequest $signRequest): string {
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		self::assertCount(1, $entities);
		$entities[0]->setIdentifiedAtDate(new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC')));
		$identifyMethods->update($entities[0]);
		return $this->identifiedAt($signRequest);
	}

	private function identifiedAt(SignRequest $signRequest): string {
		$entities = Server::get(IdentifyMethodMapper::class)->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		self::assertCount(1, $entities);
		return (string)$entities[0]->getIdentifiedAtDate()?->format(DATE_ATOM);
	}
}
