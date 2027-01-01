<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCP\IUserSession;
use OCP\Server;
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
}
