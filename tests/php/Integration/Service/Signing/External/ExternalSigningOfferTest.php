<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\ExternalSigningOffer;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Tests\Integration\TestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * @group DB
 */
final class ExternalSigningOfferTest extends TestCase {
	private const string ADMIN = 'external-signing-offer-admin';
	private const string OWNER = 'external-signing-offer-owner';
	private const int SIGN_REQUEST_ID = 76543;
	private const string SOURCE_PDF = 'synthetic-offer-source-pdf';
	private const string SOURCE_REVISION = 'file-offer-etag';

	private IDBConnection $db;
	private ExternalIntegrationStore $store;
	private PolicyService $policies;
	private SessionStore $sessions;
	private ExternalSigningOffer $offer;
	private ExperimentalFeaturesService $experimentalFeatures;
	private bool $experimentalFeaturesEnabled = true;
	private string $certificate;
	/** @var list<string> */
	private array $createdIntegrations = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', true);
		$admin = $this->createAccount(self::ADMIN, 'password', 'admin');
		$this->createAccount(self::OWNER, 'password', 'external-signing-offer-group');
		self::assertTrue(Server::get(IGroupManager::class)->isAdmin(self::ADMIN));
		Server::get(IUserSession::class)->setUser($admin);
		$this->db = Server::get(IDBConnection::class);
		$this->policies = Server::get(PolicyService::class);
		$this->policies->clearSystem(ExternalSigningPolicy::KEY);
		$this->store = Server::get(ExternalIntegrationStore::class);
		$experimentalFeatures = $this->createMock(ExperimentalFeaturesService::class);
		$experimentalFeatures->method('isEnabled')->willReturnCallback(fn (): bool => $this->experimentalFeaturesEnabled);
		$this->sessions = new SessionStore(
			$this->db,
			Server::get(ICrypto::class),
			$experimentalFeatures,
			$this->store,
			new DatabasePacketLimit($this->db),
		);
		$this->experimentalFeatures = $experimentalFeatures;
		$this->offer = $this->offer($this->policies, $this->sessions, Server::get(LoggerInterface::class));
		$this->certificate = $this->selfSignedCertificate();
	}

	#[\Override]
	public function tearDown(): void {
		try {
			Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			foreach ($this->createdIntegrations as $integrationId) {
				$qb = $this->db->getQueryBuilder();
				$rows = $qb->select('public_id')->from('libresign_ext_sign_session')
					->where($qb->expr()->eq('integration_id', $qb->createNamedParameter($integrationId)))
					->executeQuery();
				$sessionIds = $rows->fetchAll(\PDO::FETCH_COLUMN);
				$rows->closeCursor();
				foreach ($sessionIds as $sessionId) {
					foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt', 'libresign_ext_sign_session'] as $table) {
						$column = $table === 'libresign_ext_sign_session' ? 'public_id' : 'session_id';
						$qb = $this->db->getQueryBuilder();
						$qb->delete($table)
							->where($qb->expr()->eq($column, $qb->createNamedParameter((string)$sessionId)))
							->executeStatement();
					}
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_signing_integration')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($integrationId)))
					->executeStatement();
			}
		} finally {
			parent::tearDown();
		}
	}

	public function testNothingIsToldWhileExperimentalFeaturesAreOff(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration();
		$this->experimentalFeaturesEnabled = false;

		self::assertNull($this->offer->forSigner($this->file(), $this->signRequest(), true));
	}

	public function testSignerWhoseTurnItIsIsOfferedExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration();

		self::assertSame(
			['offered' => true, 'unresolved' => false],
			$this->offer->forSigner($this->file(), $this->signRequest(), true),
		);
	}

	public function testSignerWhoseTurnItIsNotIsNotOfferedExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration();

		self::assertSame(
			['offered' => false, 'unresolved' => false],
			$this->offer->forSigner($this->file(), $this->signRequest(), false),
		);
	}

	public function testSignerIsNotOfferedExternalSigningWhenThePolicyDeniesIt(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);
		$this->enabledIntegration();

		self::assertSame(
			['offered' => false, 'unresolved' => false],
			$this->offer->forSigner($this->file(), $this->signRequest(), true),
		);
	}

	public function testAPreparedSignatureThatWasNeverSubmittedDoesNotHoldTheSigner(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->createSession($this->enabledIntegration());

		self::assertFalse($this->offer->forSigner($this->file(), $this->signRequest(), true)['unresolved']);
	}

	public function testASubmittedSignatureHoldsTheSignerEvenWhenItIsNotOfferedAnymore(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->submitSignature($this->createSession($this->enabledIntegration()));
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);

		self::assertSame(
			['offered' => false, 'unresolved' => true],
			$this->offer->forSigner($this->file(), $this->signRequest(), true),
		);
	}

	public function testASubmittedSignatureOfAnotherSignerDoesNotHoldThisOne(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->submitSignature($this->createSession($this->enabledIntegration()));
		$otherSigner = new SignRequest();
		$otherSigner->setId(self::SIGN_REQUEST_ID + 1);

		self::assertFalse($this->offer->forSigner($this->file(), $otherSigner, true)['unresolved']);
	}

	public function testASubmittedSignatureStillHoldsTheSignerWhenTheOfferCannotBeChecked(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->submitSignature($this->createSession($this->enabledIntegration()));
		$brokenPolicies = $this->createMock(PolicyService::class);
		$brokenPolicies->method('resolveForUserId')->willThrowException(new \RuntimeException('policy storage is gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('Could not check whether external signing is offered', ['exceptionClass' => \RuntimeException::class]);

		self::assertSame(
			['offered' => false, 'unresolved' => true],
			$this->offer($brokenPolicies, $this->sessions, $logger)->forSigner($this->file(), $this->signRequest(), true),
		);
	}

	public function testTheSignerIsShownHeldWhenThePendingSignatureCannotBeChecked(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration();
		$brokenDatabase = $this->createMock(IDBConnection::class);
		$brokenDatabase->method('getQueryBuilder')->willThrowException(new \RuntimeException('database is gone'));
		$brokenSessions = new SessionStore($brokenDatabase, Server::get(ICrypto::class), $this->experimentalFeatures,
			$this->store, new DatabasePacketLimit($this->db));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('Could not check whether an external signature holds the signer', ['exceptionClass' => \RuntimeException::class]);

		self::assertSame(
			['offered' => true, 'unresolved' => true],
			$this->offer($this->policies, $brokenSessions, $logger)->forSigner($this->file(), $this->signRequest(), true),
		);
	}

	private function offer(PolicyService $policies, SessionStore $sessions, LoggerInterface $logger): ExternalSigningOffer {
		$alwaysEnabled = new ExperimentalFeaturesService($this->getMockAppConfig());
		return new ExternalSigningOffer(
			$this->experimentalFeatures,
			new IntegrationAccess(
				$this->store,
				new ExternalIntegrationAvailability($alwaysEnabled),
				new ExternalSigningDriverCatalog($alwaysEnabled, Server::get(CscDriver::class)),
				$policies,
				new SelectiveRemoteSigningProviders(),
				Server::get(NativeSigningRequirements::class),
			),
			$sessions,
			$logger,
		);
	}

	private function actor(): string {
		return 'sign-request:' . self::SIGN_REQUEST_ID;
	}

	private function file(): File {
		$file = new File();
		$file->setId(76542);
		$file->setUserId(self::OWNER);
		return $file;
	}

	private function signRequest(): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId(self::SIGN_REQUEST_ID);
		$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::SIGNER_CHOICE->value]);
		return $signRequest;
	}

	private function enabledIntegration(): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, 'Offered service', ['baseUrl' => 'https://csc.example.org/csc/v1'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	/** @return array<string, int|string> */
	private function createSession(ExternalIntegrationRecord $integration): array {
		return $this->sessions->create(
			$this->actor(),
			self::SIGN_REQUEST_ID,
			'synthetic-offer-attempt',
			$integration,
			'synthetic-credential',
			$this->certificate,
			self::SOURCE_REVISION,
			self::SOURCE_PDF,
			new PreparedExternalOperation(
				new PreparedExternalSignature(
					new ExternalSigningPayload(
						base64_encode(hash('sha256', 'signed-attributes:' . self::SOURCE_PDF, true)),
						SigningInputType::Digest,
						HashAlgorithm::Sha256,
						SignatureAlgorithm::RsaPkcs1V15,
						SignatureEncoding::RsaPkcs1,
					),
					'{"unsignedPdf":"synthetic-opaque-state","schemaVersion":1}',
				),
				hash('sha256', self::SOURCE_PDF),
			),
			new \DateTimeImmutable('+1 hour'),
		);
	}

	/** @param array<string, int|string> $session */
	private function submitSignature(array $session): void {
		$ready = $this->sessions->advance((string)$session['id'], $this->actor(), (int)$session['revision'],
			SessionState::READY_TO_SIGN, self::SOURCE_REVISION, self::SOURCE_PDF, $this->certificate);
		$this->sessions->claimSigning((string)$ready['id'], $this->actor(), (int)$ready['revision'],
			self::SOURCE_REVISION, self::SOURCE_PDF, $this->certificate);
	}

	private function selfSignedCertificate(): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		$csr = openssl_csr_new(['commonName' => 'Synthetic offer session'], $key);
		self::assertNotFalse($csr);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($certificate);
		$pem = '';
		self::assertTrue(openssl_x509_export($certificate, $pem));
		return $pem;
	}
}
