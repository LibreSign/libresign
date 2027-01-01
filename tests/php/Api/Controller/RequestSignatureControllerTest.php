<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerIpGeolocation\SignerIpGeolocationPolicy;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\RequestSignatureWorkflowService;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class RequestSignatureControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testPostRegisterWithValidationFailure():void {
		$this->createAccount('username', 'password');
		$this->request
			->withMethod('POST')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'name' => 'filename',
				'file' => [],
				'signers' => []
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('You are not allowed to create signature requests', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testPostRegisterWithSuccess():void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');

		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);

		$this->request
			->withMethod('POST')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'name' => 'filename',
				'file' => [
					'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))
				],
				'signers' => [
					[
						'identifyMethods' => [[
							'method' => 'email',
							'requirement' => 'optional',
							'value' => 'user@test.coop',
						]],
					],
				],
			]);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$body['ocs']['data']['data']['signers'][] = ['email' => 'user@test.coop'];
	}

	#[RunInSeparateProcess]
	public function testPatchRegisterWithValidationFailure():void {
		$this->createAccount('username', 'password');
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'uuid' => '12345678-1234-1234-1234-123456789012',
				'signers' => []
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertCount(1, $body['ocs']['data']['errors']);
		$this->assertArrayHasKey(0, $body['ocs']['data']['errors']);
		$this->assertEquals('You are not allowed to create signature requests', $body['ocs']['data']['errors'][0]['message']);
	}

	#[RunInSeparateProcess]
	public function testPatchRegisterWithSuccess():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');

		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);

		$user->setEMailAddress('person@test.coop');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => [
				[
					'identifyMethods' => [[
						'method' => 'email',
						'requirement' => 'optional',
						'value' => 'person@test.coop',
					]],
				],
			],
			'userManager' => $user,
		]);

		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'signers' => [
					[
						'identifyMethods' => [[
							'method' => 'email',
							'requirement' => 'optional',
							'value' => 'user@test.coop',
						]],
					],
				],
			]);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$body['ocs']['data']['data']['signers'][] = ['email' => 'user@test.coop'];
	}

	#[RunInSeparateProcess]
	public function testPatchRefusesAnotherSignatureFlowOnceTheRequestWasSent():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');

		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);

		$user->setEMailAddress('person@test.coop');
		$signers = [
			[
				'identifyMethods' => [[
					'method' => 'email',
					'requirement' => 'optional',
					'value' => 'person@test.coop',
				]],
			],
		];
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => $signers,
			'userManager' => $user,
		]);

		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'signers' => $signers,
				'policy' => ['overrides' => ['signature_flow' => 'ordered_numeric']],
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('The signing order cannot be changed after the signing flow has started.', $body['ocs']['data']['message']);
	}

	#[RunInSeparateProcess]
	public function testPatchRefusesAnotherFooterOnceTheRequestWasSent():void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');

		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);

		$user->setEMailAddress('person@test.coop');
		$signers = [
			[
				'identifyMethods' => [[
					'method' => 'email',
					'requirement' => 'optional',
					'value' => 'person@test.coop',
				]],
			],
		];
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => $signers,
			'userManager' => $user,
		]);
		// Without signers the request returns to draft, and the document can be sent again by node id.
		foreach (\OCP\Server::get(SignRequestMapper::class)->getByFileId($file->getId()) as $signRequest) {
			\OCP\Server::get(RequestSignatureService::class)->unassociateToUser($file->getId(), $signRequest->getId());
		}

		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json'
			])
			->withRequestBody([
				'file' => ['nodeId' => $file->getNodeId()],
				'name' => 'test',
				'signers' => $signers,
				'policy' => ['overrides' => ['add_footer' => '{"enabled":false}']],
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('The footer cannot be changed after the signing flow has started.', $body['ocs']['data']['message']);
	}

	#[RunInSeparateProcess]
	public function testUuidPatchRefreshesDraftFooterBeforeFreezing(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$user->setEMailAddress('person@test.coop');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$initialFooter = FooterPolicyValue::encode(['enabled' => false]);
		$updatedFooter = FooterPolicyValue::encode(['enabled' => true, 'validationSite' => 'https://updated.example/']);
		$appConfig->setValueString(Application::APP_ID, 'add_footer', $initialFooter);
		$appConfig->setValueString(Application::APP_ID, 'add_footer.allow_child_override', '0');

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'draft',
			'status' => FileStatus::DRAFT->value,
			'signers' => [],
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$draft = $fileMapper->getById($file->getId())->getMetadata();
		$this->assertSame($initialFooter, $draft['policy_snapshot']['add_footer']['effectiveValue']);

		$appConfig->setValueString(Application::APP_ID, 'add_footer', $updatedFooter);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => [[
					'identifyMethods' => [[
						'method' => 'email',
						'requirement' => 'optional',
						'value' => 'external-signer@test.coop',
					]],
				]],
			])
			->expectStatus(200);

		$this->assertRequest();
		$sent = $fileMapper->getById($file->getId())->getMetadata();
		$this->assertSame($updatedFooter, $sent['policy_snapshot']['add_footer']['effectiveValue']);
		$this->assertArrayHasKey('policy_snapshot_frozen_at', $sent);
	}

	#[RunInSeparateProcess]
	public function testUuidPatchRejectsChangedFrozenFooterWithoutMutatingSnapshot(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$user->setEMailAddress('person@test.coop');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$storedFooter = FooterPolicyValue::encode(['enabled' => true, 'customizeFooterTemplate' => true, 'footerTemplate' => '<p>Stored</p>']);
		$appConfig->setValueString(Application::APP_ID, 'add_footer', $storedFooter);
		$appConfig->setValueString(Application::APP_ID, 'add_footer.allow_child_override', '1');
		$signers = [[
			'identifyMethods' => [[
				'method' => 'email',
				'requirement' => 'optional',
				'value' => 'person@test.coop',
			]],
		]];
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'sent',
			'signers' => $signers,
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$before = $fileMapper->getById($file->getId())->getMetadata();
		$this->assertSame($storedFooter, $before['policy_snapshot']['add_footer']['effectiveValue']);

		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'signers' => $signers,
				'policy' => ['overrides' => ['add_footer' => FooterPolicyValue::encode(['enabled' => false])]],
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('The footer cannot be changed after the signing flow has started.', $body['ocs']['data']['message']);
		$this->assertEquals($before['policy_snapshot'], $fileMapper->getById($file->getId())->getMetadata()['policy_snapshot']);
	}

	#[RunInSeparateProcess]
	public function testUuidPatchKeepsTheFrozenDocMdpAfterTheAdminChangesIt(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);
		$signers = [[
			'identifyMethods' => [[
				'method' => 'email',
				'requirement' => 'optional',
				'value' => 'external-signer@test.coop',
			]],
		]];
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'sent',
			'signers' => $signers,
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$before = $fileMapper->getById($file->getId());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING->value, $before->getMetadata()['policy_snapshot']['docmdp']['effectiveValue']);

		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'name' => 'renamed',
				'signers' => $signers,
			])
			->expectStatus(200);

		$this->assertRequest();
		$after = $fileMapper->getById($file->getId());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $after->getDocmdpLevelEnum());
		// MySQL returns the keys of a JSON column in its own order.
		$this->assertEquals($before->getMetadata()['policy_snapshot']['docmdp'], $after->getMetadata()['policy_snapshot']['docmdp']);
	}

	#[RunInSeparateProcess]
	public function testUuidPatchRejectsAnotherDocMdpOnceTheRequestWasSent(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);
		$appConfig->setValueString(Application::APP_ID, 'docmdp_level.allow_child_override', '1');
		$signers = [[
			'identifyMethods' => [[
				'method' => 'email',
				'requirement' => 'optional',
				'value' => 'external-signer@test.coop',
			]],
		]];
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'sent',
			'signers' => $signers,
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$before = $fileMapper->getById($file->getId())->getMetadata();

		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'signers' => $signers,
				'policy' => ['overrides' => ['docmdp' => DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value]],
			])
			->expectStatus(422);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		$this->assertSame('The PDF certification cannot be changed after the signing flow has started.', $body['ocs']['data']['message']);
		$this->assertEquals($before['policy_snapshot'], $fileMapper->getById($file->getId())->getMetadata()['policy_snapshot']);
	}

	#[RunInSeparateProcess]
	public function testUuidPatchRefreshesDraftDocMdpBeforeFreezing(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'draft',
			'status' => FileStatus::DRAFT->value,
			'signers' => [],
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $fileMapper->getById($file->getId())->getDocmdpLevelEnum());

		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => [[
					'identifyMethods' => [[
						'method' => 'email',
						'requirement' => 'optional',
						'value' => 'external-signer@test.coop',
					]],
				]],
			])
			->expectStatus(200);

		$this->assertRequest();
		$sent = $fileMapper->getById($file->getId());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS, $sent->getDocmdpLevelEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value, $sent->getMetadata()['policy_snapshot']['docmdp']['effectiveValue']);
		$this->assertArrayHasKey('policy_snapshot_frozen_at', $sent->getMetadata());
	}

	#[RunInSeparateProcess]
	public function testPostRejectsTwoSignersWhenTheRequestOverridesDocMdpToNoChanges(): void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);
		$appConfig->setValueString(Application::APP_ID, 'docmdp_level.allow_child_override', '1');
		$policy = ['overrides' => ['docmdp' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value]];

		$body = $this->postDocMdpRequest(['one@test.coop', 'two@test.coop'], 422, $policy);
		$this->assertSame('This document has been certified with no changes allowed. You cannot add more signers to this document.', $body['ocs']['data']['message']);
		$this->assertSame(0, $this->countFilesOf('allowrequestsign'));
	}

	/**
	 * The override the previous test relies on is authorized: with a single
	 * signer it is stored as the request's level.
	 */
	#[RunInSeparateProcess]
	public function testPostStoresTheDocMdpOverrideWithASingleSigner(): void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);
		$appConfig->setValueString(Application::APP_ID, 'docmdp_level.allow_child_override', '1');

		$body = $this->postDocMdpRequest(['one@test.coop'], 200, ['overrides' => ['docmdp' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value]]);
		$file = \OCP\Server::get(FileMapper::class)->getByUuid($body['ocs']['data']['uuid']);
		$this->assertSame(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED, $file->getDocmdpLevelEnum());
		$this->assertSame(
			['effectiveValue' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value, 'sourceScope' => 'request'],
			$file->getMetadata()['policy_snapshot']['docmdp'],
		);
	}

	#[RunInSeparateProcess]
	public function testPostAcceptsTwoSignersWhenDocMdpAllowsFormFilling(): void {
		$this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_FORM_FILLING->value);

		$body = $this->postDocMdpRequest(['one@test.coop', 'two@test.coop'], 200);
		$file = \OCP\Server::get(FileMapper::class)->getByUuid($body['ocs']['data']['uuid']);
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $file->getDocmdpLevelEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING->value, $file->getMetadata()['policy_snapshot']['docmdp']['effectiveValue']);
		$this->assertCount(2, $this->getSignersFromFileId($file->getId()));
	}

	#[RunInSeparateProcess]
	public function testUuidPatchAddsSignersToAFrozenUncertifiedRequestAfterTheAdminCertifies(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::NOT_CERTIFIED->value);
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'sent',
			'signers' => $this->buildEmailSigners(['one@test.coop']),
			'userManager' => $user,
		]);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$before = $fileMapper->getById($file->getId());
		$this->assertSame(DocMdpLevel::NOT_CERTIFIED->value, $before->getMetadata()['policy_snapshot']['docmdp']['effectiveValue']);

		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $file->getUuid(),
				'signers' => $this->buildEmailSigners(['one@test.coop', 'two@test.coop']),
			])
			->expectStatus(200);

		$this->assertRequest();
		$after = $fileMapper->getById($file->getId());
		$this->assertSame(DocMdpLevel::NOT_CERTIFIED, $after->getDocmdpLevelEnum());
		$this->assertEquals($before->getMetadata()['policy_snapshot']['docmdp'], $after->getMetadata()['policy_snapshot']['docmdp']);
		$this->assertCount(2, $this->getSignersFromFileId($file->getId()));
	}

	/** @return array<string, array{int, ?int, int, int}> */
	public static function provideFrozenEnvelopeDocMdpCases(): array {
		return [
			'frozen override L1, current L3' => [2, 1, 3, 422],
			'frozen override L2, current L1' => [1, 2, 1, 200],
			'frozen L2, current L1' => [2, null, 1, 200],
			'frozen L0, current L1' => [0, null, 1, 200],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideFrozenEnvelopeDocMdpCases')]
	public function testUuidPatchChecksEnvelopeSignersAgainstTheFrozenDocMdpOfItsDocuments(
		int $initialLevel,
		?int $requestOverride,
		int $currentLevel,
		int $expectedStatus,
	): void {
		[$envelope, $childrenBefore] = $this->createDocMdpEnvelope($initialLevel, $requestOverride);

		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'docmdp_level', $currentLevel);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $envelope->getUuid(),
				'signers' => $this->buildEmailSigners(['one@test.coop', 'two@test.coop']),
			])
			->expectStatus($expectedStatus);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		if ($expectedStatus === 422) {
			$this->assertSame('This document has been certified with no changes allowed. You cannot add more signers to this document.', $body['ocs']['data']['message']);
		}
		$expectedSigners = $expectedStatus === 200 ? 2 : 1;
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$this->assertCount($expectedSigners, $this->getSignersFromFileId($envelope->getId()));
		foreach ($childrenBefore as $before) {
			$after = $fileMapper->getById($before->getId());
			$this->assertSame($before->getDocmdpLevelEnum(), $after->getDocmdpLevelEnum());
			$this->assertEquals($before->getMetadata()['policy_snapshot']['docmdp'], $after->getMetadata()['policy_snapshot']['docmdp']);
			$this->assertCount($expectedSigners, $this->getSignersFromFileId($after->getId()));
		}
	}

	/** @return array<string, array{int, int, int}> */
	public static function provideDraftEnvelopeDocMdpCases(): array {
		return [
			'draft L1 to L2, two signers allowed' => [1, 2, 200],
			'draft L2 to L1, two signers rejected' => [2, 1, 422],
			'draft L1 to L1, two signers rejected' => [1, 1, 422],
			'draft L2 to L2, two signers allowed' => [2, 2, 200],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideDraftEnvelopeDocMdpCases')]
	public function testDraftEnvelopeRefreshesDocMdpBeforeFreezing(
		int $initialLevel,
		int $currentLevel,
		int $expectedStatus,
	): void {
		[$envelope, $children] = $this->createDocMdpEnvelope($initialLevel, null, false);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$envelopeBefore = $fileMapper->getById($envelope->getId())->getMetadata();
		$filesBefore = $this->countFilesOf('allowrequestsign');
		$childrenBefore = [];
		foreach ($children as $child) {
			$childrenBefore[$child->getId()] = $child->getMetadata();
		}

		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'docmdp_level', $currentLevel);
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $envelope->getUuid(),
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => $this->buildEmailSigners(['one@test.coop', 'two@test.coop']),
			])
			->expectStatus($expectedStatus);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		if ($expectedStatus === 422) {
			$this->assertSame(
				'This document has been certified with no changes allowed. You cannot add more signers to this document.',
				$body['ocs']['data']['message'],
			);
		}
		$this->assertSame($filesBefore, $this->countFilesOf('allowrequestsign'));

		$accepted = $expectedStatus === 200;
		$expectedSigners = $accepted ? 2 : 1;
		$expectedFileStatus = $accepted ? FileStatus::ABLE_TO_SIGN->value : FileStatus::DRAFT->value;
		$expectedLevel = $accepted ? $currentLevel : $initialLevel;
		$expectedSnapshot = ['effectiveValue' => $expectedLevel, 'sourceScope' => 'global'];

		$updatedEnvelope = $fileMapper->getById($envelope->getId());
		$this->assertSame($expectedFileStatus, $updatedEnvelope->getStatus());
		$this->assertCount($expectedSigners, $this->getSignersFromFileId($envelope->getId()));
		if ($accepted) {
			$this->assertArrayHasKey('policy_snapshot_frozen_at', $updatedEnvelope->getMetadata());
		} else {
			$this->assertEquals($envelopeBefore, $updatedEnvelope->getMetadata());
		}

		foreach ($children as $child) {
			$updatedChild = $fileMapper->getById($child->getId());
			$this->assertSame($expectedFileStatus, $updatedChild->getStatus());
			$this->assertSame(DocMdpLevel::from($expectedLevel), $updatedChild->getDocmdpLevelEnum());
			$this->assertEquals($expectedSnapshot, $updatedChild->getMetadata()['policy_snapshot']['docmdp']);
			$this->assertCount($expectedSigners, $this->getSignersFromFileId($child->getId()));
			if ($accepted) {
				$this->assertArrayHasKey('policy_snapshot_frozen_at', $updatedChild->getMetadata());
			} else {
				$this->assertEquals($childrenBefore[$child->getId()], $updatedChild->getMetadata());
			}
		}
	}

	/** @return array<string, array{int, int, int}> */
	public static function provideFrozenNodeIdDocMdpCases(): array {
		return [
			'frozen L1, current L2' => [1, 2, 422],
			'frozen L0, current L1' => [0, 1, 200],
			'frozen L2, current L1' => [2, 1, 200],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideFrozenNodeIdDocMdpCases')]
	public function testPostByNodeIdChecksSignersAgainstTheFrozenDocMdpOfTheReusedFile(
		int $frozenLevel,
		int $currentLevel,
		int $expectedStatus,
	): void {
		$before = $this->createFrozenDocMdpDraft($frozenLevel);
		$filesBefore = $this->countFilesOf('allowrequestsign');

		$this->getMockAppConfig()->setValueInt(Application::APP_ID, 'docmdp_level', $currentLevel);
		$this->request
			->withMethod('POST')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'name' => 'reused',
				'file' => ['nodeId' => $before->getNodeId()],
				'signers' => $this->buildEmailSigners(['one@test.coop', 'two@test.coop']),
			])
			->expectStatus($expectedStatus);

		$response = $this->assertRequest();
		$body = json_decode($response->getBody()->getContents(), true);
		if ($expectedStatus === 422) {
			$this->assertSame('This document has been certified with no changes allowed. You cannot add more signers to this document.', $body['ocs']['data']['message']);
		} else {
			$this->assertSame($before->getUuid(), $body['ocs']['data']['uuid']);
		}
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$after = $fileMapper->getByNodeId($before->getNodeId());
		$this->assertSame($before->getId(), $after->getId());
		$this->assertSame($filesBefore, $this->countFilesOf('allowrequestsign'));
		$this->assertSame(DocMdpLevel::from($frozenLevel), $after->getDocmdpLevelEnum());
		$this->assertEquals($before->getMetadata()['policy_snapshot']['docmdp'], $after->getMetadata()['policy_snapshot']['docmdp']);
		$this->assertCount($expectedStatus === 200 ? 2 : 0, $this->getSignersFromFileId($after->getId()));
	}

	/**
	 * The request-snapshot policies a request stores when it is created: the value
	 * the administrator set before it, the one set after it, how a request is
	 * updated so that the policy is synchronized, and the refusal message.
	 *
	 * @return array<string, array{string, mixed, mixed, string, string}>
	 */
	public static function provideFrozenRequestPolicies(): array {
		return [
			'identification documents' => [
				IdentificationDocumentsPolicy::KEY,
				['enabled' => false, 'approvers' => ['admin']],
				['enabled' => true, 'approvers' => ['admin']],
				'uuid',
				'The identification documents flow cannot be changed after the signing flow has started.',
			],
			'legal information by node' => [
				LegalInformationPolicy::KEY,
				'Legal copy of the request',
				'Legal copy chosen afterwards',
				'nodeId',
				'The legal information cannot be changed after the signing flow has started.',
			],
			'legal information by uuid' => [
				LegalInformationPolicy::KEY,
				'Legal copy of the request',
				'Legal copy chosen afterwards',
				'uuid',
				'The legal information cannot be changed after the signing flow has started.',
			],
			'device-reported location' => [
				SignerGeolocationPolicy::KEY,
				['mode' => 'optional'],
				['mode' => 'required'],
				'uuid',
				'The device-reported location cannot be changed after the signing flow has started.',
			],
			'IP-based location' => [
				SignerIpGeolocationPolicy::KEY,
				['mode' => 'disabled'],
				['mode' => 'enabled'],
				'uuid',
				'The IP-based approximate location cannot be changed after the signing flow has started.',
			],
			'observer profile' => [
				ObserverProfilePolicy::KEY,
				false,
				true,
				'uuid',
				'The observer profile cannot be changed after the signing flow has started.',
			],
		];
	}

	/** @return array<string, array{string, mixed, mixed, string}> */
	public static function provideFrozenRequestPolicyValues(): array {
		return array_map(
			static fn (array $policy): array => array_slice($policy, 0, 4),
			self::provideFrozenRequestPolicies(),
		);
	}

	/** @return array<string, array{string, mixed, mixed, string}> */
	public static function provideFrozenRequestPoliciesWithoutAnOverride(): array {
		return self::provideFrozenRequestPolicyValues() + [
			'identify methods' => [
				IdentifyMethodsPolicy::KEY,
				['factors' => [
					['name' => 'email', 'enabled' => true, 'requirement' => 'optional'],
					['name' => 'account', 'enabled' => true, 'requirement' => 'optional'],
				]],
				['factors' => [
					['name' => 'email', 'enabled' => true, 'requirement' => 'optional'],
					['name' => 'account', 'enabled' => false, 'requirement' => 'optional'],
				]],
				'nodeId',
			],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideFrozenRequestPolicies')]
	public function testPatchRefusesAnotherPolicyValueOnceTheRequestWasSent(
		string $policyKey,
		mixed $initialValue,
		mixed $changedValue,
		string $route,
		string $message,
	): void {
		[$file, $signers] = $this->createSentRequest($policyKey, $initialValue, $route === 'nodeId');
		$before = $this->getStoredSnapshot($file);
		\OCP\Server::get(PolicyService::class)->saveSystem($policyKey, $changedValue, true);

		$body = $this->patchSentRequest($file, $signers, $route, 422, [$policyKey => $changedValue]);

		$this->assertSame($message, $body['ocs']['data']['message']);
		$this->assertEquals($before, $this->getStoredSnapshot($file));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideFrozenRequestPolicyValues')]
	public function testPatchAcceptsTheStoredPolicyValueSentAgainOnceTheRequestWasSent(
		string $policyKey,
		mixed $initialValue,
		mixed $changedValue,
		string $route,
	): void {
		[$file, $signers] = $this->createSentRequest($policyKey, $initialValue, $route === 'nodeId');
		$before = $this->getStoredSnapshot($file);
		\OCP\Server::get(PolicyService::class)->saveSystem($policyKey, $changedValue, true);

		$this->patchSentRequest($file, $signers, $route, 200, [$policyKey => $initialValue]);

		$this->assertEquals($before, $this->getStoredSnapshot($file));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideFrozenRequestPoliciesWithoutAnOverride')]
	public function testPatchKeepsTheStoredPolicyValueAfterTheAdminChangesIt(
		string $policyKey,
		mixed $initialValue,
		mixed $changedValue,
		string $route,
	): void {
		[$file, $signers] = $this->createSentRequest($policyKey, $initialValue, $route === 'nodeId');
		$before = $this->getStoredSnapshot($file);
		\OCP\Server::get(PolicyService::class)->saveSystem($policyKey, $changedValue, true);

		$this->patchSentRequest($file, $signers, $route, 200);

		$this->assertEquals($before, $this->getStoredSnapshot($file));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testPatchRefusesAnObserverWhenTheRequestWasSentWithoutTheObserverProfile(): void {
		[$file, $signers] = $this->createSentRequest(ObserverProfilePolicy::KEY, false, false);
		$before = $this->getStoredSnapshot($file);
		// The observer profile is now enabled, which is what lets the signers
		// validation accept the observer: only the frozen request refuses it.
		\OCP\Server::get(PolicyService::class)->saveSystem(ObserverProfilePolicy::KEY, true, true);
		$signers[] = $this->buildEmailSigners(['observer@test.coop'])[0] + ['participantRole' => 'observer'];

		$body = $this->patchSentRequest($file, $signers, 'uuid', 422);

		$this->assertSame('The observer profile cannot be changed after the signing flow has started.', $body['ocs']['data']['message']);
		$this->assertEquals($before, $this->getStoredSnapshot($file));
		$this->assertCount(1, $this->getSignersFromFileId($file->getId()));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testSendingADraftByUuidKeepsTheLegalInformationChosenForTheRequest(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		\OCP\Server::get(PolicyService::class)->saveSystem(LegalInformationPolicy::KEY, 'Legal copy of the administrator', true);
		$signers = $this->buildEmailSigners(['external-signer@test.coop']);
		$draft = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => $signers,
			'userManager' => $user,
			'status' => FileStatus::DRAFT->value,
			'policyOverrides' => [LegalInformationPolicy::KEY => 'Legal copy of the request'],
		]);

		\OCP\Server::get(RequestSignatureWorkflowService::class)
			->updateExistingRequest($user, $signers, $draft->getUuid(), null, [], FileStatus::ABLE_TO_SIGN->value);

		$this->assertSame('Legal copy of the request', $this->getStoredSnapshot($draft)[LegalInformationPolicy::KEY]['effectiveValue']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testPatchRefusesAnotherLegalInformationOnceTheEnvelopeWasSent(): void {
		\OCP\Server::get(PolicyService::class)->saveSystem(LegalInformationPolicy::KEY, 'Legal copy of the request', true);
		[$envelope, $documents] = $this->createDocMdpEnvelope(DocMdpLevel::NOT_CERTIFIED->value, null);
		$signers = $this->buildEmailSigners(['one@test.coop']);

		$this->patchSentRequest($envelope, $signers, 'uuid', 422, [LegalInformationPolicy::KEY => 'Legal copy chosen afterwards']);

		foreach ($documents as $document) {
			$this->assertSame('Legal copy of the request', $this->getStoredSnapshot($document)[LegalInformationPolicy::KEY]['effectiveValue']);
		}
	}

	/** @return array<string, array{string, int}> */
	public static function provideLegalInformationSentToADocumentOfAnEnvelope(): array {
		return [
			'its own text' => ['Legal copy when the document was added', 200],
			'the text of the first document' => ['Legal copy when the envelope was created', 422],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('provideLegalInformationSentToADocumentOfAnEnvelope')]
	public function testPatchComparesTheLegalInformationWithTheOneTheDocumentStores(string $submitted, int $expectedStatus): void {
		$policyService = \OCP\Server::get(PolicyService::class);
		$policyService->saveSystem(LegalInformationPolicy::KEY, 'Legal copy when the envelope was created', true);
		[$envelope] = $this->createDocMdpEnvelope(DocMdpLevel::NOT_CERTIFIED->value, null, false);
		$user = \OCP\Server::get(IUserManager::class)->get($envelope->getUserId());
		$policyService->saveSystem(LegalInformationPolicy::KEY, 'Legal copy when the document was added', true);
		$added = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'added',
			'userManager' => $user,
			'status' => FileStatus::DRAFT->value,
			'parentFileId' => $envelope->getId(),
		]);
		$signers = $this->buildEmailSigners(['one@test.coop']);
		\OCP\Server::get(RequestSignatureWorkflowService::class)
			->updateExistingRequest($user, $signers, $envelope->getUuid(), null, [], FileStatus::ABLE_TO_SIGN->value);

		$this->patchSentRequest($added, $signers, 'uuid', $expectedStatus, [LegalInformationPolicy::KEY => $submitted]);

		$this->assertSame('Legal copy when the document was added', $this->getStoredSnapshot($added)[LegalInformationPolicy::KEY]['effectiveValue']);
	}

	/**
	 * @return array<string, array{mixed, mixed}> Initial and changed value, by policy key
	 */
	private static function frozenEnvelopePolicies(): array {
		return [
			SignatureFlowPolicy::KEY => ['parallel', 'ordered_numeric'],
			DocMdpPolicy::KEY => [DocMdpLevel::CERTIFIED_FORM_FILLING->value, DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS->value],
			FooterPolicy::KEY => [
				FooterPolicyValue::encode(['enabled' => false]),
				FooterPolicyValue::encode(['enabled' => true, 'writeQrcodeOnFooter' => false]),
			],
			IdentificationDocumentsPolicy::KEY => [['enabled' => false, 'approvers' => ['admin']], ['enabled' => true, 'approvers' => ['admin']]],
			LegalInformationPolicy::KEY => ['Legal copy of the request', 'Legal copy chosen afterwards'],
			IdentifyMethodsPolicy::KEY => [
				['factors' => [
					['name' => 'email', 'enabled' => true, 'requirement' => 'optional'],
					['name' => 'account', 'enabled' => true, 'requirement' => 'optional'],
				]],
				['factors' => [
					['name' => 'email', 'enabled' => true, 'requirement' => 'optional'],
					['name' => 'account', 'enabled' => false, 'requirement' => 'optional'],
				]],
			],
			ObserverProfilePolicy::KEY => [false, true],
			SignerGeolocationPolicy::KEY => [['mode' => 'optional'], ['mode' => 'required']],
			SignerIpGeolocationPolicy::KEY => [['mode' => 'disabled'], ['mode' => 'enabled']],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testADocumentAddedToAnEnvelopeThatReturnedToDraftKeepsTheFrozenPolicies(): void {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$policyService = \OCP\Server::get(PolicyService::class);
		foreach (self::frozenEnvelopePolicies() as $policyKey => [$initialValue]) {
			$policyService->saveSystem($policyKey, $initialValue);
		}
		$envelope = $this->createEnvelopeThatReturnedToDraft($user);
		$fileMapper = \OCP\Server::get(FileMapper::class);
		$frozen = $fileMapper->getChildrenFiles($envelope->getId())[0];
		foreach (array_keys(self::frozenEnvelopePolicies()) as $policyKey) {
			$this->assertArrayHasKey($policyKey, $frozen->getMetadata()['policy_snapshot']);
		}
		foreach (self::frozenEnvelopePolicies() as $policyKey => [, $changedValue]) {
			$policyService->saveSystem($policyKey, $changedValue);
		}

		// The same call the add-file endpoint makes for an uploaded document.
		$added = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'added',
			'userManager' => $user,
			'status' => FileStatus::DRAFT->value,
			'parentFileId' => $envelope->getId(),
		]);

		$added = $fileMapper->getById($added->getId());
		$this->assertSame($envelope->getId(), $added->getParentFileId());
		foreach (array_keys(self::frozenEnvelopePolicies()) as $policyKey) {
			$this->assertEquals(
				$frozen->getMetadata()['policy_snapshot'][$policyKey],
				$added->getMetadata()['policy_snapshot'][$policyKey] ?? null,
				$policyKey,
			);
		}
		$this->assertSame($frozen->getSignatureFlowEnum(), $added->getSignatureFlowEnum());
		$this->assertSame(SignatureFlow::PARALLEL, $added->getSignatureFlowEnum());
		$this->assertSame($frozen->getDocmdpLevelEnum(), $added->getDocmdpLevelEnum());
		$this->assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING, $added->getDocmdpLevelEnum());
	}

	/**
	 * A two-document envelope sent with one signer and then emptied returns to
	 * draft, but stays frozen, so documents can still be added to it.
	 */
	private function createEnvelopeThatReturnedToDraft(IUser $user): File {
		$signers = $this->buildEmailSigners(['one@test.coop']);
		$workflow = \OCP\Server::get(RequestSignatureWorkflowService::class);
		$created = $workflow->createRequest(
			$user,
			[],
			[
				['name' => 'first.pdf', 'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
				['name' => 'second.pdf', 'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			],
			'envelope',
			[],
			$signers,
			FileStatus::DRAFT->value,
		);
		$uuid = $created['file']->getUuid();
		$workflow->updateExistingRequest($user, $signers, $uuid, null, [], FileStatus::ABLE_TO_SIGN->value);
		$envelope = \OCP\Server::get(FileMapper::class)->getByUuid($uuid);
		foreach (\OCP\Server::get(SignRequestMapper::class)->getByFileId($envelope->getId()) as $signRequest) {
			\OCP\Server::get(RequestSignatureService::class)->unassociateToUser($envelope->getId(), $signRequest->getId());
		}

		$envelope = \OCP\Server::get(FileMapper::class)->getById($envelope->getId());
		$this->assertTrue($envelope->isEnvelope());
		$this->assertSame(FileStatus::DRAFT->value, $envelope->getStatus());
		$this->assertArrayHasKey('policy_snapshot_frozen_at', $envelope->getMetadata());
		return $envelope;
	}

	/**
	 * Sends a request with one signer under the given administrative value,
	 * optionally returning it to draft by removing the signer.
	 *
	 * @return array{File, list<array<string, mixed>>}
	 */
	private function createSentRequest(string $policyKey, mixed $initialValue, bool $returnToDraft): array {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		\OCP\Server::get(PolicyService::class)->saveSystem($policyKey, $initialValue, true);
		$signers = $this->buildEmailSigners(['external-signer@test.coop']);
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'test',
			'signers' => $signers,
			'userManager' => $user,
		]);
		if ($returnToDraft) {
			foreach (\OCP\Server::get(SignRequestMapper::class)->getByFileId($file->getId()) as $signRequest) {
				\OCP\Server::get(RequestSignatureService::class)->unassociateToUser($file->getId(), $signRequest->getId());
			}
		}

		$stored = \OCP\Server::get(FileMapper::class)->getById($file->getId());
		$this->assertArrayHasKey('policy_snapshot_frozen_at', $stored->getMetadata());
		$this->assertArrayHasKey($policyKey, $stored->getMetadata()['policy_snapshot']);
		return [$stored, $signers];
	}

	/** @return array<string, mixed> */
	private function getStoredSnapshot(File $file): array {
		return \OCP\Server::get(FileMapper::class)->getById($file->getId())->getMetadata()['policy_snapshot'];
	}

	/**
	 * Updates the request the way the editor does: by uuid, or by the node of a
	 * document that returned to draft.
	 *
	 * @param list<array<string, mixed>> $signers
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function patchSentRequest(File $file, array $signers, string $route, int $expectedStatus, array $overrides = []): array {
		$body = ['signers' => $signers];
		if ($route === 'uuid') {
			$body['uuid'] = $file->getUuid();
		} else {
			$body['file'] = ['nodeId' => $file->getNodeId()];
			$body['name'] = 'test';
		}
		if ($overrides !== []) {
			$body['policy'] = ['overrides' => $overrides];
		}
		$this->request
			->withMethod('PATCH')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody($body)
			->expectStatus($expectedStatus);

		$response = $this->assertRequest();
		return json_decode($response->getBody()->getContents(), true);
	}

	/**
	 * Creates a two-document draft envelope with one signer, optionally sending it
	 * to freeze the child snapshots. Creating it proves an override was authorized.
	 *
	 * @return array{File, list<File>}
	 */
	private function createDocMdpEnvelope(int $initialLevel, ?int $requestOverride, bool $freeze = true): array {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', $initialLevel);
		$policy = null;
		if ($requestOverride !== null) {
			$appConfig->setValueString(Application::APP_ID, 'docmdp_level.allow_child_override', '1');
			$policy = ['overrides' => ['docmdp' => $requestOverride]];
		}
		$workflow = \OCP\Server::get(RequestSignatureWorkflowService::class);
		$created = $workflow->createRequest(
			$user,
			[],
			[
				['name' => 'first.pdf', 'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
				['name' => 'second.pdf', 'base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			],
			'envelope',
			[],
			$this->buildEmailSigners(['one@test.coop']),
			FileStatus::DRAFT->value,
			policy: $policy,
		);
		$uuid = $created['file']->getUuid();
		// A new envelope stays a draft until it is sent, which freezes its documents.
		if ($freeze) {
			$workflow->updateExistingRequest($user, $this->buildEmailSigners(['one@test.coop']), $uuid, null, [], FileStatus::ABLE_TO_SIGN->value, $policy);
		}

		$fileMapper = \OCP\Server::get(FileMapper::class);
		$envelope = $fileMapper->getByUuid($uuid);
		$this->assertTrue($envelope->isEnvelope());
		$this->assertSame($freeze ? FileStatus::ABLE_TO_SIGN->value : FileStatus::DRAFT->value, $envelope->getStatus());
		$this->assertCount(1, $this->getSignersFromFileId($envelope->getId()));
		if (!$freeze) {
			$this->assertArrayNotHasKey('policy_snapshot_frozen_at', $envelope->getMetadata());
		}
		$children = $fileMapper->getChildrenFiles($envelope->getId());
		$this->assertCount(2, $children);
		$expected = [
			'effectiveValue' => $requestOverride ?? $initialLevel,
			'sourceScope' => $requestOverride === null ? 'global' : 'request',
		];
		foreach ($children as $child) {
			$this->assertSame(DocMdpLevel::from($requestOverride ?? $initialLevel), $child->getDocmdpLevelEnum());
			$this->assertEquals($expected, $child->getMetadata()['policy_snapshot']['docmdp']);
			$this->assertSame($freeze ? FileStatus::ABLE_TO_SIGN->value : FileStatus::DRAFT->value, $child->getStatus());
			if ($freeze) {
				$this->assertArrayHasKey('policy_snapshot_frozen_at', $child->getMetadata());
			} else {
				$this->assertArrayNotHasKey('policy_snapshot_frozen_at', $child->getMetadata());
			}
			$this->assertCount(1, $this->getSignersFromFileId($child->getId()));
		}
		return [$envelope, $children];
	}

	/**
	 * A request sent with one signer and then emptied returns to draft, but
	 * stays frozen, so it can be sent again by node id.
	 */
	private function createFrozenDocMdpDraft(int $frozenLevel): File {
		$user = $this->createAccount('allowrequestsign', 'password', 'testGroup');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$appConfig->setValueBool(Application::APP_ID, 'notifyUnsignedUser', false);
		$appConfig->setValueInt(Application::APP_ID, 'docmdp_level', $frozenLevel);
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'sent',
			'signers' => $this->buildEmailSigners(['one@test.coop']),
			'userManager' => $user,
		]);
		foreach (\OCP\Server::get(SignRequestMapper::class)->getByFileId($file->getId()) as $signRequest) {
			\OCP\Server::get(RequestSignatureService::class)->unassociateToUser($file->getId(), $signRequest->getId());
		}

		$draft = \OCP\Server::get(FileMapper::class)->getById($file->getId());
		$this->assertSame(FileStatus::DRAFT->value, $draft->getStatus());
		$this->assertArrayHasKey('policy_snapshot_frozen_at', $draft->getMetadata());
		$this->assertSame(DocMdpLevel::from($frozenLevel), $draft->getDocmdpLevelEnum());
		$this->assertSame($frozenLevel, $draft->getMetadata()['policy_snapshot']['docmdp']['effectiveValue']);
		$this->assertSame([], $this->getSignersFromFileId($draft->getId()));
		return $draft;
	}

	/**
	 * @param list<string> $emails
	 * @param array<string, mixed>|null $policy
	 * @return array<string, mixed>
	 */
	private function postDocMdpRequest(array $emails, int $expectedStatus, ?array $policy = null): array {
		$body = [
			'name' => 'docmdp',
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'signers' => $this->buildEmailSigners($emails),
		];
		if ($policy !== null) {
			$body['policy'] = $policy;
		}
		$this->request
			->withMethod('POST')
			->withPath('/api/v1/request-signature')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('allowrequestsign:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody($body)
			->expectStatus($expectedStatus);

		$response = $this->assertRequest();
		return json_decode($response->getBody()->getContents(), true);
	}

	/**
	 * @param list<string> $emails
	 * @return list<array<string, mixed>>
	 */
	private function buildEmailSigners(array $emails): array {
		return array_map(static fn (string $email): array => [
			'identifyMethods' => [[
				'method' => 'email',
				'requirement' => 'optional',
				'value' => $email,
			]],
		], $emails);
	}

	private function countFilesOf(string $userId): int {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'total'))
			->from('libresign_file')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$total = (int)$result->fetchOne();
		$result->closeCursor();
		return $total;
	}
}
