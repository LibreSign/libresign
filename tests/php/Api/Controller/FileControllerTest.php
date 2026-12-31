<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use ByJG\ApiTools\Base\Schema;
use DateTime;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicyValue;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\CertificateCredentialsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignPdfRequestDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\Service\PdfSigningService;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy\OpenSslCertificateValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\NativePdfSigningEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * @internal
 */
#[Group('DB')]
final class FileControllerTest extends ApiTestCase {

	#[RunInSeparateProcess]
	public function testValidateUsignUuidWithInvalidData():void {
		$this->getMockAppConfig();
		$this->request
			->withPath('/api/v1/file/validate/uuid/invalid')
			->expectStatus(404);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('Invalid data to validate file', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testValidateUsignFileIdWithInvalidDataWithoutAuthentication():void {
		$this->request
			->withPath('/api/v1/file/validate/file_id/171')
			->expectStatus(403);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testValidateUsignFileIdWithInvalidDataAsAuthenticatedUser():void {
		$this->createAccount('username', 'password');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/validate/file_id/171')
			->expectStatus(404);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame(JSActions::ACTION_DO_NOTHING, $body['ocs']['data']['action']);
		$this->assertSame([], $body['ocs']['data']['errors']);
	}

	#[RunInSeparateProcess]
	public function testValidateWithSuccessUsingUnloggedUser():void {
		$user = $this->createAccount('username', 'password');

		$user->setEMailAddress('person@test.coop');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'mandatory' => 0,
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $user,
		]);

		$this->request
			->withPath('/api/v1/file/validate/uuid/' . $file->getUuid());

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertFalse($body['ocs']['data']['signers'][0]['me'], "It's me");
		// When there's no user and signer is not identified, settings is returned with default values
		$this->assertFalse($body['ocs']['data']['settings']['canRequestSign'], 'Can permission to request sign');
		$this->assertFalse($body['ocs']['data']['settings']['canSign'], 'Can permission to sign');
		$this->assertArrayNotHasKey('policySnapshotFrozen', $body['ocs']['data']);
		$this->assertArrayNotHasKey('observerProfileEnabled', $body['ocs']['data']);
	}

	#[DataProvider('requestersWithoutAccessToTheFile')]
	#[RunInSeparateProcess]
	public function testValidateByUuidIgnoresAnIdentifierSentInTheQuery(string $uuid, array $headers): void {
		$owner = $this->createAccount('username', 'password');
		$this->createAccount('stranger', 'password');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'mandatory' => 0,
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $owner,
		]);

		$this->request
			->withRequestHeader($headers)
			->withPath('/api/v1/file/validate/uuid/' . $uuid)
			->withQuery(['fileId' => $file->getId()])
			->expectStatus(404);

