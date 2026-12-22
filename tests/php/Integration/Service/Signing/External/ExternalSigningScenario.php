<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Service\Signing\External\CredentialEligibility;
use OCA\Libresign\Service\Signing\External\CredentialSelection;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\External\SigningOperation;
use OCA\Libresign\Service\Signing\External\Workflow;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

trait ExternalSigningScenario {
	use SignRequestFixtures;
	use SyntheticSigningKeys;
	use SyntheticTimestamps;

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

	private function setUpScenario(): void {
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
		$this->useProviders($this->providers);
	}

	private function useProviders(RemoteSigningProviders $providers): void {
		foreach ([CredentialSelection::class, IntegrationAccess::class, RemoteSigningProviders::class] as $replaced) {
			$this->restoreService($replaced);
		}
		$access = new IntegrationAccess(
			Server::get(ExternalIntegrationStore::class),
			Server::get(ExternalIntegrationAvailability::class),
			Server::get(ExternalSigningDriverCatalog::class),
			Server::get(PolicyService::class),
			$providers,
			Server::get(NativeSigningRequirements::class),
		);
		$this->overwriteService(IntegrationAccess::class, $access);
		$this->overwriteService(CredentialSelection::class,
			new CredentialSelection(Server::get(Authorization::class), $access, Server::get(CredentialEligibility::class)));
		$this->overwriteService(RemoteSigningProviders::class, $providers);
	}

	private function useTimestampAuthority(SyntheticTimestampAuthority $authority): void {
		Server::get(SigningOperation::class);
		$this->timestampUrl = 'https://tsa.example.org';
		$this->overwriteService(DocumentTimestamper::class, $this->timestamper($authority));
		$operation = \OC::$server->getRegisteredAppContainer('libresign')->resolve(SigningOperation::class);
		$this->overwriteService(SigningOperation::class, $operation);
	}

	private function tearDownScenario(): void {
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
		}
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
