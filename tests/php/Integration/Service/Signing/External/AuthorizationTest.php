<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\IHasher;
use OCP\Server;

final class AuthorizationTest extends AppDataTestCase {
	private const OWNER = 'external-signing-owner';
	private const SIGNING_CODE = '481516';

	private Authorization $authorization;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'identify_methods', [
			['name' => 'email', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'emailToken' => ['enabled' => true],
				'clickToSign' => ['enabled' => true],
			]],
			['name' => 'account', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'clickToSign' => ['enabled' => true],
				'password' => ['enabled' => true],
			]],
		]);
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', true);
		Server::get(IUserSession::class)->setUser(null);
		$this->authorization = Server::get(Authorization::class);
		self::assertTrue(Server::get(ExperimentalFeaturesService::class)->isEnabled());
	}

	public function testGuestWithTheSigningCodeOfThisRequestIsAuthorized(): void {
		$signRequest = $this->emailSignRequest('guest-one@example.org', self::SIGNING_CODE);

		$authorized = $this->authorization->authorize($signRequest->getUuid(), 'emailToken', 'guest-one@example.org', self::SIGNING_CODE);

		self::assertSame($signRequest->getId(), $authorized->signRequest->getId());
		self::assertSame('sign-request:' . $signRequest->getId(), $authorized->actorId);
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

	private function account(string $userId): IUser {
		return Server::get(IUserManager::class)->get($userId) ?? $this->createAccount($userId, 'password');
	}

	private function accountSignRequest(string $userId): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'account', 'value' => $userId, 'mandatory' => 1], 'account ' . $userId);
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		self::assertCount(1, $entities);
		$entities[0]->setIdentifiedAtDate(new \DateTime());
		$identifyMethods->update($entities[0]);
		return $signRequest;
	}

	private function emailSignRequest(string $email, ?string $signingCode, bool $identified = true): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'email', 'value' => $email, 'mandatory' => 1], 'email ' . $email);
		if ($signingCode !== null) {
			$identifyMethods = Server::get(IdentifyMethodMapper::class);
			$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
			self::assertCount(1, $entities);
			$entities[0]->setCode(Server::get(IHasher::class)->hash($signingCode));
			if ($identified) {
				$entities[0]->setIdentifiedAtDate(new \DateTime());
			}
			$identifyMethods->update($entities[0]);
		}
		return $signRequest;
	}

	/** @param array{method: string, value: string, mandatory: int} $identifyMethod */
	private function signRequestFor(array $identifyMethod, string $name): SignRequest {
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode((string)file_get_contents(__DIR__ . '/../../../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'external signing ' . $name,
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'signers' => [['identifyMethods' => [$identifyMethod]]],
			'userManager' => $this->account(self::OWNER),
		]);
		self::assertInstanceOf(File::class, $file);
		$signRequests = Server::get(SignRequestMapper::class)->getByFileId($file->getId());
		self::assertCount(1, $signRequests);
		return $signRequests[0];
	}
}