		$this->assertRequest();
	}

	public static function requestersWithoutAccessToTheFile(): array {
		$stranger = ['Authorization' => 'Basic ' . base64_encode('stranger:password')];
		return [
			'anonymous, value that PHP takes as empty' => ['0', []],
			'anonymous, unknown value' => ['invalid', []],
			'user without access, value that PHP takes as empty' => ['0', $stranger],
			'user without access, unknown value' => ['invalid', $stranger],
		];
	}

	#[RunInSeparateProcess]
	public function testValidateTellsTheRequesterWhetherThePolicySnapshotIsFrozen():void {
		$user = $this->createAccount('username', 'password');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'mandatory' => 0,
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $user,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/validate/file_id/' . $file->getId());

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame(FileStatusService::isPolicySnapshotFrozen($file), $body['ocs']['data']['policySnapshotFrozen']);
		$this->assertSame(ObserverProfilePolicyValue::getSnapshotEffectiveValue($file), $body['ocs']['data']['observerProfileEnabled'] ?? null);
	}

	#[RunInSeparateProcess]
	public function testValidateWithSuccessUsingSigner():void {
		$user = $this->createAccount('username', 'password');
		$user->setEMailAddress('person@test.coop');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueArray(Application::APP_ID, 'identify_methods', [
			[
				'name' => 'email',
				'enabled' => 1,
			],
		]);

		$user->setEMailAddress('person@test.coop');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'mandatory' => 0,
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $user,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/validate/uuid/' . $file->getUuid());

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertTrue($body['ocs']['data']['signers'][0]['me'], "It's me");
		$this->assertFalse($body['ocs']['data']['settings']['canRequestSign'], 'Can permission to request sign');
		$this->assertTrue($body['ocs']['data']['settings']['canSign'], 'Can permission to sign');
	}

	#[RunInSeparateProcess]
	public function testControllerListWithEmptyData():void {
		$this->createAccount('username', 'password');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password')
			])
			->withPath('/api/v1/file/list');

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(0, $body['ocs']['data']['data']);
	}

	#[RunInSeparateProcess]
	public function testSendNewFile():void {
		$this->createAccount('allowrequestsign', 'password');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withPath('/api/v1/file')
			->withMethod('POST')
			->withRequestBody([
				'name' => 'test',
				'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			]);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testAddFileToEnvelopeRejectsDifferentOwnerAndMatchesOpenApiContract(): void {
		$owner = $this->createAccount('envelope-owner', 'password');
		$this->createAccount('other-requester', 'password');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');

		/** @var EnvelopeService $envelopeService */
		$envelopeService = \OCP\Server::get(EnvelopeService::class);
		$envelope = $envelopeService->createEnvelope('Owner Envelope', $owner->getUID(), 2);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('other-requester:password'),
				'Content-Type' => 'multipart/form-data; boundary=libresign',
			])
			->withPath('/api/v1/file/' . $envelope->getUuid() . '/add-file')
			->withMethod('POST')
			->withRequestBody("--libresign\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"file.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF\r\n--libresign--\r\n")
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('You do not have permission for this action.', $body['ocs']['data']['message']);
	}

	#[RunInSeparateProcess]
	public function testUploadRejectsUserNotAllowedToRequestSignatures(): void {
		$this->createAccount('not-a-requester', 'password');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin"],"denyGroups":[]}');

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('not-a-requester:password'),
				'Content-Type' => 'multipart/form-data; boundary=libresign',
			])
			->withPath('/api/v1/file/upload')
			->withMethod('POST')
			->withRequestBody("--libresign\r\nContent-Disposition: form-data; name=\"file\"; filename=\"file.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF\r\n--libresign--\r\n")
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('You are not allowed to create signature requests', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testGetThumbnailByNonSigner(): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$this->createAccount('nonsigner', 'password');
		$this->getMockAppConfig();

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test.pdf',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('nonsigner:password'),
			])
			->withPath('/api/v1/file/thumbnail/file_id/' . $file->getId())
			->expectStatus(403);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testGetThumbnailByFileIdAfterSignerAlreadySigned(): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$this->getMockAppConfig();

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test.pdf',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$signers = $this->getSignersFromFileId($file->getId());
		$signers[0]->setSigned(new DateTime());
		/** @var SignRequestMapper $signRequestMapper */
		$signRequestMapper = \OCP\Server::get(SignRequestMapper::class);
		$signRequestMapper->update($signers[0]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('signer:password'),
			])
			->withQuery([
				'x' => 0,
			])
			->withPath('/api/v1/file/thumbnail/file_id/' . $file->getId())
			->expectStatus(400);

		$this->assertRequest();
	}

	#[RunInSeparateProcess]
	public function testGetThumbnailByNodeIdForNonSigner(): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$this->createAccount('nonsigner', 'password');
		$this->getMockAppConfig();

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test.pdf',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('nonsigner:password'),
			])
			->withPath('/api/v1/file/thumbnail/' . $file->getNodeId())
			->expectStatus(403);

		$this->assertRequest();
	}

	public static function signerCertificateSubjects(): array {
		return [
			'single value' => ['Legal', 'Legal'],
			'multiple values' => ['Legal, Contracts', ['Legal', 'Contracts']],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('signerCertificateSubjects')]
	public function testValidateSignedFileReturnsTheSignerCertificate(string $organizationalUnit, string|array $expectedOrganizationalUnit): void {
		$subject = ['C' => 'BR', 'ST' => 'Rio de Janeiro', 'O' => 'LibreCode', 'OU' => $organizationalUnit, 'CN' => 'Signer'];
		[$certificate, $privateKey] = $this->createCertificate($subject);
		$certificateData = openssl_x509_parse($certificate);

		$pdf = file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf');
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('signer', 'password');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode($this->signPdf($pdf, $certificate, $privateKey))],
			'name' => 'test',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'account',
					'mandatory' => 0,
					'value' => 'signer',
				]],
			]],
			'userManager' => $owner,
		]);

		$file->setSignedNodeId($file->getNodeId());
		$file->setStatus(FileStatus::SIGNED->value);
		\OCP\Server::get(FileMapper::class)->update($file);
		$signRequest = $this->getSignersFromFileId($file->getId())[0];
		$signRequest->setSigned(new DateTime());
		$signRequest->setMetadata(['certificate_info' => ['serialNumber' => $certificateData['serialNumber']]]);
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$this->allowUndocumentedCertificateFields();
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('owner:password'),
			])
			->withPath('/api/v1/file/validate/file_id/' . $file->getId());

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);
		$signer = $body['ocs']['data']['signers'][0];
		$this->assertEquals(['OU' => $expectedOrganizationalUnit] + $subject, $signer['subject']);
		$this->assertSame(gmdate(DATE_ATOM, $certificateData['validFrom_time_t']), $signer['valid_from']);
		$this->assertSame(gmdate(DATE_ATOM, $certificateData['validTo_time_t']), $signer['valid_to']);
	}

	/**
	 * The signer of a signed file also carries certificate fields that the
	 * contract does not list yet, such as chain and signature_validation.
	 * The documented fields are still checked.
	 */
	private function allowUndocumentedCertificateFields(): void {
		$data = $this->removeBasePath(json_decode(file_get_contents('openapi-full.json'), true));
		$data['servers'][] = ['url' => '/ocs/v2.php/ocsapp/apps/libresign'];
		$data['components']['schemas']['SignerDetail']['additionalProperties'] = true;
		$this->setSchema(Schema::getInstance($data));
	}

	/**
	 * @return array{\OpenSSLCertificate, \OpenSSLAsymmetricKey}
	 */
	private function createCertificate(array $subject): array {
		$privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
		$csr = openssl_csr_new($subject, $privateKey);
		return [openssl_csr_sign($csr, null, $privateKey, 1, ['digest_alg' => 'sha256'], 171), $privateKey];
	}

	private function signPdf(string $pdf, \OpenSSLCertificate $certificate, \OpenSSLAsymmetricKey $privateKey): string {
		openssl_pkcs12_export($certificate, $pfx, $privateKey, 'password');
		return (new PdfSigningService(new OpenSslCertificateValidator(), new NativePdfSigningEngine()))
			->sign(SignPdfRequestDto::fromRequired(
				new PdfContentDto($pdf),
				CertificateCredentialsDto::fromContent($pfx, 'password'),
				new SigningOptionsDto(useDefaultAppearance: false),
			));
	}
}
