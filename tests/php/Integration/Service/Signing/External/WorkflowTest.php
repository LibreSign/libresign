<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\Workflow;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * @group DB
 */
final class WorkflowTest extends AppDataTestCase {
	use SignRequestFixtures;
	use SyntheticSigningKeys;

	private const ADMIN = 'external-signing-workflow-admin';
	private const SIGNING_CODE = '577215';
	private const GUEST = 'workflow-guest@example.org';

	private ExternalIntegrationStore $store;
	private PolicyService $policies;
	private SignRequest $signRequest;
	private ExternalIntegrationRecord $integration;
	private SyntheticRemoteSigningProviders $providers;
	/** @var list<string> */
	private array $createdIntegrations = [];
	/** @var list<int> */
	private array $signRequestIds = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->enableExternalSigningIdentification();
		Server::get(IUserSession::class)->setUser($this->createAccount(self::ADMIN, 'password', 'admin'));
		$this->policies = Server::get(PolicyService::class);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->store = Server::get(ExternalIntegrationStore::class);
		$this->integration = $this->enabledIntegration('Remote signing service');
		Server::get(IUserSession::class)->setUser(null);
		$this->signRequest = $this->guestSignRequest(self::GUEST);
		[$pem, $key] = $this->signer();
		$this->providers = new SyntheticRemoteSigningProviders(
			new SyntheticCredentialDiscovery([new RemoteCertificate('signing-credential', new SigningCertificateDto($pem))]),
			new SyntheticRemoteSigner($key),
		);
		$this->overwriteService(RemoteSigningProviders::class, $this->providers);
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->restoreReplacedConfiguration();
			$this->deleteSessions();
			Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			foreach ($this->createdIntegrations as $publicId) {
				$record = $this->store->find($publicId);
				if ($record !== null) {
					$this->store->softDelete($publicId, $record->revision);
				}
			}
		} finally {
			Server::get(IUserSession::class)->setUser(null);
			parent::tearDown();
		}
	}

	public function testAnAuthorizedGuestListsOnlyIntegrationsWhoseDriverHasAProvider(): void {
		$second = $this->enabledIntegration('Second remote service');

		$listed = $this->workflow()->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		self::assertContains(['id' => $this->integration->id, 'name' => 'Remote signing service', 'driverId' => CscDriver::ID], $listed['integrations']);
		self::assertContains(['id' => $second->id, 'name' => 'Second remote service', 'driverId' => CscDriver::ID], $listed['integrations']);
		self::assertSame([], $listed['credentials']);

		$this->restoreService(RemoteSigningProviders::class);
		$unsupported = $this->workflow()->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		self::assertSame([], $unsupported['integrations']);
	}

	public function testAnAuthorizedGuestDiscoversPreparesContinuesAndPublishesOnce(): void {
		$workflow = $this->workflow();

		$available = $workflow->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);
		self::assertSame(['signing-credential'], array_column($available['credentials'], 'id'));

		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'first-attempt');
		self::assertSame(SessionState::PREPARING->value, $session['status']);

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
		self::assertGreaterThan(0, $result['publication']['signedNodeId']);
		self::assertSame(1, $this->providers->signer->calls);
		self::assertTrue(Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->hasCompletedSigning());
	}

	public function testACredentialThatWasNotDiscoveredIsRejectedBeforePreparing(): void {
		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'forged-credential', 'forged-attempt');
			self::fail('A credential the provider did not offer must not be prepared');
		} catch (\InvalidArgumentException) {
		}
		self::assertSame(0, $this->providers->signer->calls);
		self::assertSame(0, $this->sessionCount());
	}

	public function testAnUncertainOutcomeIsReportedAndNeverSubmittedAgain(): void {
		$this->providers->signer->failure = new RemoteSigningOutcomeUnknownException('timeout after sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'uncertain-attempt');

		$first = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->providers->signer->failure = null;
		$second = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $first['session']['status']);
		self::assertSame(SessionState::UNCERTAIN->value, $second['session']['status']);
		self::assertNull($second['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAProviderThatConfirmsNothingWasSentLetsTheSignerStartAgain(): void {
		$this->providers->signer->failure = new ExternalSigningNotSubmittedException('refused before sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'refused-attempt');

		$refused = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->providers->signer->failure = null;
		$again = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'second-attempt');

		self::assertSame(SessionState::REJECTED->value, $refused['session']['status']);
		self::assertSame(SessionState::PREPARING->value, $again['status']);
		self::assertNotSame($session['id'], $again['id']);
	}

	public function testAnotherSignerCannotContinueTheSession(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'owned-attempt');
		$other = $this->guestSignRequest('workflow-other-guest@example.org');

		try {
			$workflow->continue($other->getUuid(), 'emailToken', 'workflow-other-guest@example.org', self::SIGNING_CODE, (string)$session['id']);
			self::fail('A session must not be continued by another signer');
		} catch (\OutOfBoundsException) {
		}
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testTheApplicationRefusesToStartWhileNoDriverHasAProvider(): void {
		$this->restoreService(RemoteSigningProviders::class);

		$this->expectException(\DomainException::class);
		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'unsupported-attempt');
		} finally {
			self::assertSame(0, $this->sessionCount());
		}
	}

	private function workflow(): Workflow {
		return \OC::$server->getRegisteredAppContainer('libresign')->resolve(Workflow::class);
	}

	private function guestSignRequest(string $email): SignRequest {
		$signRequest = $this->emailSignRequest($email, self::SIGNING_CODE);
		$this->signRequestIds[] = $signRequest->getId();
		return $signRequest;
	}

	private function enabledIntegration(string $name): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, $name, ['baseUrl' => 'https://csc.example.org/csc/v1'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	private function sessionCount(): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('*'))->from('libresign_ext_sign_session')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($this->signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchOne();
	}

	private function deleteSessions(): void {
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$ids = $qb->select('public_id')->from('libresign_ext_sign_session')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($this->signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
		foreach ($ids as $id) {
			foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
				$delete = $db->getQueryBuilder();
				$delete->delete($table)->where($delete->expr()->eq('session_id', $delete->createNamedParameter($id)))->executeStatement();
			}
			$delete = $db->getQueryBuilder();
			$delete->delete('libresign_ext_sign_session')->where($delete->expr()->eq('public_id', $delete->createNamedParameter($id)))->executeStatement();
		}
	}
}
