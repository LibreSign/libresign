<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Controller;

use OCA\Libresign\Controller\ExternalSigningIntegrationsController;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\ExternalIntegrationAdministration;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class ExternalSigningIntegrationsControllerTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private ExternalSigningIntegrationsController $controller;
	private IDBConnection $db;
	private ExperimentalFeaturesService $features;
	/** @var list<string> */
	private array $createdSessions = [];
	/** @var list<string> */
	private array $created = [];

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('system-admin-fixture');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('system-admin-fixture')->willReturn(true);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn(true);
		$this->features = $features;

		$this->controller = new ExternalSigningIntegrationsController(
			$this->createStub(IRequest::class),
			$session,
			$groups,
			$features,
			new ExternalSigningDriverCatalog($features, new CscDriver($this->createStub(IL10N::class))),
			Server::get(ExternalIntegrationAdministration::class),
			Server::get(\Psr\Log\LoggerInterface::class),
		);
	}

	public function tearDown(): void {
		try {
			foreach ($this->createdSessions as $sessionId) {
				foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
						->executeStatement();
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_ext_sign_session')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)))
					->executeStatement();
			}
			foreach ($this->created as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_signing_integration')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
					->executeStatement();
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Exercise the HTTP-shaped controller with the actual catalog, DB,
	 * encryption layer and optimistic revisions, not just service mocks.
	 */
	public function testMultiInstanceCrudSecretRedactionAndConcurrentUpdate(): void {
		$first = $this->create('Primary', 'one', 'synthetic-sensitive-token');
		$second = $this->create('Secondary', 'two');

		self::assertNotSame($first['id'], $second['id']);
		self::assertSame('csc-v1', $first['driverId']);
		self::assertFalse($first['enabled']);
		self::assertSame([['key' => 'accessToken', 'isConfigured' => true]], $first['secretFields']);
		self::assertSame([['key' => 'accessToken', 'isConfigured' => false]], $second['secretFields']);
		self::assertStringNotContainsString('synthetic-sensitive-token', json_encode($first, JSON_THROW_ON_ERROR));

		$list = $this->controller->index();
		self::assertSame(Http::STATUS_OK, $list->getStatus());
		$ids = array_column($list->getData()['items'], 'id');
		self::assertContains($first['id'], $ids);
		self::assertContains($second['id'], $ids);
		self::assertStringNotContainsString('synthetic-sensitive-token', json_encode($list->getData(), JSON_THROW_ON_ERROR));

		$read = $this->controller->show($first['id']);
		self::assertSame(Http::STATUS_OK, $read->getStatus());
		self::assertSame($first['secretFields'], $read->getData()['secretFields']);

		$updated = $this->controller->update($first['id'], $first['revision'], 'Renamed');
		self::assertSame(Http::STATUS_OK, $updated->getStatus());
		self::assertSame('Renamed', $updated->getData()['name']);
		self::assertSame($first['secretFields'], $updated->getData()['secretFields']);
		self::assertSame($first['revision'] + 1, $updated->getData()['revision']);

		$stale = $this->controller->update($first['id'], $first['revision'], 'Overwritten', null, ['accessToken' => 'stale-secret']);
		self::assertSame(Http::STATUS_CONFLICT, $stale->getStatus());
		self::assertSame('Renamed', $this->controller->show($first['id'])->getData()['name']);
		self::assertStringNotContainsString('stale-secret', json_encode($stale->getData(), JSON_THROW_ON_ERROR));

		$cleared = $this->controller->update(
			$first['id'], $updated->getData()['revision'], null, null, ['accessToken' => null],
		);
		self::assertSame(Http::STATUS_OK, $cleared->getStatus());
		self::assertSame([['key' => 'accessToken', 'isConfigured' => false]], $cleared->getData()['secretFields']);

		$enabled = $this->controller->enable($first['id'], $cleared->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $enabled->getStatus());
		self::assertTrue($enabled->getData()['enabled']);

		$disabled = $this->controller->disable($first['id'], $enabled->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $disabled->getStatus());
		self::assertFalse($disabled->getData()['enabled']);

		$deleted = $this->controller->destroy($first['id'], $disabled->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $deleted->getStatus());
		self::assertSame(['deleted' => true], $deleted->getData());
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->show($first['id'])->getStatus());
		self::assertSame(Http::STATUS_OK, $this->controller->show($second['id'])->getStatus());
	}

	public function testUnreadableSecretDoesNotBreakReadDisableOrRecovery(): void {
		$created = $this->create('Broken', 'broken', 'synthetic-secret');
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_signing_integration')
			->set('secrets_enc', $qb->createNamedParameter('unrecoverable-ciphertext'))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($created['id'])))
			->executeStatement();
		$read = $this->controller->show($created['id']);
		self::assertSame(Http::STATUS_OK, $read->getStatus());
		self::assertSame([['key' => 'accessToken', 'isConfigured' => false]], $read->getData()['secretFields']);
		$disabled = $this->controller->disable($created['id'], $created['revision']);
		self::assertSame(Http::STATUS_OK, $disabled->getStatus());
		$updated = $this->controller->update($created['id'], $disabled->getData()['revision'],
			null, null, ['accessToken' => 'replacement-synthetic']);
		self::assertSame(Http::STATUS_OK, $updated->getStatus());
		self::assertSame([['key' => 'accessToken', 'isConfigured' => true]], $updated->getData()['secretFields']);
		self::assertSame(Http::STATUS_CONFLICT,
			$this->controller->update($created['id'], $created['revision'], 'stale')->getStatus());
	}

	public function testInvalidPublicSecretAndUnsafeEndpointAreRejected(): void {
		$response = $this->controller->create(
			'csc-v1', 'Invalid', ['baseUrl' => 'http://127.0.0.1'],
			['accessToken' => 'must-not-appear'],
		);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertStringNotContainsString('must-not-appear', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}

	/** @return array<string, array{SessionState}> */
	public static function submittedStates(): array {
		return [
			'signing pending' => [SessionState::SIGNING_PENDING],
			'uncertain' => [SessionState::UNCERTAIN],
			'signature received' => [SessionState::SIGNATURE_RECEIVED],
			'completing' => [SessionState::COMPLETING],
		];
	}

	#[DataProvider('submittedStates')]
	public function testSubmittedSigningSessionNeverBlocksIntegrationAdministration(SessionState $state): void {
		$created = $this->create('In use', 'in-use', 'synthetic-token');
		$enabled = $this->controller->enable($created['id'], $created['revision'])->getData();
		$sessionId = $this->startSubmittedSession($enabled['id'], $state);

		$updated = $this->controller->update($enabled['id'], $enabled['revision'], 'Rotated', null, ['accessToken' => 'rotated-token']);
		self::assertSame(Http::STATUS_OK, $updated->getStatus());
		self::assertSame($state->value, $this->sessionStatus($sessionId));
		$disabled = $this->controller->disable($enabled['id'], $updated->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $disabled->getStatus());
		self::assertSame($state->value, $this->sessionStatus($sessionId));
		$reenabled = $this->controller->enable($enabled['id'], $disabled->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $reenabled->getStatus());
		self::assertSame($state->value, $this->sessionStatus($sessionId));
		$deleted = $this->controller->destroy($enabled['id'], $reenabled->getData()['revision']);
		self::assertSame(Http::STATUS_OK, $deleted->getStatus());
		self::assertSame($state->value, $this->sessionStatus($sessionId));
	}

	private function sessionStatus(string $sessionId): string {
		$qb = $this->db->getQueryBuilder();
		return (string)$qb->select('status')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)))
			->executeQuery()->fetchOne();
	}

	private function startSubmittedSession(string $integrationId, SessionState $state): string {
		$sessions = new SessionStore($this->db, Server::get(ICrypto::class), $this->features, Server::get(ExternalIntegrationStore::class), new DatabasePacketLimit($this->db));
		$certificate = $this->syntheticCertificate();
		$pdf = 'synthetic-source-pdf';
		$prepared = new PreparedExternalOperation(
			new PreparedExternalSignature(
				new ExternalSigningPayload(
					base64_encode(hash('sha256', $pdf, true)),
					SigningInputType::Digest,
					HashAlgorithm::Sha256,
					SignatureAlgorithm::RsaPkcs1V15,
					SignatureEncoding::RsaPkcs1,
				),
				'synthetic-opaque-state',
			),
			hash('sha256', $pdf),
		);
		$session = $sessions->create(
			'synthetic-user', random_int(100000, 999999), 'synthetic-attempt',
			Server::get(ExternalIntegrationStore::class)->get($integrationId),
			'synthetic-credential', $certificate, 'synthetic-revision', $pdf, $prepared,
			new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$session['id'];
		$context = ['synthetic-revision', $pdf, $certificate];
		$session = $sessions->advance((string)$session['id'], 'synthetic-user', (int)$session['revision'], SessionState::READY_TO_SIGN, ...$context);
		$reservation = $sessions->claimSigning((string)$session['id'], 'synthetic-user', (int)$session['revision'], ...$context);
		$session = $sessions->get($reservation->sessionId, 'synthetic-user');
		if ($state === SessionState::UNCERTAIN) {
			$session = $sessions->advance((string)$session['id'], 'synthetic-user', (int)$session['revision'], SessionState::UNCERTAIN, ...$context);
		}
		if (in_array($state, [SessionState::SIGNATURE_RECEIVED, SessionState::COMPLETING], true)) {
			$session = $sessions->receiveSignature((string)$session['id'], 'synthetic-user', (int)$session['revision'], 'synthetic-signature', ...$context);
		}
		if ($state === SessionState::COMPLETING) {
			$session = $sessions->reservePublication((string)$session['id'], 'synthetic-user', (int)$session['revision'], ...$context);
		}
		self::assertSame($state->value, $session['status']);
		return (string)$session['id'];
	}

	private function syntheticCertificate(): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'Synthetic signing session'], $key), null, $key, 1);
		$pem = '';
		openssl_x509_export($certificate, $pem);
		return $pem;
	}

	/** @return array<string, mixed> */
	private function create(string $name, string $suffix, ?string $secret = null): array {
		$secrets = $secret === null ? [] : ['accessToken' => $secret];
		$response = $this->controller->create('csc-v1', $name, ['baseUrl' => 'https://' . $suffix . '.example.org'], $secrets);
		self::assertSame(Http::STATUS_CREATED, $response->getStatus(), json_encode($response->getData(), JSON_THROW_ON_ERROR));
		$data = $response->getData();
		$this->created[] = $data['id'];
		return $data;
	}
}
