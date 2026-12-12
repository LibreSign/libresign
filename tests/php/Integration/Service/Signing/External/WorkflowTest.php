<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\DocumentSource;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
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
use OCP\Files\File;
use OCP\Files\IRootFolder;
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
	private string $signerPem;
	private \OpenSSLAsymmetricKey $signerKey;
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
		[$this->signerPem, $this->signerKey] = $this->signer();
		$this->providers = new SyntheticRemoteSigningProviders(
			new SyntheticCredentialDiscovery([new RemoteCertificate('signing-credential', new SigningCertificateDto($this->signerPem))]),
			new SyntheticRemoteSigner($this->signerKey),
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

	public function testASignatureAlreadyReceivedIsPublishedAfterTheIntegrationIsDisabled(): void {
		$session = $this->receivedSignature('received-then-disabled');
		$this->asAdmin(function (): void {
			$current = $this->store->get($this->integration->id);
			$this->store->setEnabled($current->id, $current->revision, false);
		});

		$result = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testARevokedPolicyBlocksPublishingASignatureAlreadyReceived(): void {
		$session = $this->receivedSignature('received-then-revoked');
		$this->asAdmin(fn () => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));

		try {
			$this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			self::fail('A revoked policy must block the publication');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertFalse(Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->hasCompletedSigning());
	}

	public function testAnUncertainSessionIsStillReportedAfterTheIntegrationIsDeleted(): void {
		$this->providers->signer->failure = new RemoteSigningOutcomeUnknownException('timeout after sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'uncertain-then-deleted');
		$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->asAdmin(function (): void {
			$current = $this->store->get($this->integration->id);
			$disabled = $this->store->setEnabled($current->id, $current->revision, false);
			$this->store->softDelete($disabled->id, $disabled->revision);
		});

		$continued = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$status = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $continued['session']['status']);
		self::assertSame(SessionState::UNCERTAIN->value, $status['status'] ?? null);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testTheStatusOfACompletedSigningCanBeRecoveredBySessionOrAttempt(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'completed-attempt');
		$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		$bySession = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$byAttempt = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, '', 'completed-attempt');

		self::assertSame(SessionState::COMPLETED->value, $bySession['status'] ?? null);
		self::assertSame($session['id'], $byAttempt['id'] ?? null);
	}

	public function testTheStatusOfAnExpiredPreparationReleasesTheSignerForANewAttempt(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'expired-attempt');
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute', new \DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$session['id'])))
			->executeStatement();

		$status = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, '', 'expired-attempt');
		$again = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'after-expiry-attempt');

		self::assertSame(SessionState::EXPIRED->value, $status['status'] ?? null);
		self::assertNotSame($session['id'], $again['id']);
	}

	public function testTheStatusOfAnotherSignersSessionIsNotDisclosed(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'private-attempt');
		$other = $this->guestSignRequest('workflow-curious-guest@example.org');

		self::assertNull($workflow->status($other->getUuid(), 'emailToken', 'workflow-curious-guest@example.org', self::SIGNING_CODE, (string)$session['id']));
		self::assertNull($workflow->status($other->getUuid(), 'emailToken', 'workflow-curious-guest@example.org', self::SIGNING_CODE, '', 'private-attempt'));
	}

	/** @return array<string, array{string, string}> */
	public static function invalidStatusReferences(): array {
		return [
			'session and attempt together' => [str_repeat('a', 32), 'attempt'],
			'malformed session' => ['not-a-session', ''],
			'oversized attempt' => ['', str_repeat('a', 129)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidStatusReferences')]
	public function testAnInvalidStatusReferenceIsRejected(string $sessionId, string $attemptId): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->workflow()->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $sessionId, $attemptId);
	}

	/** @return array<string, int|string> */
	private function receivedSignature(string $attemptId): array {
		$session = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', $attemptId);
		$sessions = Server::get(SessionStore::class);
		$source = Server::get(DocumentSource::class)->get(Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId()));
		$actor = 'sign-request:' . $this->signRequest->getId();
		$id = (string)$session['id'];
		$ready = $sessions->advance($id, $actor, (int)$session['revision'], SessionState::READY_TO_SIGN, $source->revision, $source->pdf, $this->signerPem);
		$prepared = $sessions->resume($id, $actor, $source->revision, $source->pdf, $this->signerPem);
		$reservation = $sessions->claimSigning($id, $actor, (int)$ready['revision'], $source->revision, $source->pdf, $this->signerPem);
		$signature = (new SyntheticRemoteSigner($this->signerKey))->sign($prepared->upstream->payload,
			new RemoteCertificate('signing-credential', new SigningCertificateDto($this->signerPem)));
		$sessions->recordReservedSignature($reservation, $signature->bytes);
		return $sessions->get($id, $actor);
	}

	private function asAdmin(callable $operation): void {
		$session = Server::get(IUserSession::class);
		$session->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
		try {
			$operation();
		} finally {
			$session->setUser(null);
		}
	}

	public function testAPdfOverThePreparationBudgetIsRefusedBeforeAnyProviderCall(): void {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . str_repeat("\n", PreparedStateCodec::MAX_SOURCE_BYTES));

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'large-attempt');
			self::fail('A PDF over the preparation budget must be refused');
		} catch (ExternalSigningPreparationTooLargeException) {
		}
		self::assertSame(0, $this->providers->discovery->calls);
		self::assertSame(0, $this->sessionCount());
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
