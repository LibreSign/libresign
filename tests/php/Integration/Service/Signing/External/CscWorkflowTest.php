<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscRemoteSigningProviders;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCA\Libresign\Tests\Integration\Service\Signing\External\Fixtures\SyntheticCscResponder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\Server;
use Psr\Log\NullLogger;

/**
 * @group DB
 */
final class CscWorkflowTest extends AppDataTestCase {
	use ExternalSigningScenario;

	private SyntheticCscResponder $responder;
	private ExternalIntegrationRecord $laboratory;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->setUpScenario();
		$this->responder = new SyntheticCscResponder(fn (string $class) => $this->createMock($class));
		$this->overwriteSystemConfig('allow_local_remote_servers', false);
		$this->overwriteSystemConfig('dns_pinning', true);
		$this->overwriteSystemConfig('libresign_csc_synthetic_lab_url', SyntheticCscResponder::URL);
		$this->overwriteSystemConfig('libresign_csc_synthetic_lab_certificate_sha256',
			(string)openssl_x509_fingerprint($this->responder->certificatePem, 'sha256'));
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback($this->responder->respond(...));
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$this->useProviders(new CscRemoteSigningProviders($clients, Server::get(IConfig::class), new NullLogger()));
		$this->asAdmin(function (): void {
			$created = $this->store->create(CscDriver::ID, 'CSC laboratory', ['baseUrl' => SyntheticCscResponder::URL], []);
			$this->createdIntegrations[] = $created->id;
			$this->laboratory = $this->store->setEnabled($created->id, $created->revision, true);
		});
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->tearDownScenario();
		} finally {
			parent::tearDown();
		}
	}

	public function testOnlyTheLaboratoryPinnedByTheOperatorIsOfferedToTheSigner(): void {
		$listed = $this->workflow()->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);

		self::assertSame([$this->laboratory->id], array_column($listed['integrations'], 'id'));
	}

	public function testASignerSignsThroughTheCscLaboratoryAndThePdfIsPublishedOnce(): void {
		$workflow = $this->workflow();
		$available = $workflow->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->laboratory->id);
		self::assertSame([SyntheticCscResponder::CREDENTIAL], array_column($available['credentials'], 'id'));

		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->laboratory->id, SyntheticCscResponder::CREDENTIAL, 'csc-attempt');
		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$again = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
		self::assertSame(SessionState::COMPLETED->value, $again['session']['status']);
		self::assertSame(1, $this->responder->submissions());
		self::assertTrue(Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->hasCompletedSigning());
	}

	public function testAnUnknownSignHashOutcomeIsLeftUncertainAndNeverSubmittedAgain(): void {
		$this->responder->simulateUnknownSigningOutcome();
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->laboratory->id, SyntheticCscResponder::CREDENTIAL, 'csc-uncertain-attempt');

		$first = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$second = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $first['session']['status']);
		self::assertSame(SessionState::UNCERTAIN->value, $second['session']['status']);
		self::assertNull($second['publication']);
		self::assertSame(1, $this->responder->submissions());
	}

	public function testARejectedAuthorizationLetsTheSignerStartAgainWithoutAnySubmission(): void {
		$this->responder->rejectAuthorization(true);
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->laboratory->id, SyntheticCscResponder::CREDENTIAL, 'csc-refused-attempt');

		$refused = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->responder->rejectAuthorization(false);
		$again = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->laboratory->id, SyntheticCscResponder::CREDENTIAL, 'csc-second-attempt');

		self::assertSame(SessionState::REJECTED->value, $refused['session']['status']);
		self::assertSame(SessionState::PREPARING->value, $again['status']);
		self::assertSame(0, $this->responder->submissions());
	}
}
