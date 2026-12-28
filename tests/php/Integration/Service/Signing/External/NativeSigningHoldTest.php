<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\NativeSigningHold;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Tests\Integration\TestCase;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * @group DB
 */
final class NativeSigningHoldTest extends TestCase {
	use FreshLibresignServices;

	private const int SIGN_REQUEST_ID = 87654;
	private const string SOURCE_PDF = 'synthetic-hold-source-pdf';
	private const string SOURCE_REVISION = 'file-hold-etag';

	private IDBConnection $db;
	private ExternalIntegrationStore $integrations;
	private SessionStore $sessions;
	private bool $experimentalFeaturesEnabled = true;
	/** @var list<string> */
	private array $createdIntegrations = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->forgetServicesResolvedByOtherTests();
		$this->db = Server::get(IDBConnection::class);
		$this->integrations = Server::get(ExternalIntegrationStore::class);
		$this->sessions = $this->sessionStore($this->db);
	}

	#[\Override]
	public function tearDown(): void {
		try {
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

	public function testASignerWithoutExternalSessionCanSignNatively(): void {
		$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest());

		$this->addToAssertionCount(1);
	}

	public function testASignerHeldByAnExternalSessionCannotSignNatively(): void {
		$this->uncertainSession();

		try {
			$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest());
			self::fail('Native signing was allowed while an external signature may exist');
		} catch (LibresignException $exception) {
			self::assertSame(NativeSigningHold::HELD_BY_EXTERNAL_SIGNING, $exception->getCode());
			self::assertSame('An external signature of this document is still pending. Check its status before signing again.', $exception->getMessage());
		}
	}

	public function testTheHoldStaysWhileExperimentalFeaturesAreOff(): void {
		$this->uncertainSession();
		$this->experimentalFeaturesEnabled = false;

		$this->expectExceptionCode(NativeSigningHold::HELD_BY_EXTERNAL_SIGNING);
		$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest());
	}

	public function testASignerReleasedByTheOperatorCanSignNatively(): void {
		$uncertain = $this->uncertainSession();
		$this->moveExpiryToThePast((string)$uncertain['id']);
		$this->sessions->abandonForOperator((string)$uncertain['id'], (int)$uncertain['revision']);
		$abandoned = $this->sessions->get((string)$uncertain['id'], $this->actor());
		$this->sessions->releaseForOperator((string)$abandoned['id'], (int)$abandoned['revision']);

		$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest());

		$this->addToAssertionCount(1);
	}

	public function testNativeSigningIsRefusedWhenTheHoldCannotBeChecked(): void {
		$brokenDatabase = $this->createMock(IDBConnection::class);
		$brokenDatabase->method('getQueryBuilder')->willThrowException(new \RuntimeException('database is gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('Could not check external signing before native signing', ['exceptionClass' => \RuntimeException::class]);

		try {
			$this->hold($this->sessionStore($brokenDatabase), $logger)->assertNativeSigningAllowed($this->signRequest());
			self::fail('Native signing was allowed without checking external signing');
		} catch (LibresignException $exception) {
			self::assertSame(NativeSigningHold::CHECK_UNAVAILABLE, $exception->getCode());
		}
	}

	public function testASignerTheRequesterRequiresToSignExternallyCannotSignNatively(): void {
		try {
			$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE));
			self::fail('Native signing was allowed although the requester asked for an external signature');
		} catch (LibresignException $exception) {
			self::assertSame(NativeSigningHold::EXTERNAL_SIGNING_REQUIRED, $exception->getCode());
			self::assertSame('The person who requested this signature asked you to sign with a certificate from an external signing service.', $exception->getMessage());
		}
	}

	public function testTheRequiredExternalSignatureStaysWhileExperimentalFeaturesAreOff(): void {
		$this->experimentalFeaturesEnabled = false;

		$this->expectExceptionCode(NativeSigningHold::EXTERNAL_SIGNING_REQUIRED);
		$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE));
	}

	/** @return array<string, array{RequestedSigningMethod}> */
	public static function requirementsThatAllowNativeSigning(): array {
		return [
			'LibreSign' => [RequestedSigningMethod::LIBRESIGN],
			'signer chooses' => [RequestedSigningMethod::SIGNER_CHOICE],
		];
	}

	#[DataProvider('requirementsThatAllowNativeSigning')]
	public function testASignerTheRequesterLetsSignWithLibreSignCanSignNatively(RequestedSigningMethod $requirement): void {
		$this->hold($this->sessions)->assertNativeSigningAllowed($this->signRequest($requirement));

		$this->addToAssertionCount(1);
	}

	private function hold(SessionStore $sessions, ?LoggerInterface $logger = null): NativeSigningHold {
		return new NativeSigningHold(
			$sessions,
			Server::get(IFactory::class)->get('libresign', 'en'),
			$logger ?? Server::get(LoggerInterface::class),
		);
	}

	private function sessionStore(IDBConnection $db): SessionStore {
		$experimentalFeatures = $this->createMock(ExperimentalFeaturesService::class);
		$experimentalFeatures->method('isEnabled')->willReturnCallback(fn (): bool => $this->experimentalFeaturesEnabled);
		return new SessionStore(
			$db,
			Server::get(ICrypto::class),
			$experimentalFeatures,
			$this->integrations,
			new DatabasePacketLimit($this->db),
		);
	}

	private function actor(): string {
		return 'sign-request:' . self::SIGN_REQUEST_ID;
	}

	private function signRequest(?RequestedSigningMethod $requestedSigningMethod = null): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId(self::SIGN_REQUEST_ID);
		if ($requestedSigningMethod instanceof \OCA\Libresign\Service\Signing\RequestedSigningMethod) {
			$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => $requestedSigningMethod->value]);
		}
		return $signRequest;
	}

	/** @return array<string, int|string> */
	private function uncertainSession(): array {
		$created = $this->integrations->create('csc', 'Held service', ['baseUrl' => 'https://csc.example.org/csc/v1'], []);
		$this->createdIntegrations[] = $created->id;
		$integration = $this->integrations->setEnabled($created->id, $created->revision, true);
		$certificate = $this->selfSignedCertificate();
		$session = $this->sessions->create(
			$this->actor(),
			self::SIGN_REQUEST_ID,
			'synthetic-hold-attempt',
			$integration,
			'synthetic-credential',
			$certificate,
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
		$ready = $this->sessions->advance((string)$session['id'], $this->actor(), (int)$session['revision'],
			SessionState::READY_TO_SIGN, self::SOURCE_REVISION, self::SOURCE_PDF, $certificate);
		$reservation = $this->sessions->claimSigning((string)$ready['id'], $this->actor(), (int)$ready['revision'],
			self::SOURCE_REVISION, self::SOURCE_PDF, $certificate);
		$pending = $this->sessions->get($reservation->sessionId, $this->actor());
		return $this->sessions->advance((string)$pending['id'], $this->actor(), (int)$pending['revision'],
			SessionState::UNCERTAIN, self::SOURCE_REVISION, self::SOURCE_PDF, $certificate);
	}

	private function moveExpiryToThePast(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute', new \DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeStatement();
	}

	private function selfSignedCertificate(): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		$csr = openssl_csr_new(['commonName' => 'Synthetic hold session'], $key);
		self::assertNotFalse($csr);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($certificate);
		$pem = '';
		self::assertTrue(openssl_x509_export($certificate, $pem));
		return $pem;
	}
}
