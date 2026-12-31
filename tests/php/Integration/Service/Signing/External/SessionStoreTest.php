<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Service\Signing\External\PublicationArtifact;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SubmissionReservation;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCA\Libresign\Vendor\Symfony\Component\Process\InputStream;
use OCA\Libresign\Vendor\Symfony\Component\Process\Process;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class SessionStoreTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private IDBConnection $db;
	private ExternalIntegrationStore $integrations;
	private SessionStore $sessions;
	private bool $enabled = true;
	/** @var list<string> */
	private array $createdIntegrations = [];
	/** @var list<string> */
	private array $createdSessions = [];
	/** @var list<int> */
	private array $createdSignRequests = [];
	private string $certificate;

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->integrations = Server::get(ExternalIntegrationStore::class);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$this->sessions = new SessionStore(
			$this->db,
			Server::get(ICrypto::class),
			$features,
			$this->integrations,
			new DatabasePacketLimit($this->db),
		);
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		$csr = openssl_csr_new(['commonName' => 'Synthetic signing session'], $key);
		self::assertNotFalse($csr);
		$signedCertificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($signedCertificate);
		$pem = '';
		self::assertTrue(openssl_x509_export($signedCertificate, $pem));
		$this->certificate = $pem;
	}

	public function tearDown(): void {
		try {
			foreach ($this->createdIntegrations as $integrationId) {
				$qb = $this->db->getQueryBuilder();
				$rows = $qb->select('public_id')->from('libresign_ext_sign_session')
					->where($qb->expr()->eq('integration_id', $qb->createNamedParameter($integrationId)))
					->executeQuery();
				while (($id = $rows->fetchOne()) !== false) {
					$this->createdSessions[] = (string)$id;
				}
				$rows->closeCursor();
			}
			foreach (array_unique($this->createdSessions) as $id) {
				foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
						->executeStatement();
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_ext_sign_session')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
					->executeStatement();
			}
			foreach ($this->createdSignRequests as $signRequestId) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_sign_request')
					->where($qb->expr()->eq('id', $qb->createNamedParameter($signRequestId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
			foreach ($this->createdIntegrations as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_signing_integration')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
					->executeStatement();
			}
		} finally {
			parent::tearDown();
		}
	}

	private function artifactCleanup(): \OCA\Libresign\Service\Signing\External\PublicationArtifactCleanup {
		return new \OCA\Libresign\Service\Signing\External\PublicationArtifactCleanup($this->sessions,
			Server::get(\OCA\Libresign\Db\FileMapper::class),
			Server::get(\OCP\Files\IRootFolder::class), Server::get(\OCP\IUserManager::class),
			Server::get(\OCA\Libresign\Service\Signing\External\PublicationLock::class),
			Server::get(\OCA\Libresign\Service\Signing\External\FileOwnerSession::class),
			Server::get(\OCA\Libresign\Service\Signing\External\SignedFileWriter::class),
			Server::get(\Psr\Log\LoggerInterface::class));
	}

	private function integration(): ExternalIntegrationRecord {
		$record = $this->integrations->create('csc', 'Synthetic CSC', ['serviceUrl' => 'https://example.invalid'], []);
		$this->createdIntegrations[] = $record->id;
		return $this->integrations->setEnabled($record->id, $record->revision, true);
	}

	private function prepared(string $pdf): PreparedExternalOperation {
		return new PreparedExternalOperation(
			new PreparedExternalSignature(
				new ExternalSigningPayload(
					base64_encode(hash('sha256', 'signed-attributes:' . $pdf, true)),
					SigningInputType::Digest,
					HashAlgorithm::Sha256,
					SignatureAlgorithm::RsaPkcs1V15,
					SignatureEncoding::RsaPkcs1,
				),
				'{"unsignedPdf":"synthetic-opaque-state","schemaVersion":1}',
			),
			hash('sha256', $pdf),
			strlen($pdf),
		);
	}

	/** @return array<string, int|string> */
	private function create(?ExternalIntegrationRecord $integration = null, string $pdf = 'synthetic-source-pdf', ?\DateTimeImmutable $expires = null): array {
		$record = $integration ?? $this->integration();
		$session = $this->sessions->create(
			'synthetic-user',
			12345,
			'synthetic-authorized-attempt',
			$record,
			'synthetic-credential',
			$this->certificate,
			'file-123-etag-456',
			$pdf,
			$this->prepared($pdf),
			$expires ?? new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = $session['id'];
		return $session;
	}

	/** @param array<string, int|string> $row */
	private function claim(array $row): array {
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		return $this->sessions->get($reservation->sessionId, $reservation->actorId);
	}

	private function reserve(array $row): array {
		return $this->sessions->reservePublication((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	private function advance(array $row, SessionState $state, string $pdf = 'synthetic-source-pdf'): array {
		return $this->sessions->advance(
			(string)$row['id'], 'synthetic-user', (int)$row['revision'], $state,
			'file-123-etag-456', $pdf, $this->certificate,
		);
	}

	public function testEncryptedPreparedDataSurvivesNewServiceInstanceWithoutUnserialize(): void {
		$row = $this->create();
		$qb = $this->db->getQueryBuilder();
		$encrypted = (string)$qb->select('prepared_enc')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchOne();
		$this->assertNotSame('', $encrypted);
		$this->assertStringNotContainsString('synthetic-opaque-state', $encrypted);
		$this->assertStringNotContainsString('synthetic-opaque-state', json_encode($row, JSON_THROW_ON_ERROR));
		$this->assertStringNotContainsString('synthetic-source-pdf', json_encode($row, JSON_THROW_ON_ERROR));

		$second = new SessionStore(
			$this->db, Server::get(ICrypto::class),
			new ExperimentalFeaturesService($this->createEnabledAppConfig()),
			$this->integrations,
			new DatabasePacketLimit($this->db),
		);
		$restored = $second->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->assertSame($this->prepared('synthetic-source-pdf')->upstream->state, $restored->upstream->state);
		$this->assertSame($this->prepared('synthetic-source-pdf')->upstream->payload->inputBase64, $restored->upstream->payload->inputBase64);
	}

	private function createEnabledAppConfig(): \OCP\IAppConfig {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueBool')->willReturn(true);
		return $config;
	}

	public function testResumeInSeparatePhpProcess(): void {
		$row = $this->create();
		$script = tempnam(sys_get_temp_dir(), 'ls-session-');
		$certificateFile = tempnam(sys_get_temp_dir(), 'ls-cert-');
		self::assertIsString($script);
		self::assertIsString($certificateFile);
		try {
			file_put_contents($certificateFile, $this->certificate);
			file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('libresign');
$gate = new class(\OCP\Server::get(\OCP\IAppConfig::class)) extends \OCA\Libresign\Service\ExperimentalFeaturesService {
	public function isEnabled(): bool { return true; }
};
$store = new \OCA\Libresign\Service\Signing\External\SessionStore(
	\OCP\Server::get(\OCP\IDBConnection::class),
	\OCP\Server::get(\OCP\Security\ICrypto::class),
	$gate,
	\OCP\Server::get(\OCA\Libresign\Service\Signing\ExternalIntegrationStore::class),
	new \OCA\Libresign\Service\Signing\External\DatabasePacketLimit(\OCP\Server::get(\OCP\IDBConnection::class)),
);
$prepared = $store->resume($argv[2], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', file_get_contents($argv[3]));
echo hash('sha256', $prepared->upstream->state);
PHP);
			$worker = $this->sessionWorker($script, (string)$row['id'], $certificateFile);
			$this->assertSame(0, $worker->run(), $worker->getErrorOutput());
			$this->assertSame(hash('sha256', $this->prepared('synthetic-source-pdf')->upstream->state), trim($worker->getOutput()));
		} finally {
			@unlink($script);
			@unlink($certificateFile);
		}
	}

	public function testConcurrentPhpProcessesHaveOnlyOneSigningClaim(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$script = tempnam(sys_get_temp_dir(), 'ls-concurrent-');
		$certificateFile = tempnam(sys_get_temp_dir(), 'ls-cert-');
		self::assertIsString($script);
		self::assertIsString($certificateFile);
		try {
			file_put_contents($certificateFile, $this->certificate);
			file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('libresign');
$gate = new class(\OCP\Server::get(\OCP\IAppConfig::class)) extends \OCA\Libresign\Service\ExperimentalFeaturesService {
	public function isEnabled(): bool { return true; }
};
$store = new \OCA\Libresign\Service\Signing\External\SessionStore(
	\OCP\Server::get(\OCP\IDBConnection::class),
	\OCP\Server::get(\OCP\Security\ICrypto::class),
	$gate,
	\OCP\Server::get(\OCA\Libresign\Service\Signing\ExternalIntegrationStore::class),
	new \OCA\Libresign\Service\Signing\External\DatabasePacketLimit(\OCP\Server::get(\OCP\IDBConnection::class)),
);
$id = $argv[2];
$current = $store->get($id, 'synthetic-user');
echo "READY\n";
fflush(STDOUT);
if (fgets(STDIN) !== "GO\n") { exit(9); }
try {
	$store->claimSigning($id, 'synthetic-user', (int)$current['revision'],
		'file-123-etag-456', 'synthetic-source-pdf', file_get_contents($argv[3]));
	echo "CLAIMED\n";
} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
	echo "CONFLICT\n";
} catch (\OCP\DB\Exception $e) {
	$db = \OCP\Server::get(\OCP\IDBConnection::class);
	if (in_array($e->getReason(), [\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT], true)
		|| ($db->getDatabaseProvider() === 'sqlite' && str_contains(strtolower($e->getMessage()), 'database is locked'))) {
		echo "CONTENTION\n";
	} else {
		throw $e;
	}
}
PHP);
			$outcomes = $this->raceWorkers($script, (string)$row['id'], $certificateFile);
			$this->assertCount(1, array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'CLAIMED'));
			$this->assertCount(1, array_filter($outcomes, static fn (string $outcome): bool => in_array($outcome, ['CONFLICT', 'CONTENTION'], true)));
			$this->assertSame('signing_pending', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		} finally {
			@unlink($script);
			@unlink($certificateFile);
		}
	}

	#[DataProvider('completionSteps')]
	public function testConcurrentPhpProcessesCompleteEachStepOnlyOnce(SessionState $before, string $operation, SessionState $after, int $maximumSuccesses): void {
		$row = $this->submittedSession($before);
		$script = tempnam(sys_get_temp_dir(), 'ls-completion-');
		$certificateFile = tempnam(sys_get_temp_dir(), 'ls-cert-');
		self::assertIsString($script);
		self::assertIsString($certificateFile);
		try {
			file_put_contents($certificateFile, $this->certificate);
			file_put_contents($script, str_replace('COMPLETION_STEP', $operation, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('libresign');
$gate = new class(\OCP\Server::get(\OCP\IAppConfig::class)) extends \OCA\Libresign\Service\ExperimentalFeaturesService {
	public function isEnabled(): bool { return true; }
};
$store = new \OCA\Libresign\Service\Signing\External\SessionStore(
	\OCP\Server::get(\OCP\IDBConnection::class),
	\OCP\Server::get(\OCP\Security\ICrypto::class),
	$gate,
	\OCP\Server::get(\OCA\Libresign\Service\Signing\ExternalIntegrationStore::class),
	new \OCA\Libresign\Service\Signing\External\DatabasePacketLimit(\OCP\Server::get(\OCP\IDBConnection::class)),
);
$id = $argv[2];
$current = $store->get($id, 'synthetic-user');
echo "READY\n";
fflush(STDOUT);
if (fgets(STDIN) !== "GO\n") { exit(9); }
try {
	$store->COMPLETION_STEP($id, 'synthetic-user', (int)$current['revision'],
		'file-123-etag-456', 'synthetic-source-pdf', file_get_contents($argv[3]));
	echo "DONE\n";
} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
	echo "CONFLICT\n";
} catch (\OCP\DB\Exception $e) {
	$db = \OCP\Server::get(\OCP\IDBConnection::class);
	if (in_array($e->getReason(), [\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT], true)
		|| ($db->getDatabaseProvider() === 'sqlite' && str_contains(strtolower($e->getMessage()), 'database is locked'))) {
		echo "CONTENTION\n";
	} else {
		throw $e;
	}
}
PHP));
			$outcomes = $this->raceWorkers($script, (string)$row['id'], $certificateFile, overlapOnTheSession: true);
			$successes = count(array_keys($outcomes, 'DONE', true));
			$this->assertGreaterThanOrEqual(1, $successes);
			$this->assertLessThanOrEqual($maximumSuccesses, $successes);
			$this->assertEmpty(array_diff($outcomes, ['DONE', 'CONFLICT', 'CONTENTION']));
			$stored = $this->sessions->get((string)$row['id'], 'synthetic-user');
			$this->assertSame($after->value, $stored['status']);
			$this->assertSame((int)$row['revision'] + 1, $stored['revision']);
			$qb = $this->db->getQueryBuilder();
			$transitions = $qb->select($qb->func()->count('id'))->from('libresign_ext_sign_audit')
				->where($qb->expr()->eq('session_id', $qb->createNamedParameter($row['id'])))
				->andWhere($qb->expr()->eq('event', $qb->createNamedParameter($after->value)))
				->executeQuery()->fetchOne();
			$this->assertSame(1, (int)$transitions);
		} finally {
			@unlink($script);
			@unlink($certificateFile);
		}
	}

	/** @return array<string, array{SessionState, string, SessionState, int}> */
	public static function completionSteps(): array {
		return [
			'reserving the publication succeeds for one process' => [SessionState::SIGNATURE_RECEIVED, 'reservePublication', SessionState::COMPLETING, 1],
			'completing the publication may be acknowledged to both' => [SessionState::COMPLETING, 'markCompleted', SessionState::COMPLETED, 2],
		];
	}

	private function sessionWorker(string $script, string $id, string $certificate, ?InputStream $input = null): Process {
		return new Process([
			PHP_BINARY, $script, dirname(__DIR__, 8), $id, $certificate,
			defined('PHPUNIT_CONFIG_DIR') ? (string)constant('PHPUNIT_CONFIG_DIR') : '',
		], null, null, $input, 60);
	}

	/** @return list<string> */
	private function raceWorkers(string $script, string $id, string $certificate, bool $overlapOnTheSession = false): array {
		$workers = [];
		try {
			for ($i = 0; $i < 2; $i++) {
				$input = new InputStream();
				$worker = $this->sessionWorker($script, $id, $certificate, $input);
				$workers[] = [$worker, $input];
				$worker->start();
			}
			foreach ($workers as [$worker]) {
				while (!str_contains($worker->getOutput(), "READY\n") && $worker->isRunning()) {
					$worker->checkTimeout();
					usleep(10_000);
				}
				$this->assertSame("READY\n", $worker->getOutput());
			}
			if ($overlapOnTheSession) {
				$this->db->beginTransaction();
				$qb = $this->db->getQueryBuilder();
				$qb->update('libresign_ext_sign_session')
					->set('revision', $qb->createFunction('revision'))
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
					->executeStatement();
			}
			foreach ($workers as [, $input]) {
				$input->write("GO\n");
				$input->close();
			}
			$overlapEnd = microtime(true) + 0.5;
			while (array_filter($workers, static fn (array $running): bool => $running[0]->isRunning()) !== []) {
				foreach ($workers as [$worker]) {
					$worker->getOutput();
					$worker->checkTimeout();
				}
				if ($this->db->inTransaction() && microtime(true) >= $overlapEnd) {
					$this->db->commit();
				}
				usleep(1_000);
			}
			$outcomes = [];
			foreach ($workers as [$worker]) {
				$exitCode = $worker->wait();
				$this->assertSame(0, $exitCode, $worker->getErrorOutput());
				$outcomes[] = trim(substr($worker->getOutput(), strlen("READY\n")));
			}
			return $outcomes;
		} finally {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			foreach ($workers as [$worker, $input]) {
				$input->close();
				$worker->stop(0);
			}
		}
	}

	public function testAtMostOneSubmissionClaimAndUnknownOutcomeNeverRetries(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$stale = $row;
		$row = $this->claim($row);
		try {
			$this->claim($stale);
			$this->fail('The same operation was claimed twice');
		} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
			$this->assertSame('signing_pending', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		}
		$row = $this->advance($row, SessionState::UNCERTAIN);
		$this->expectException(\DomainException::class);
		$this->advance($row, SessionState::READY_TO_SIGN);
	}

	public function testDuplicateCompletionReservationRejectedAndCompletionIdempotent(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-raw-rsa-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->assertSame('synthetic-raw-rsa-signature', $this->sessions->readSignature((string)$row['id'], 'synthetic-user'));
		$before = $row;
		$row = $this->reserve($row);
		try {
			$this->reserve($before);
			$this->fail('Repeated publication reservation was granted');
		} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
			$this->assertSame('completing', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		}
		$completed = $this->sessions->markCompleted((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->assertSame('completed', $completed['status']);
		$this->assertSame($completed, $this->sessions->markCompleted((string)$row['id'], 'synthetic-user',
			(int)$row['revision'], 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate));
		$this->expectException(\DomainException::class);
		$this->sessions->readSignature((string)$row['id'], 'synthetic-user');
	}

	public function testReceivedAndCompletingSessionsRecoverPinnedCertificateWithoutExposingIt(): void {
		$row = $this->create();
		self::assertArrayNotHasKey('certificatePem', $row);
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-raw-rsa-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		self::assertSame($this->certificate, $this->sessions->certificateForCompletion(
			(string)$row['id'], 12345, 'synthetic-user'));
		$row = $this->reserve($row);
		self::assertSame($this->certificate, $this->sessions->certificateForCompletion(
			(string)$row['id'], 12345, 'synthetic-user'));
		self::assertArrayNotHasKey('certificatePem', $this->sessions->get((string)$row['id'], 'synthetic-user'));
	}

	public function testRecoveryCertificateIsDeniedForAnotherSignRequest(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-raw-rsa-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->expectException(\DomainException::class);
		$this->sessions->certificateForCompletion((string)$row['id'], 12346, 'synthetic-user');
	}

	public function testStateWithoutPinnedCertificateCannotBeRecovered(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-raw-rsa-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$withoutCertificate = json_decode(PreparedStateCodec::encode($this->prepared('synthetic-source-pdf'), $this->certificate), true);
		unset($withoutCertificate['certificatePem']);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('prepared_enc', $qb->createNamedParameter(Server::get(ICrypto::class)->encrypt(json_encode($withoutCertificate))))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		$this->expectException(\UnexpectedValueException::class);
		$this->sessions->certificateForCompletion((string)$row['id'], 12345, 'synthetic-user');
	}

	public function testRecoveryCertificateRejectsFingerprintSubstitution(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-raw-rsa-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('certificate_sha256', $qb->createNamedParameter(str_repeat('0', 64)))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		$this->expectException(\UnexpectedValueException::class);
		$this->sessions->certificateForCompletion((string)$row['id'], 12345, 'synthetic-user');
	}

	public function testRealSignerPhpPreparedPdfPersistsExactly(): void {
		$pdf = file_get_contents(dirname(__DIR__, 4) . '/fixtures/pdfs/small_valid.pdf');
		$this->assertIsString($pdf);
		$upstream = \OCA\Libresign\Vendor\SignerPHP\PdfSigner\Presentation\Signer::externalSigner()
			->withPdfContent($pdf)
			->withCertificate($this->certificate)
			->withoutDefaultAppearance()
			->prepare();
		$wrapped = new PreparedExternalOperation($upstream, hash('sha256', $pdf));
		$integration = $this->integration();
		$row = $this->sessions->create(
			'synthetic-user', 12346, 'actual-pdf-preparation', $integration,
			'synthetic-credential', $this->certificate, 'real-pdf-etag',
			$pdf, $wrapped, new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = $row['id'];
		$restored = $this->sessions->resume((string)$row['id'], 'synthetic-user', 'real-pdf-etag', $pdf, $this->certificate);
		$this->assertSame($upstream->state, $restored->upstream->state);
		$this->assertSame($upstream->payload->inputBase64, $restored->upstream->payload->inputBase64);
		$this->assertSame($upstream->payload->signatureAlgorithm, $restored->upstream->payload->signatureAlgorithm);
	}

	public function testConcurrentStartsOnlyCreateOneSession(): void {
		$integration = $this->integration();
		$script = tempnam(sys_get_temp_dir(), 'ls-start-');
		$certFile = tempnam(sys_get_temp_dir(), 'ls-cert-');
		self::assertIsString($script);
		self::assertIsString($certFile);
		try {
			file_put_contents($certFile, $this->certificate);
			file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('libresign');
$gate = new class(\OCP\Server::get(\OCP\IAppConfig::class)) extends \OCA\Libresign\Service\ExperimentalFeaturesService {
	public function isEnabled(): bool { return true; }
};
$store = new \OCA\Libresign\Service\Signing\External\SessionStore(
	\OCP\Server::get(\OCP\IDBConnection::class),
	\OCP\Server::get(\OCP\Security\ICrypto::class),
	$gate,
	\OCP\Server::get(\OCA\Libresign\Service\Signing\ExternalIntegrationStore::class),
	new \OCA\Libresign\Service\Signing\External\DatabasePacketLimit(\OCP\Server::get(\OCP\IDBConnection::class)),
);
$integrations = \OCP\Server::get(\OCA\Libresign\Service\Signing\ExternalIntegrationStore::class);
$integration = $integrations->get($argv[2]);
$certificatePem = file_get_contents($argv[3]);
$pdf = 'parallel-source-pdf';
$prepared = new \OCA\Libresign\Service\Signature\PreparedExternalOperation(
	new \OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature(
		new \OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload(
			base64_encode(hash('sha256', 'signed-attributes:' . $pdf, true)),
			\OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType::Digest,
			\OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm::Sha256,
			\OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm::RsaPkcs1V15,
			\OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding::RsaPkcs1,
		),
		'{"unsignedPdf":"synthetic-opaque-state","schemaVersion":1}',
	),
	hash('sha256', $pdf),
);
echo "READY\n";
fflush(STDOUT);
if (fgets(STDIN) !== "GO\n") { exit(9); }
try {
	$session = $store->create('parallel-actor', 12347, 'parallel-attempt', $integration,
		'parallel-credential', $certificatePem, 'parallel-document-revision', $pdf,
		$prepared, new \DateTimeImmutable('+1 hour'));
	echo 'OK:' . $session['id'] . "\n";
} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
	echo "CONFLICT\n";
} catch (\OCP\DB\Exception $e) {
	$db = \OCP\Server::get(\OCP\IDBConnection::class);
	if (in_array($e->getReason(), [\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT], true)
		|| ($db->getDatabaseProvider() === 'sqlite' && str_contains(strtolower($e->getMessage()), 'database is locked'))) {
		echo "CONTENTION\n";
	} else {
		throw $e;
	}
}
PHP);
			$outcomes = $this->raceWorkers($script, $integration->id, $certFile);
			$successes = array_values(array_filter($outcomes, static fn (string $outcome): bool => str_starts_with($outcome, 'OK:')));
			self::assertNotEmpty($successes, 'At least one worker must create or read the session');
			self::assertCount(2, array_filter($outcomes, static fn (string $outcome): bool => str_starts_with($outcome, 'OK:') || $outcome === 'CONTENTION'));
			self::assertCount(1, array_unique(array_map(static fn (string $outcome): string => substr($outcome, 3), $successes)));
			$publicId = substr($successes[0], 3);
			$this->createdSessions[] = $publicId;
			$qb = $this->db->getQueryBuilder();
			$count = $qb->select($qb->createFunction('COUNT(*)'))->from('libresign_ext_sign_session')
				->where($qb->expr()->eq('sign_request_id', $qb->createNamedParameter(12347, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('actor_id', $qb->createNamedParameter('parallel-actor')))
				->executeQuery()->fetchOne();
			self::assertSame(1, (int)$count);
		} finally {
			@unlink($script);
			@unlink($certFile);
		}
	}

	public function testSameAuthorizedAttemptIsIdempotentAtDatabaseLevel(): void {
		$integration = $this->integration();
		$one = $this->create($integration);
		$two = $this->sessions->create(
			'synthetic-user', 12345, 'synthetic-authorized-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		$this->assertSame($one['id'], $two['id']);
		$qb = $this->db->getQueryBuilder();
		$count = $qb->select($qb->createFunction('COUNT(*)'))->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($one['id'])))
			->executeQuery()->fetchOne();
		$this->assertSame(1, (int)$count);
	}

	public function testSameAttemptCannotChangeSigningProfile(): void {
		$integration = $this->integration();
		$this->create($integration);
		$this->expectException(\DomainException::class);
		$this->sessions->create(
			'synthetic-user', 12345, 'synthetic-authorized-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
			'pades-baseline-b',
		);
	}

	public function testExpiredUnsubmittedAttemptReleasesSlotWithoutRemovingHistory(): void {
		$integration = $this->integration();
		$old = $this->create($integration);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($old['id'])))
			->executeStatement();
		self::assertNull($this->sessions->findForSignRequest(12345, 'synthetic-user'));
		$new = $this->sessions->create(
			'synthetic-user', 12345, 'fresh-authorized-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		self::assertNotSame($old['id'], $new['id']);
		self::assertSame('expired', $this->sessions->get((string)$old['id'], 'synthetic-user')['status']);
		self::assertSame($new['id'], $this->sessions->findForSignRequest(12345, 'synthetic-user')['id']);
		$this->expectException(\DomainException::class);
		$this->sessions->preparedVisibleSignature((string)$old['id'], 12345, 'synthetic-user');
	}

	public function testDifferentAttemptCannotCreateSecondSessionForSameSignRequest(): void {
		$integration = $this->integration();
		$this->create($integration);
		$this->expectException(\DomainException::class);
		$this->sessions->create(
			'synthetic-user', 12345, 'another-authorized-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
	}

	public function testDifferentActorCannotCreateAnotherSessionForTheSameSignRequest(): void {
		$integration = $this->integration();
		$this->create($integration);
		try {
			$other = $this->sessions->create(
				'other-authorized-actor', 12345, 'other-attempt', $integration,
				'synthetic-credential', $this->certificate, 'file-123-etag-456',
				'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'),
				new \DateTimeImmutable('+1 hour'),
			);
			$this->createdSessions[] = (string)$other['id'];
			self::fail('A SignRequest must never have two sessions, even across actors');
		} catch (\DomainException $e) {
			self::assertStringContainsString('Another signing actor', $e->getMessage());
		}
	}

	public function testGenericTransitionCannotClaimSigningWithoutDurableLedger(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$this->expectException(\DomainException::class);
		$this->advance($row, SessionState::SIGNING_PENDING);
	}

	public function testClaimWritesOneDurableLedgerAndBlocksPreparedResubmission(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$qb = $this->db->getQueryBuilder();
		$count = $qb->select($qb->createFunction('COUNT(*)'))->from('libresign_ext_sign_attempt')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchOne();
		$this->assertSame(1, (int)$count);
		$this->expectException(\DomainException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testSubmittedOperationCannotBeMarkedFailedByGenericTransition(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$this->expectException(\DomainException::class);
		$this->advance($row, SessionState::FAILED);
	}

	public function testReservedResultMustMatchDurableOperationEvenWhenFeatureDisabled(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->enabled = false;
		$before = $this->sessions->inspectForOperator($reservation->sessionId);
		$invalid = new SubmissionReservation($reservation->sessionId, $reservation->actorId,
			$reservation->revision, str_repeat('f', 32));
		try {
			$this->sessions->recordReservedSignature($invalid, 'synthetic-signature');
			self::fail('A mismatched durable operation must not settle');
		} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
			self::assertSame($before, $this->sessions->inspectForOperator($reservation->sessionId));
		}
		try {
			$this->sessions->receiveSignature($reservation->sessionId, $reservation->actorId, $reservation->revision,
				'synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
			self::fail('A disabled callback must not accept a signature');
		} catch (\DomainException $e) {
			self::assertStringContainsString('not enabled', $e->getMessage());
		}
		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');
		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');
		$after = $this->sessions->inspectForOperator($reservation->sessionId);
		self::assertSame('signature_received', $after['status']);
		self::assertSame('received', $after['attemptStatus']);
		self::assertSame($before['operationId'], $after['operationId']);
		self::assertSame($before['revision'] + 1, $after['revision']);
		foreach ([
			[$invalid, 'synthetic-signature'],
			[$reservation, 'different-signature'],
		] as [$receipt, $bytes]) {
			try {
				$this->sessions->recordReservedSignature($receipt, $bytes);
				self::fail('A mismatched receipt or signature must not be accepted as an idempotent retry');
			} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
				self::assertSame($after, $this->sessions->inspectForOperator($reservation->sessionId));
			}
		}
		$this->enabled = true;
		self::assertSame('synthetic-signature', $this->sessions->readSignature($reservation->sessionId, $reservation->actorId));
	}

	public function testDuplicateProviderCallbackDoesNotChangeSession(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$pending = $row;
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->assertSame('signature_received', $row['status']);
		try {
			$this->sessions->receiveSignature((string)$pending['id'], 'synthetic-user', (int)$pending['revision'],
				'synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
			$this->fail('Duplicate callback was incorrectly accepted');
		} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
			$this->assertSame($row['revision'], $this->sessions->get((string)$row['id'], 'synthetic-user')['revision']);
		}
	}

	public function testDifferentValidCertificateIsRejected(): void {
		$row = $this->create();
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		$csr = openssl_csr_new(['commonName' => 'Synthetic replaced certificate'], $key);
		self::assertNotFalse($csr);
		$signedCertificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($signedCertificate);
		self::assertTrue(openssl_x509_export($signedCertificate, $replacementPem));
		$this->expectException(\DomainException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $replacementPem);
	}

	public function testWrongActorCannotReadOrMutate(): void {
		$row = $this->create();
		$this->expectException(\OutOfBoundsException::class);
		$this->sessions->get((string)$row['id'], 'different-actor');
	}

	public function testSourceDocumentChangeIsRejected(): void {
		$row = $this->create();
		$this->expectException(\DomainException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'changed-document', $this->certificate);
	}

	public function testSourceDocumentRevisionChangeIsRejected(): void {
		$row = $this->create();
		$this->expectException(\DomainException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-new-etag', 'synthetic-source-pdf', $this->certificate);
	}

	public function testCertificateSubstitutionIsRejected(): void {
		$row = $this->create();
		$this->expectException(\InvalidArgumentException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', 'not-a-certificate');
	}

	public function testAuthorizedSignerCanRecoverOnlyOwnSignRequestSessionWithoutSecrets(): void {
		$row = $this->create();
		self::assertSame($row, $this->sessions->findForSignRequest(12345, 'synthetic-user'));
		self::assertSame($row, $this->sessions->getForSignRequest((string)$row['id'], 12345, 'synthetic-user'));
		self::assertNull($this->sessions->findForSignRequest(12345, 'another-actor'));
		self::assertNull($this->sessions->findForSignRequest(12346, 'synthetic-user'));
		$json = json_encode($row, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('synthetic-opaque-state', $json);
		self::assertStringNotContainsString('synthetic-source-pdf', $json);
		self::assertArrayNotHasKey('secrets', $row);
		self::assertArrayNotHasKey('prepared', $row);
	}

	public function testSessionLookupRejectsCrossRequestAndCrossActorId(): void {
		$row = $this->create();
		foreach ([
			[12346, 'synthetic-user'],
			[12345, 'another-actor'],
		] as [$requestId, $actorId]) {
			try {
				$this->sessions->getForSignRequest((string)$row['id'], $requestId, $actorId);
				self::fail('Cross-request or cross-actor session lookup must fail');
			} catch (\OutOfBoundsException $e) {
				self::assertSame('Signing session not found', $e->getMessage());
			}
		}
	}

	public function testUncertainSessionCanBeFoundAfterReloadWithoutReplayingSigning(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$row = $this->advance($row, SessionState::UNCERTAIN);
		$second = new SessionStore(
			$this->db, Server::get(ICrypto::class),
			new ExperimentalFeaturesService($this->createEnabledAppConfig()),
			$this->integrations,
			new DatabasePacketLimit($this->db),
		);
		self::assertSame('uncertain', $second->findForSignRequest(12345, 'synthetic-user')['status']);
		self::assertSame($row['id'], $second->getForSignRequest((string)$row['id'], 12345, 'synthetic-user')['id']);
		$this->expectException(\DomainException::class);
		$second->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testRecoveryLookupIsGatedAndRejectsMalformedContext(): void {
		$row = $this->create();
		foreach ([[0, 'synthetic-user'], [12345, ''], [12345, str_repeat('x', 256)]] as [$requestId, $actorId]) {
			try {
				$this->sessions->findForSignRequest($requestId, $actorId);
				self::fail('Malformed authorized lookup context must be rejected');
			} catch (\InvalidArgumentException $e) {
				self::assertSame('Invalid signing session context', $e->getMessage());
			}
		}
		$this->enabled = false;
		try {
			$this->sessions->findForSignRequest(12345, 'synthetic-user');
			self::fail('Feature-disabled discovery must be rejected');
		} catch (\DomainException $e) {
			self::assertStringContainsString('not enabled', $e->getMessage());
		}
		$this->expectException(\DomainException::class);
		$this->sessions->getForSignRequest((string)$row['id'], 12345, 'synthetic-user');
	}

	public function testDisablingIntegrationStopsNewClaims(): void {
		$integration = $this->integration();
		$row = $this->advance($this->create($integration), SessionState::READY_TO_SIGN);
		$disabled = $this->integrations->setEnabled($integration->id, $integration->revision, false);
		self::assertFalse($disabled->enabled);
		$this->expectException(\DomainException::class);
		$this->claim($row);
	}

	public function testDisabledIntegrationCanRecoverAlreadySubmittedSignature(): void {
		$integration = $this->integration();
		$row = $this->claim($this->advance($this->create($integration), SessionState::READY_TO_SIGN));
		$disabled = $this->integrations->setEnabled($integration->id, $integration->revision, false);
		self::assertFalse($disabled->enabled);
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		self::assertSame('signature_received', $row['status']);
		$this->integrations->softDelete($integration->id, $disabled->revision);
		self::assertNull($this->integrations->find($integration->id));
		self::assertSame($this->certificate, $this->sessions->certificateForCompletion((string)$row['id'], 12345, 'synthetic-user'));
		self::assertSame('synthetic-signature', $this->sessions->readSignature((string)$row['id'], 'synthetic-user'));
		self::assertSame('completing', $this->reserve($row)['status']);
	}

	/** @return array<string, array{string}> */
	public static function preparationInvalidations(): array {
		return [
			'configuration changed' => ['update'],
			'disabled then enabled' => ['reenable'],
			'deleted integration' => ['delete'],
		];
	}

	#[DataProvider('preparationInvalidations')]
	public function testAdministratorCanInvalidateAnUnsubmittedPreparation(string $action): void {
		$integration = $this->integration();
		$old = $this->advance($this->create($integration), SessionState::READY_TO_SIGN);
		$replacement = match ($action) {
			'update' => $this->integrations->update($integration->id, $integration->revision,
				'Updated CSC', ['serviceUrl' => 'https://updated.example.org']),
			'reenable' => $this->disableAndEnable($integration),
			'delete' => $this->deleteAndReplace($integration),
		};

		try {
			$this->claim($old);
			self::fail('A preparation pinned to a stale integration cannot submit');
		} catch (\DomainException|\RuntimeException $e) {
			self::assertStringContainsString('integration', strtolower($e->getMessage()));
		}
		self::assertNull($this->sessions->findForSignRequest(12345, 'synthetic-user'));
		$new = $this->sessions->create(
			'synthetic-user', 12345, 'new-attempt-after-admin-change', $replacement,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		self::assertNotSame($old['id'], $new['id']);
		self::assertSame('expired', $this->sessions->get((string)$old['id'], 'synthetic-user')['status']);
		self::assertNull($this->sessions->inspectForOperator((string)$old['id'])['operationId']);
		self::assertSame($new['id'], $this->sessions->findForSignRequest(12345, 'synthetic-user')['id']);
		$new = $this->claim($this->advance($new, SessionState::READY_TO_SIGN));
		self::assertSame('signing_pending', $new['status']);
	}

	private function disableAndEnable(ExternalIntegrationRecord $integration): ExternalIntegrationRecord {
		$disabled = $this->integrations->setEnabled($integration->id, $integration->revision, false);
		return $this->integrations->setEnabled($disabled->id, $disabled->revision, true);
	}

	private function deleteAndReplace(ExternalIntegrationRecord $integration): ExternalIntegrationRecord {
		$this->integrations->softDelete($integration->id, $integration->revision);
		return $this->integration();
	}

	public function testUncertainSelfContainedSessionDoesNotPreventIntegrationLifecycle(): void {
		$integration = $this->integration();
		$row = $this->claim($this->advance($this->create($integration), SessionState::READY_TO_SIGN));
		$row = $this->advance($row, SessionState::UNCERTAIN);
		$disabled = $this->integrations->setEnabled($integration->id, $integration->revision, false);
		$updated = $this->integrations->update($integration->id, $disabled->revision,
			'Updated CSC', ['serviceUrl' => 'https://updated.example.org'], ['token' => 'synthetic-replacement'], true);
		$enabled = $this->integrations->setEnabled($integration->id, $updated->revision, true);
		self::assertTrue($enabled->enabled);
		$this->integrations->softDelete($integration->id, $enabled->revision);
		self::assertNull($this->integrations->find($integration->id));
		$received = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'late-synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		self::assertSame('signature_received', $received['status']);
		self::assertSame($this->certificate, $this->sessions->certificateForCompletion((string)$row['id'], 12345, 'synthetic-user'));
		self::assertSame('late-synthetic-signature', $this->sessions->readSignature((string)$row['id'], 'synthetic-user'));
		self::assertSame('completing', $this->reserve($received)['status']);
	}

	public function testOperatorClosesUnknownOutcomeWithoutReleasingTheSubmissionSlot(): void {
		$integration = $this->integration();
		$row = $this->claim($this->advance($this->create($integration), SessionState::READY_TO_SIGN));
		$row = $this->advance($row, SessionState::UNCERTAIN);
		$id = (string)$row['id'];
		$this->moveExpiryToThePast($id);
		$before = $this->sessions->inspectForOperator($id);
		self::assertSame('uncertain', $before['attemptStatus']);
		self::assertNotNull($before['operationId']);
		self::assertSame(['id', 'signRequestId', 'integrationId', 'revision', 'status', 'operationId', 'attemptStatus', 'artifact', 'artifactRemoved', 'artifactKept'], array_keys($before));
		$this->enabled = false;
		$command = new \OCA\Libresign\Command\Signing\ReconcileExternal($this->sessions, $this->artifactCleanup());
		self::assertFalse($command->getDefinition()->hasOption('writers-stopped'));
		$tester = new \Symfony\Component\Console\Tester\CommandTester($command);
		self::assertSame(0, $tester->execute(['--integration' => $integration->id]));
		self::assertStringContainsString($id, $tester->getDisplay());
		self::assertSame(0, $tester->execute(['session' => $id]));
		self::assertSame($before, $this->sessions->inspectForOperator($id));
		self::assertSame(1, $tester->execute(['session' => $id, '--abandon' => (string)($before['revision'] - 1)]));
		self::assertSame($before, $this->sessions->inspectForOperator($id));
		self::assertSame(0, $tester->execute(['session' => $id, '--abandon' => (string)$before['revision']]));
		$after = $this->sessions->inspectForOperator($id);
		self::assertSame('failed', $after['status']);
		self::assertSame([$id], array_column($this->sessions->listForOperator($integration->id, 0)['items'], 'id'));
		self::assertSame($before['operationId'], $after['operationId']);
		self::assertSame('uncertain', $after['attemptStatus']);
		self::assertSame($before['revision'] + 1, $after['revision']);
		self::assertSame(1, $tester->execute(['session' => $id, '--abandon' => (string)$after['revision']]));
		self::assertSame($after, $this->sessions->inspectForOperator($id));
		$qb = $this->db->getQueryBuilder();
		self::assertSame('system:occ', $qb->select('actor_id')->from('libresign_ext_sign_audit')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter('operator_abandoned')))
			->executeQuery()->fetchOne());
		$this->enabled = true;
		$this->expectException(\DomainException::class);
		$this->sessions->create(
			'synthetic-user', 12345, 'new-operator-abandoned-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
	}

	public function testOperatorCannotAbandonAnUnexpiredSigningReservation(): void {
		$row = $this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));
		$this->expectExceptionMessage('must reach its expiry');
		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);
	}

	public function testIntegrationCanBeReconfiguredAfterSessionIsRejected(): void {
		$integration = $this->integration();
		$row = $this->create($integration);
		$this->advance($row, SessionState::REJECTED);
		$updated = $this->integrations->update($integration->id, $integration->revision,
			'Updated CSC', ['serviceUrl' => 'https://updated.example.org']);
		self::assertSame($integration->revision + 1, $updated->revision);
		self::assertSame('Updated CSC', $updated->name);
	}

	public function testPrivateContinuationEncryptedAndRemovedAfterRejection(): void {
		$row = $this->create();
		$row = $this->sessions->saveContinuation((string)$row['id'], 'synthetic-user', (int)$row['revision'], ['sad' => 'synthetic-sensitive-value']);
		$qb = $this->db->getQueryBuilder();
		$stored = (string)$qb->select('secrets_enc')->from('libresign_ext_sign_private')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchOne();
		$this->assertStringNotContainsString('synthetic-sensitive-value', $stored);
		$this->assertSame(['sad' => 'synthetic-sensitive-value'], $this->sessions->readContinuation((string)$row['id'], 'synthetic-user'));
		$row = $this->advance($row, SessionState::REJECTED);
		$this->assertSame('rejected', $row['status']);
		$qb = $this->db->getQueryBuilder();
		self::assertSame('', $qb->select('secrets_enc')->from('libresign_ext_sign_private')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchOne());
		$this->expectException(\DomainException::class);
		$this->sessions->readContinuation((string)$row['id'], 'synthetic-user');
	}

	public function testTamperedCiphertextCannotBeRestored(): void {
		$row = $this->create();
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('prepared_enc', $qb->createNamedParameter('corrupted-ciphertext'))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		$this->expectException(\UnexpectedValueException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testExpiredReadySessionCannotClaimPrivateKeyOperation(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		try {
			$this->claim($row);
			self::fail('Expired session must not claim private-key operation');
		} catch (\DomainException) {
			self::assertSame('ready_to_sign', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		}
	}

	public function testExpiredSessionCannotResume(): void {
		$row = $this->create();
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		$this->expectException(\DomainException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testExpiredSentOperationBecomesUncertainNotRetryable(): void {
		$row = $this->create();
		$row = $this->advance($row, SessionState::READY_TO_SIGN);
		$row = $this->claim($row);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute'), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();
		$row = $this->sessions->expire((string)$row['id'], 'synthetic-user', (int)$row['revision']);
		$this->assertSame('uncertain', $row['status']);
		$this->assertFalse(SessionState::UNCERTAIN->allows(SessionState::SIGNING_PENDING));
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'late-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		self::assertSame('signature_received', $row['status']);
		self::assertSame('signature_received', $this->sessions->expire((string)$row['id'], 'synthetic-user', (int)$row['revision'])['status']);
		self::assertSame('late-signature', $this->sessions->readSignature((string)$row['id'], 'synthetic-user'));
		self::assertInstanceOf(PreparedExternalOperation::class, $this->sessions->preparedForCompletion(
			(string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate,
		));
	}

	public function testDisabledFeatureCannotCreateOrAdvance(): void {
		$integration = $this->integration();
		$this->enabled = false;
		$this->expectException(\DomainException::class);
		$this->create($integration);
	}

	public function testASessionCannotBePreparedToLastLongerThanTheLifetimeCeiling(): void {
		try {
			$this->create(expires: new \DateTimeImmutable('+1 hour +1 minute'));
			self::fail('A session beyond the lifetime ceiling must not be prepared');
		} catch (\InvalidArgumentException) {
		}
		self::assertNull($this->sessions->findForSignRequest(12345, 'synthetic-user'));
	}

	public function testASessionCanBePreparedUpToTheLifetimeCeiling(): void {
		$session = $this->create(expires: new \DateTimeImmutable('+' . SessionStore::MAX_LIFETIME_SECONDS . ' seconds'));

		self::assertSame(SessionState::PREPARING->value, $session['status']);
	}

	public function testExpiryIsStoredAsTheSameInstantWhateverTheTimezone(): void {
		$expiresAt = new \DateTimeImmutable('+30 minutes', new \DateTimeZone('America/Sao_Paulo'));
		$row = $this->create(null, 'synthetic-source-pdf', $expiresAt);

		$qb = $this->db->getQueryBuilder();
		$stored = (string)$qb->select('expires_at')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchOne();

		self::assertSame($expiresAt->getTimestamp(), (new \DateTimeImmutable($stored, new \DateTimeZone('UTC')))->getTimestamp());
	}

	private function moveExpiryToThePast(string $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute', new \DateTimeZone('UTC')), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeStatement();
	}

	/** @return array<string, array{SessionState}> */
	public static function closedBeforeSubmission(): array {
		return [
			'rejected' => [SessionState::REJECTED],
			'failed' => [SessionState::FAILED],
		];
	}

	#[DataProvider('closedBeforeSubmission')]
	public function testSessionClosedBeforeSubmissionReleasesTheSignRequest(SessionState $closedState): void {
		$integration = $this->integration();
		$closed = $this->advance($this->advance($this->create($integration), SessionState::READY_TO_SIGN), $closedState);
		self::assertSame($closedState->value, $closed['status']);

		self::assertNull($this->sessions->findForSignRequest(12345, 'synthetic-user'));
		$new = $this->sessions->create(
			'synthetic-user', 12345, 'retry-after-closed-attempt', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$new['id'];

		self::assertSame('preparing', $new['status']);
		self::assertSame($new['id'], $this->sessions->findForSignRequest(12345, 'synthetic-user')['id']);
		self::assertSame($closedState->value, $this->sessions->get((string)$closed['id'], 'synthetic-user')['status']);
	}

	public function testInactiveSessionOfAnotherActorDoesNotBlockTheSignRequest(): void {
		$integration = $this->integration();
		$stale = $this->create($integration);
		$this->moveExpiryToThePast((string)$stale['id']);

		$new = $this->sessions->create(
			'synthetic-account-user', 12345, 'attempt-from-another-identity', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$new['id'];

		self::assertSame('preparing', $new['status']);
		self::assertSame('expired', $this->sessions->get((string)$stale['id'], 'synthetic-user')['status']);
	}

	public function testLiveSessionOfAnotherActorStillBlocksTheSignRequest(): void {
		$integration = $this->integration();
		$this->create($integration);

		$this->expectExceptionMessage('Another signing actor already occupies this SignRequest');
		$this->sessions->create(
			'synthetic-account-user', 12345, 'attempt-from-another-identity', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
	}

	public function testContinuationSavedWhileSigningPendingDoesNotLoseTheReservedResult(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->saveContinuation($reservation->sessionId, 'synthetic-user', $reservation->revision, ['pollingToken' => 'synthetic-token']);

		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');

		self::assertSame('signature_received', $this->sessions->get($reservation->sessionId, 'synthetic-user')['status']);
		self::assertSame('synthetic-signature', $this->sessions->readSignature($reservation->sessionId, 'synthetic-user'));
	}

	public function testContinuationSavedWhileSigningPendingStillSettlesAFailure(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->saveContinuation($reservation->sessionId, 'synthetic-user', $reservation->revision, ['pollingToken' => 'synthetic-token']);

		$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::UNCERTAIN);

		self::assertSame('uncertain', $this->sessions->get($reservation->sessionId, 'synthetic-user')['status']);
	}

	/** @return array<string, array{SessionState}> */
	public static function abandonableStates(): array {
		return [
			'uncertain' => [SessionState::UNCERTAIN],
			'signature received' => [SessionState::SIGNATURE_RECEIVED],
		];
	}

	/** @return array<string, int|string> */
	private function submittedSession(SessionState $state): array {
		$row = $this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));
		if ($state === SessionState::UNCERTAIN) {
			return $this->advance($row, SessionState::UNCERTAIN);
		}
		$row = $this->sessions->receiveSignature((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'synthetic-signature', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		return $state === SessionState::COMPLETING ? $this->reserve($row) : $row;
	}

	public function testAPreparationOfAnotherPdfIsRefusedWhenNoFooterWasExpected(): void {
		$this->expectExceptionMessage('Prepared payload does not match authoritative document');

		$this->createFor('synthetic-source-pdf with footer', '');
	}

	public function testAPreparationWithTheExpectedFooterIsAccepted(): void {
		self::assertSame(SessionState::PREPARING->value, $this->createFor('synthetic-source-pdf with footer', 'synthetic-footer')['status']);
	}

	public function testTheFooterOfAnOpenPreparationIsReturned(): void {
		$session = $this->createFor('synthetic-source-pdf with footer', 'synthetic-footer');

		self::assertSame('synthetic-footer', $this->sessions->preparedFooter((string)$session['id'], 12345, 'synthetic-user'));
	}

	public function testTheFooterOfAClosedPreparationIsNotRead(): void {
		$session = $this->createFor('synthetic-source-pdf with footer', 'synthetic-footer');
		$this->sessions->discardOutdatedPreparation((string)$session['id'], 12345, 'synthetic-user', 'file-123-etag-789', 'synthetic-source-pdf');

		$this->expectExceptionMessage('Signing preparation is no longer available');
		$this->sessions->preparedFooter((string)$session['id'], 12345, 'synthetic-user');
	}

	/** @return array<string, int|string> */
	private function createFor(string $preparedPdf, string $footer): array {
		$session = $this->sessions->create('synthetic-user', 12345, 'synthetic-footer-attempt', $this->integration(), 'synthetic-credential',
			$this->certificate, 'file-123-etag-456', 'synthetic-source-pdf', $this->prepared($preparedPdf), new \DateTimeImmutable('+1 hour'), footer: $footer);
		$this->createdSessions[] = $session['id'];
		return $session;
	}

	public function testAnOutdatedPreparationIsClosedAndReleasesTheSigner(): void {
		$ready = $this->advance($this->create(), SessionState::READY_TO_SIGN);

		$closed = $this->sessions->discardOutdatedPreparation((string)$ready['id'], 12345, 'synthetic-user', 'file-123-etag-789', 'synthetic-source-pdf');
		$next = $this->sessions->create('synthetic-user', 12345, 'synthetic-next-attempt', $this->integration(), 'synthetic-credential',
			$this->certificate, 'file-123-etag-789', 'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'));
		$this->createdSessions[] = $next['id'];

		self::assertSame(SessionState::EXPIRED->value, $closed['status']);
		self::assertSame(SessionState::PREPARING->value, $next['status']);
	}

	public function testAPreparationWhoseDocumentBytesChangedUnderTheSameRevisionIsClosed(): void {
		$ready = $this->advance($this->create(), SessionState::READY_TO_SIGN);

		$closed = $this->sessions->discardOutdatedPreparation((string)$ready['id'], 12345, 'synthetic-user', 'file-123-etag-456', 'changed-source-pdf');

		self::assertSame(SessionState::EXPIRED->value, $closed['status']);
	}

	public function testAPreparationThatStillMatchesTheDocumentIsNotDiscarded(): void {
		$ready = $this->advance($this->create(), SessionState::READY_TO_SIGN);

		$this->expectException(\DomainException::class);
		$this->sessions->discardOutdatedPreparation((string)$ready['id'], 12345, 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf');
	}

	public function testASubmittedSessionIsNeverDiscardedAsAnOutdatedPreparation(): void {
		$pending = $this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));

		try {
			$this->sessions->discardOutdatedPreparation((string)$pending['id'], 12345, 'synthetic-user', 'file-123-etag-789', 'synthetic-source-pdf');
			self::fail('A submitted session was discarded');
		} catch (ExternalSigningRevisionConflictException) {
		}

		self::assertSame(SessionState::SIGNING_PENDING->value, $this->sessions->get((string)$pending['id'], 'synthetic-user')['status']);
	}

	#[DataProvider('abandonableStates')]
	public function testOperatorCannotAbandonASubmittedSessionBeforeItExpires(SessionState $state): void {
		$row = $this->submittedSession($state);

		try {
			$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);
			self::fail('An unexpired submitted session must not be abandoned');
		} catch (\DomainException $exception) {
			self::assertStringContainsString('must reach its expiry', $exception->getMessage());
		}
		self::assertSame($state->value, $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
	}

	#[DataProvider('abandonableStates')]
	public function testOperatorAbandonsAnExpiredSubmittedSession(SessionState $state): void {
		$row = $this->submittedSession($state);
		$this->moveExpiryToThePast((string)$row['id']);

		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);

		self::assertSame('failed', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
	}

	#[DataProvider('abandonableStates')]
	public function testAnAbandonedSessionKeepsNeitherThePreparedStateNorTheSignature(SessionState $state): void {
		$row = $this->submittedSession($state);
		$this->moveExpiryToThePast((string)$row['id']);

		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);

		$qb = $this->db->getQueryBuilder();
		$stored = $qb->select('prepared_enc', 'signature_enc')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($row['id'])))
			->executeQuery()->fetchAssociative();
		self::assertSame(['prepared_enc' => '', 'signature_enc' => ''], array_map(strval(...), $stored));
	}

	public function testUnsetContinuationStoredAsNullReadsAsEmpty(): void {
		$row = $this->create();
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_private')
			->set('secrets_enc', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($row['id'])))
			->executeStatement();

		self::assertSame([], $this->sessions->readContinuation((string)$row['id'], 'synthetic-user'));
	}

	public function testLargestAcceptedPreparedStateIsStoredAndRestored(): void {
		$pdf = 'synthetic-source-pdf';
		$sized = fn (string $state): PreparedExternalOperation => new PreparedExternalOperation(
			new PreparedExternalSignature($this->prepared($pdf)->upstream->payload, $state),
			hash('sha256', $pdf),
		);
		$baseLength = strlen(PreparedStateCodec::encode($sized('x'), $this->certificate));
		$largest = $sized(str_repeat('x', PreparedStateCodec::MAX_JSON_BYTES - $baseLength + 1));
		self::assertSame(PreparedStateCodec::MAX_JSON_BYTES, strlen(PreparedStateCodec::encode($largest, $this->certificate)));

		$session = $this->sessions->create(
			'synthetic-user', 12345, 'largest-prepared-state', $this->integration(),
			'synthetic-credential', $this->certificate, 'file-123-etag-456', $pdf, $largest, new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$session['id'];

		$restored = $this->sessions->resume((string)$session['id'], 'synthetic-user', 'file-123-etag-456', $pdf, $this->certificate);
		self::assertSame($largest->upstream->state, $restored->upstream->state);
	}

	/** @return array<string, int|string> */
	private function expiredDuringSubmission(SubmissionReservation $reservation): array {
		$this->moveExpiryToThePast($reservation->sessionId);
		$current = $this->sessions->get($reservation->sessionId, 'synthetic-user');
		return $this->sessions->expire($reservation->sessionId, 'synthetic-user', (int)$current['revision']);
	}

	/** @return array<string, array{string}> */
	public static function reasonsForUncertainty(): array {
		return [
			'expired while pending' => ['expiry'],
			'provider timed out' => ['timeout'],
		];
	}

	#[DataProvider('reasonsForUncertainty')]
	public function testLaterNotSubmittedNeverReleasesAnUncertainSession(string $reason): void {
		$integration = $this->integration();
		$row = $this->advance($this->create($integration), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		if ($reason === 'expiry') {
			$this->expiredDuringSubmission($reservation);
		} else {
			$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::UNCERTAIN);
		}
		$uncertain = $this->sessions->get($reservation->sessionId, 'synthetic-user');
		self::assertSame('uncertain', $uncertain['status']);

		$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::NOT_SUBMITTED);

		self::assertSame($uncertain, $this->sessions->get($reservation->sessionId, 'synthetic-user'));
		$this->expectExceptionMessage('Another signing attempt already occupies this SignRequest');
		$this->sessions->create(
			'synthetic-user', 12345, 'retry-after-uncertain-outcome', $integration,
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
	}

	public function testUnknownOutcomeAfterExpiryKeepsTheSessionUncertain(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$expired = $this->expiredDuringSubmission($reservation);

		$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::UNCERTAIN);

		self::assertSame($expired, $this->sessions->get($reservation->sessionId, 'synthetic-user'));
	}

	public function testOperatorCannotAbandonAPublicationInProgressBeforeItExpires(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);

		try {
			$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);
			self::fail('An unexpired publication must not be abandoned');
		} catch (\DomainException $exception) {
			self::assertStringContainsString('must reach its expiry', $exception->getMessage());
		}
		self::assertSame('completed', $this->sessions->markCompleted((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate)['status']);
	}

	public function testOperatorAbandonsAnExpiredPublicationAndAnInFlightCompletionCannotCommit(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);
		$this->moveExpiryToThePast((string)$row['id']);

		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);

		self::assertSame('failed', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		$this->expectException(\DomainException::class);
		$this->sessions->markCompleted((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	/** @return array<string, int|string> */
	private function reservedWithTimestamp(string $documentTimestamp): array {
		$received = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);
		return $this->sessions->reservePublication((string)$received['id'], 'synthetic-user', (int)$received['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate, $documentTimestamp);
	}

	private function storedTimestamp(string $id): ?string {
		$qb = $this->db->getQueryBuilder();
		return $qb->select('timestamp_enc')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))
			->executeQuery()->fetchOne();
	}

	public function testTheDocumentTimestampIsKeptEncryptedAndCompressedWithTheReservedPublication(): void {
		$documentTimestamp = "\x00\xffsynthetic-timestamp" . str_repeat('0', 262144);

		$session = $this->reservedWithTimestamp($documentTimestamp);

		self::assertSame(SessionState::COMPLETING->value, $session['status']);
		self::assertTrue($this->sessions->documentTimestamp((string)$session['id'], 'synthetic-user') === $documentTimestamp);
		$stored = (string)$this->storedTimestamp((string)$session['id']);
		self::assertStringNotContainsString('synthetic-timestamp', $stored);
		self::assertLessThan(8192, strlen($stored));
	}

	public function testAPublicationReservedWithoutATimestampHasNone(): void {
		$session = $this->submittedSession(SessionState::COMPLETING);

		self::assertNull($this->sessions->documentTimestamp((string)$session['id'], 'synthetic-user'));
	}

	public function testTheDocumentTimestampBelongsToOneActor(): void {
		$session = $this->reservedWithTimestamp('synthetic-timestamp');

		$this->expectException(\OutOfBoundsException::class);
		$this->sessions->documentTimestamp((string)$session['id'], 'another-user');
	}

	public function testTheDocumentTimestampIsDroppedWhenTheSessionEnds(): void {
		$session = $this->reservedWithTimestamp('synthetic-timestamp');

		$this->sessions->failPublication((string)$session['id'], 'synthetic-user', (int)$session['revision']);

		self::assertNull($this->storedTimestamp((string)$session['id']));
	}

	public function testTheDocumentTimestampIsDroppedWhenTheOperatorAbandonsTheSession(): void {
		$reserved = $this->reservedWithTimestamp('synthetic-timestamp');
		$this->moveExpiryToThePast((string)$reserved['id']);

		$this->sessions->abandonForOperator((string)$reserved['id'], (int)$reserved['revision']);

		self::assertNull($this->storedTimestamp((string)$reserved['id']));
	}

	public function testTheDocumentTimestampIsDroppedWhenTheSignerIsReleased(): void {
		$session = $this->reservedWithTimestamp('synthetic-timestamp');
		$this->moveExpiryToThePast((string)$session['id']);
		$this->sessions->abandonForOperator((string)$session['id'], (int)$session['revision']);

		$this->sessions->releaseForOperator((string)$session['id'], (int)$session['revision'] + 1);

		self::assertNull($this->storedTimestamp((string)$session['id']));
	}

	private function artifact(string $marker = 'a'): PublicationArtifact {
		return new PublicationArtifact(42, 'synthetic-owner', 'contract_signed_7_9_' . str_repeat($marker, 32) . '.pdf', hash('sha256', $marker));
	}

	public function testPublicationArtifactIsRecordedOnceBeforeTheFileExists(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);
		self::assertNull($this->sessions->publicationArtifact((string)$row['id'], 'synthetic-user'));

		$recorded = $this->sessions->recordPublicationArtifact((string)$row['id'], 'synthetic-user', (int)$row['revision'], $this->artifact());

		self::assertSame((int)$row['revision'] + 1, $recorded['revision']);
		self::assertSame('completing', $recorded['status']);
		self::assertEquals($this->artifact(), $this->sessions->publicationArtifact((string)$row['id'], 'synthetic-user'));
		try {
			$this->sessions->recordPublicationArtifact((string)$row['id'], 'synthetic-user', (int)$recorded['revision'], $this->artifact('b'));
			self::fail('A recorded artifact must never be replaced');
		} catch (ExternalSigningRevisionConflictException) {
		}
		self::assertEquals($this->artifact(), $this->sessions->publicationArtifact((string)$row['id'], 'synthetic-user'));
		self::assertSame('completed', $this->sessions->markCompleted((string)$row['id'], 'synthetic-user', (int)$recorded['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate)['status']);
	}

	public function testPublicationArtifactRequiresAReservedPublicationAndTheCurrentRevision(): void {
		$received = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);
		try {
			$this->sessions->recordPublicationArtifact((string)$received['id'], 'synthetic-user', (int)$received['revision'], $this->artifact());
			self::fail('An artifact needs a reserved publication');
		} catch (ExternalSigningRevisionConflictException) {
		}
		$completing = $this->reserve($received);
		try {
			$this->sessions->recordPublicationArtifact((string)$completing['id'], 'synthetic-user', (int)$completing['revision'] - 1, $this->artifact());
			self::fail('A stale revision must not record an artifact');
		} catch (ExternalSigningRevisionConflictException) {
		}
		self::assertNull($this->sessions->publicationArtifact((string)$completing['id'], 'synthetic-user'));
	}

	public function testInspectionReportsTheRecordedArtifactUntilItsRemovalIsRecorded(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);
		self::assertNull($this->sessions->inspectForOperator((string)$row['id'])['artifact']);
		$this->sessions->recordPublicationArtifact((string)$row['id'], 'synthetic-user', (int)$row['revision'], $this->artifact());

		$inspected = $this->sessions->inspectForOperator((string)$row['id']);
		self::assertEquals($this->artifact(), $inspected['artifact']);
		self::assertFalse($inspected['artifactRemoved']);

		$this->sessions->recordArtifactRemoval((string)$row['id']);
		self::assertTrue($this->sessions->inspectForOperator((string)$row['id'])['artifactRemoved']);
		self::assertEquals($this->artifact(), $this->sessions->inspectForOperator((string)$row['id'])['artifact']);
	}

	public function testPublicationThatCanNoLongerHappenFailsTheSessionAndDropsTheSignature(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);

		$failed = $this->sessions->failPublication((string)$row['id'], 'synthetic-user', (int)$row['revision']);

		self::assertSame('failed', $failed['status']);
		try {
			$this->sessions->readSignature((string)$row['id'], 'synthetic-user');
			self::fail('A failed publication must not keep the signature readable');
		} catch (\DomainException) {
		}
		$this->expectException(\DomainException::class);
		$this->sessions->markCompleted((string)$row['id'], 'synthetic-user', (int)$failed['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testOnlyAReservedPublicationCanBeFailedByThePublisher(): void {
		$row = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);

		$this->expectException(\DomainException::class);
		$this->sessions->failPublication((string)$row['id'], 'synthetic-user', (int)$row['revision']);
	}

	public function testAReceivedSignatureThatCanNoLongerBePublishedFailsWithoutKeepingTheSignature(): void {
		$row = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);

		$failed = $this->sessions->failReceivedSignature((string)$row['id'], 'synthetic-user', (int)$row['revision']);

		self::assertSame('failed', $failed['status']);
		$this->expectException(\DomainException::class);
		$this->sessions->readSignature((string)$row['id'], 'synthetic-user');
	}

	/** @return array<string, int|string> */
	private function retry(string $attemptId): array {
		$session = $this->sessions->create(
			'synthetic-user', 12345, $attemptId, $this->integration(),
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$session['id'];
		return $session;
	}

	public function testTheOperatorListsAFailedSubmissionOnlyWhileItHoldsTheSigner(): void {
		$held = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);
		$held = $this->sessions->failReceivedSignature((string)$held['id'], 'synthetic-user', (int)$held['revision']);
		$integrationId = $this->sessions->inspectForOperator((string)$held['id'])['integrationId'];
		$listed = fn (): array => array_column($this->sessions->listForOperator($integrationId, 0)['items'], 'id');

		self::assertContains((string)$held['id'], $listed());

		$this->sessions->releaseForOperator((string)$held['id'], (int)$held['revision']);
		self::assertNotContains((string)$held['id'], $listed());
	}

	public function testAReceivedSignatureOfAChangedDocumentReleasesTheSignerAndKeepsTheSubmissionLedger(): void {
		$row = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);

		$this->sessions->failReceivedSignatureAndReleaseSigner((string)$row['id'], 'synthetic-user', (int)$row['revision']);

		self::assertNull($this->sessions->findForSignRequest(12345, 'synthetic-user'));
		self::assertSame('preparing', $this->retry('retry-after-failed-signature')['status']);
		$failed = $this->sessions->inspectForOperator((string)$row['id']);
		self::assertSame('failed', $failed['status']);
		self::assertSame('received', $failed['attemptStatus']);
		self::assertSame(1, $this->auditEvents((string)$row['id'], 'released_after_source_change'));
	}

	/** @return array<string, int|string> */
	private function abandoned(SessionState $state): array {
		$row = $this->submittedSession($state);
		$this->moveExpiryToThePast((string)$row['id']);
		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);
		return $this->sessions->get((string)$row['id'], 'synthetic-user');
	}

	private function releaseCommand(): \Symfony\Component\Console\Tester\CommandTester {
		return new \Symfony\Component\Console\Tester\CommandTester(new \OCA\Libresign\Command\Signing\ReconcileExternal($this->sessions, $this->artifactCleanup()));
	}

	#[DataProvider('abandonableStates')]
	public function testOperatorReleasesTheSignerOfAnAbandonedSubmission(SessionState $state): void {
		$abandoned = $this->abandoned($state);
		$id = (string)$abandoned['id'];
		$before = $this->sessions->inspectForOperator($id);
		$this->enabled = false;
		$tester = $this->releaseCommand();

		self::assertSame(1, $tester->execute(['session' => $id, '--release-signer' => (string)($before['revision'] - 1)]));
		self::assertSame($before, $this->sessions->inspectForOperator($id));
		self::assertSame(0, $tester->execute(['session' => $id, '--release-signer' => (string)$before['revision']]));

		$after = $this->sessions->inspectForOperator($id);
		self::assertSame('failed', $after['status']);
		self::assertSame($before['operationId'], $after['operationId']);
		self::assertSame($before['attemptStatus'], $after['attemptStatus']);
		self::assertSame($before['revision'] + 1, $after['revision']);
		$qb = $this->db->getQueryBuilder();
		self::assertSame('system:occ', $qb->select('actor_id')->from('libresign_ext_sign_audit')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter('operator_released')))
			->executeQuery()->fetchOne());
		self::assertSame(1, $tester->execute(['session' => $id, '--release-signer' => (string)$after['revision']]));
		$this->enabled = true;
		self::assertSame('preparing', $this->retry('retry-after-operator-release')['status']);
	}

	public function testOperatorCannotReleaseAnUnresolvedSubmission(): void {
		$row = $this->submittedSession(SessionState::UNCERTAIN);
		$this->moveExpiryToThePast((string)$row['id']);

		self::assertSame(1, $this->releaseCommand()->execute(['session' => (string)$row['id'], '--release-signer' => (string)$row['revision']]));
		self::assertSame('uncertain', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		$this->expectException(\DomainException::class);
		$this->retry('retry-before-abandonment');
	}

	public function testOperatorCannotReleaseACompletedSignature(): void {
		$reservation = $this->completedReservation();
		$completed = $this->sessions->get($reservation->sessionId, 'synthetic-user');

		$this->expectException(\DomainException::class);
		$this->sessions->releaseForOperator($reservation->sessionId, (int)$completed['revision']);
	}

	public function testOperatorReleasesTheSignerOnlyAfterTheUnpublishedSignedPdfIsRemoved(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);
		$row = $this->sessions->recordPublicationArtifact((string)$row['id'], 'synthetic-user', (int)$row['revision'], $this->artifact());
		$failed = $this->sessions->failPublication((string)$row['id'], 'synthetic-user', (int)$row['revision']);

		try {
			$this->sessions->releaseForOperator((string)$failed['id'], (int)$failed['revision']);
			self::fail('The signer must not be released while the unpublished signed PDF may remain');
		} catch (\DomainException $exception) {
			self::assertStringContainsString('unpublished signed PDF', $exception->getMessage());
		}
		$this->sessions->recordArtifactRemoval((string)$failed['id']);
		$this->sessions->releaseForOperator((string)$failed['id'], (int)$failed['revision']);

		self::assertSame('preparing', $this->retry('retry-after-artifact-removal')['status']);
	}

	public function testASessionClosedBeforeSubmissionHasNoSignerToRelease(): void {
		$closed = $this->advance($this->advance($this->create(), SessionState::READY_TO_SIGN), SessionState::FAILED);

		$this->expectException(\DomainException::class);
		$this->sessions->releaseForOperator((string)$closed['id'], (int)$closed['revision']);
	}

	private function signRequest(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('libresign_sign_request')->values([
			'uuid' => $qb->createNamedParameter(\OCP\Server::get(\OCP\Security\ISecureRandom::class)->generate(36, 'abcdef0123456789')),
			'display_name' => $qb->createNamedParameter('Retention signer'),
			'created_at' => $qb->createNamedParameter(new \DateTime(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$this->createdSignRequests[] = $id;
		return $id;
	}

	private function missingSignRequest(): int {
		$id = $this->signRequest();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('libresign_sign_request')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return $id;
	}

	/** @return array<string, int|string> */
	private function sessionFor(int $signRequestId, string $attemptId = 'retention-attempt'): array {
		$session = $this->sessions->create(
			'synthetic-user', $signRequestId, $attemptId, $this->integration(),
			'synthetic-credential', $this->certificate, 'file-123-etag-456',
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'),
		);
		$this->createdSessions[] = (string)$session['id'];
		return $session;
	}

	/** @return array<string, int|string> */
	private function uncertainFor(int $signRequestId): array {
		$row = $this->sessionFor($signRequestId);
		$row = $this->sessions->advance((string)$row['id'], 'synthetic-user', (int)$row['revision'], SessionState::READY_TO_SIGN,
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$row = $this->claim($row);
		return $this->advance($row, SessionState::UNCERTAIN);
	}

	private function storedRows(string $id): int {
		$rows = 0;
		foreach (['libresign_ext_sign_session' => 'public_id', 'libresign_ext_sign_private' => 'session_id',
			'libresign_ext_sign_audit' => 'session_id', 'libresign_ext_sign_attempt' => 'session_id'] as $table => $column) {
			$qb = $this->db->getQueryBuilder();
			$rows += (int)$qb->select($qb->func()->count('*'))->from($table)
				->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))
				->executeQuery()->fetchOne();
		}
		return $rows;
	}

	private function auditEvents(string $sessionId, string $event): int {
		$qb = $this->db->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('id'))->from('libresign_ext_sign_audit')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter($event)))
			->executeQuery()->fetchOne();
	}

	private function retentionJob(?SessionStore $sessions = null, int $batchSize = 500): \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions {
		return new \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions(
			\OCP\Server::get(\OCP\AppFramework\Utility\ITimeFactory::class),
			new \OCA\Libresign\Service\Signing\External\SessionRetention($sessions ?? $this->sessions, $this->artifactCleanup(),
				\OCP\Server::get(\Psr\Log\LoggerInterface::class), $batchSize),
		);
	}

	public function testSessionsOfDeletedRequestsThatCannotBeRemovedYetDoNotHoldBackTheNextBatch(): void {
		$liveSubmission = $this->uncertainFor($this->missingSignRequest());
		$expiredSubmission = $this->uncertainFor($this->missingSignRequest());
		$this->moveExpiryToThePast((string)$expiredSubmission['id']);
		$this->enabled = false;

		$this->retentionJob(batchSize: 1)->run(null);

		self::assertSame('uncertain', $this->sessions->get((string)$liveSubmission['id'], 'synthetic-user')['status']);
		self::assertSame(0, $this->storedRows((string)$expiredSubmission['id']));
	}

	public function testRetentionDeletesTheSessionsOfADeletedSignRequestOnceNothingCanStillBeSubmitted(): void {
		$kept = $this->sessionFor($this->signRequest());
		$unsubmitted = $this->sessionFor($this->missingSignRequest());
		$expiredSubmission = $this->uncertainFor($this->missingSignRequest());
		$this->moveExpiryToThePast((string)$expiredSubmission['id']);
		$liveSubmission = $this->uncertainFor($this->missingSignRequest());
		$this->enabled = false;

		$this->retentionJob()->run(null);

		self::assertSame(0, $this->storedRows((string)$unsubmitted['id']));
		self::assertSame(0, $this->storedRows((string)$expiredSubmission['id']));
		self::assertSame('uncertain', $this->sessions->get((string)$liveSubmission['id'], 'synthetic-user')['status']);
		self::assertSame('preparing', $this->sessions->get((string)$kept['id'], 'synthetic-user')['status']);
	}

	public function testRetentionClosesAnExpiredPreparationAndReleasesItsSigner(): void {
		$signRequestId = $this->signRequest();
		$stale = $this->sessionFor($signRequestId);
		$this->moveExpiryToThePast((string)$stale['id']);

		$this->retentionJob()->run(null);

		self::assertSame('expired', $this->sessions->get((string)$stale['id'], 'synthetic-user')['status']);
		$qb = $this->db->getQueryBuilder();
		self::assertSame(['active_request_id' => null, 'prepared_enc' => ''], $qb->select('active_request_id', 'prepared_enc')
			->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$stale['id'])))
			->executeQuery()->fetchAssociative());
		self::assertSame('preparing', $this->sessionFor($signRequestId, 'retention-retry')['status']);
	}

	public function testClosedSubmissionsWaitingForTheOperatorDoNotFillTheBatchOfExpiredPreparations(): void {
		$abandoned = $this->uncertainFor($this->signRequest());
		$this->moveExpiryToThePast((string)$abandoned['id']);
		$this->sessions->abandonForOperator((string)$abandoned['id'], (int)$abandoned['revision']);
		$stale = $this->sessionFor($this->signRequest(), 'stale-preparation');
		$this->moveExpiryToThePast((string)$stale['id']);

		$candidates = array_column($this->sessions->expiredPreparations(10000), 'id');

		self::assertContains((string)$stale['id'], $candidates);
		self::assertNotContains((string)$abandoned['id'], $candidates);
	}

	public function testRetentionPagesThroughTheExpiredPreparations(): void {
		$first = $this->sessionFor($this->signRequest(), 'first-stale-preparation');
		$second = $this->sessionFor($this->signRequest(), 'second-stale-preparation');
		$this->moveExpiryToThePast((string)$first['id']);
		$this->moveExpiryToThePast((string)$second['id']);

		$this->retentionJob(batchSize: 1)->run(null);

		self::assertSame('expired', $this->sessions->get((string)$first['id'], 'synthetic-user')['status']);
		self::assertSame('expired', $this->sessions->get((string)$second['id'], 'synthetic-user')['status']);
	}

	public function testRetentionLogsAnUnresolvedSubmissionBeforePurgingIt(): void {
		$expiredSubmission = $this->uncertainFor($this->missingSignRequest());
		$this->moveExpiryToThePast((string)$expiredSubmission['id']);
		$this->enabled = false;
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			self::stringContains('never resolved'),
			self::callback(static fn (array $context): bool => $context['session'] === (string)$expiredSubmission['id'] && $context['status'] === 'uncertain'),
		);
		$job = new \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions(
			\OCP\Server::get(\OCP\AppFramework\Utility\ITimeFactory::class),
			new \OCA\Libresign\Service\Signing\External\SessionRetention($this->sessions, $this->artifactCleanup(), $logger),
		);

		$job->run(null);

		self::assertSame(0, $this->storedRows((string)$expiredSubmission['id']));
	}

	public function testAPreparationRemovedDuringRetentionDoesNotStopTheRestOfTheCleanup(): void {
		$removed = $this->sessionFor($this->signRequest(), 'removed-during-retention');
		$this->moveExpiryToThePast((string)$removed['id']);
		$stale = $this->sessionFor($this->signRequest(), 'stale-preparation');
		$this->moveExpiryToThePast((string)$stale['id']);
		$orphan = $this->sessionFor($this->missingSignRequest(), 'orphaned-preparation');
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, fn () => $this->sessions->purge((string)$removed['id']));

		$this->retentionJob($store)->run(null);

		self::assertSame('expired', $this->sessions->get((string)$stale['id'], 'synthetic-user')['status']);
		self::assertSame(0, $this->storedRows((string)$orphan['id']));
	}

	public function testASubmissionClaimedAfterRetentionReadItIsNeverPurged(): void {
		$ready = $this->sessionFor($this->missingSignRequest());
		$ready = $this->sessions->advance((string)$ready['id'], 'synthetic-user', (int)$ready['revision'], SessionState::READY_TO_SIGN,
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$claimed = $this->claim($ready);

		try {
			$this->sessions->purge((string)$claimed['id']);
			self::fail('A live submission must not be purged');
		} catch (\DomainException) {
		}

		self::assertSame('signing_pending', $this->sessions->get((string)$claimed['id'], 'synthetic-user')['status']);
		self::assertNotNull($this->sessions->inspectForOperator((string)$claimed['id'])['operationId']);
	}

	public function testThePacketCheckCountsTheLongestIdentifiersOfTheSession(): void {
		$measured = $this->sessionFor($this->signRequest(), 'measured-preparation');
		$qb = $this->db->getQueryBuilder();
		$encryptedBytes = strlen((string)$qb->select('prepared_enc')->from('libresign_ext_sign_session')
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$measured['id'])))
			->executeQuery()->fetchOne());
		$limit = new class($this->db, $encryptedBytes + 1024 + 256) extends DatabasePacketLimit {
			public function __construct(
				IDBConnection $db,
				private int $limitBytes,
			) {
				parent::__construct($db);
			}

			#[\Override]
			public function bytes(): int {
				return $this->limitBytes;
			}
		};
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn(true);
		$store = new SessionStore($this->db, Server::get(ICrypto::class), $features, $this->integrations, $limit);

		$this->expectException(\OCA\Libresign\Exception\ExternalSigningStorageLimitException::class);
		$store->create(str_repeat('a', 255), $this->signRequest(), 'longest-identifiers', $this->integration(),
			str_repeat('c', 255), $this->certificate, str_repeat('r', 128),
			'synthetic-source-pdf', $this->prepared('synthetic-source-pdf'), new \DateTimeImmutable('+1 hour'));
	}

	public function testRetentionLeavesTheSignerOfAClosedSubmissionToTheOperator(): void {
		$signRequestId = $this->signRequest();
		$row = $this->uncertainFor($signRequestId);
		$this->moveExpiryToThePast((string)$row['id']);
		$this->sessions->abandonForOperator((string)$row['id'], (int)$row['revision']);

		$this->retentionJob()->run(null);

		self::assertSame('failed', $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		$this->expectException(\DomainException::class);
		$this->sessionFor($signRequestId, 'retention-retry');
	}

	public function testOnlyAReceivedSignatureCanBeFailedBeforeItsPublication(): void {
		$row = $this->submittedSession(SessionState::COMPLETING);

		$this->expectException(\DomainException::class);
		$this->sessions->failReceivedSignature((string)$row['id'], 'synthetic-user', (int)$row['revision']);
	}

	public function testStaleIntegrationRecordIsReportedAsAChangedIntegration(): void {
		$integration = $this->integration();
		$this->integrations->update($integration->id, $integration->revision, 'Renamed CSC', ['serviceUrl' => 'https://example.invalid']);

		$this->expectException(\DomainException::class);
		$this->expectExceptionMessage('External signing integration has changed or was disabled');
		$this->create($integration);
	}

	/** @return array<string, array{SessionState, SessionState}> */
	public static function receivedSignatureClosures(): array {
		return [
			'received to failed' => [SessionState::SIGNATURE_RECEIVED, SessionState::FAILED],
			'completing to failed' => [SessionState::COMPLETING, SessionState::FAILED],
		];
	}

	#[DataProvider('receivedSignatureClosures')]
	public function testGenericTransitionCannotDiscardAReceivedSignature(SessionState $state, SessionState $closedState): void {
		$row = $this->submittedSession($state);

		try {
			$this->advance($row, $closedState);
			self::fail('A received provider signature must not be discarded by a generic transition');
		} catch (\DomainException $exception) {
			self::assertStringContainsString('explicit reconciliation', $exception->getMessage());
		}
		self::assertSame($state->value, $this->sessions->get((string)$row['id'], 'synthetic-user')['status']);
		self::assertSame('synthetic-signature', $this->sessions->readSignature((string)$row['id'], 'synthetic-user'));
	}

	public function testExpiryIsReportedAsAnIsoInstantInUtc(): void {
		$instant = time() + 1800;
		$expiresAt = (new \DateTimeImmutable('@' . $instant))->setTimezone(new \DateTimeZone('America/Sao_Paulo'));

		$row = $this->create(null, 'synthetic-source-pdf', $expiresAt);

		self::assertSame(gmdate('Y-m-d\TH:i:s+00:00', $instant), $row['expiresAt']);
	}

	private function completedReservation(): SubmissionReservation {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');
		$completing = $this->reserve($this->sessions->get($reservation->sessionId, 'synthetic-user'));
		$this->sessions->markCompleted($reservation->sessionId, 'synthetic-user', (int)$completing['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		return $reservation;
	}

	public function testRepeatedProviderResultAfterCompletionIsADuplicate(): void {
		$reservation = $this->completedReservation();
		$completed = $this->sessions->get($reservation->sessionId, 'synthetic-user');

		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');

		self::assertSame($completed, $this->sessions->get($reservation->sessionId, 'synthetic-user'));
	}

	public function testProviderResultForAnotherOperationAfterCompletionIsAConflict(): void {
		$reservation = $this->completedReservation();

		$this->expectException(\OCA\Libresign\Exception\ExternalSigningRevisionConflictException::class);
		$this->sessions->recordReservedSignature(new SubmissionReservation($reservation->sessionId, $reservation->actorId,
			$reservation->revision, str_repeat('f', 32)), 'synthetic-signature');
	}

	public function testMalformedIntegrationFilterIsAUsageError(): void {
		$tester = new \Symfony\Component\Console\Tester\CommandTester(new \OCA\Libresign\Command\Signing\ReconcileExternal($this->sessions, $this->artifactCleanup()));

		self::assertSame(\Symfony\Component\Console\Command\Command::INVALID, $tester->execute(['--integration' => 'ABC']));
	}

	public function testRepeatedNotSubmittedResultIsADuplicate(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::NOT_SUBMITTED);
		$rejected = $this->sessions->get($reservation->sessionId, 'synthetic-user');

		$this->sessions->recordReservedFailure($reservation, \OCA\Libresign\Service\Signing\External\SubmissionFailure::NOT_SUBMITTED);

		self::assertSame($rejected, $this->sessions->get($reservation->sessionId, 'synthetic-user'));
	}

	public function testSessionWithAReceivedSignatureCannotResumeTheAuthorizationFlow(): void {
		$row = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);

		$this->expectException(\OCA\Libresign\Exception\ExternalSigningRevisionConflictException::class);
		$this->sessions->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testExpiredUnsubmittedSessionNoLongerReturnsItsContinuation(): void {
		$row = $this->create();
		$this->sessions->saveContinuation((string)$row['id'], 'synthetic-user', (int)$row['revision'], ['sad' => 'synthetic-authorization']);
		$this->moveExpiryToThePast((string)$row['id']);

		$this->expectException(\DomainException::class);
		$this->sessions->readContinuation((string)$row['id'], 'synthetic-user');
	}

	public function testExpiredSubmittedSessionStillReturnsItsContinuation(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->saveContinuation($reservation->sessionId, 'synthetic-user', $reservation->revision, ['pollingToken' => 'synthetic-token']);
		$this->moveExpiryToThePast($reservation->sessionId);

		self::assertSame(['pollingToken' => 'synthetic-token'], $this->sessions->readContinuation($reservation->sessionId, 'synthetic-user'));
	}

	public function testProviderResultWaitsForAConcurrentSessionWriteInsteadOfConflicting(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);

		$this->whileAnotherProcessWritesTheSession($reservation->sessionId, 'revision', 1,
			fn (SessionStore $store) => $store->recordReservedSignature($reservation, 'synthetic-signature'));

		self::assertSame('signature_received', $this->sessions->get($reservation->sessionId, 'synthetic-user')['status']);
	}

	public function testProviderResultIsRecordedWhileHoldingTheSessionRow(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$script = tempnam(sys_get_temp_dir(), 'ls-attempted-write-');
		self::assertIsString($script);
		file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
$db = \OCP\Server::get(\OCP\IDBConnection::class);
$db->executeStatement(match ($db->getDatabaseProvider()) {
	\OCP\IDBConnection::PLATFORM_POSTGRES => "SET lock_timeout = '1s'",
	\OCP\IDBConnection::PLATFORM_SQLITE => 'PRAGMA busy_timeout = 1000',
	default => 'SET SESSION innodb_lock_wait_timeout = 1',
});
echo "READY\n";
fflush(STDOUT);
fgets(STDIN);
$qb = $db->getQueryBuilder();
$qb->update('libresign_ext_sign_session')
	->set('revision', $qb->createFunction('revision + 1'))
	->where($qb->expr()->eq('public_id', $qb->createNamedParameter($argv[2])));
try {
	$qb->executeStatement();
	echo 'WRITTEN';
} catch (\OCP\DB\Exception $exception) {
	if (preg_match('/lock/i', $exception->getMessage()) !== 1) {
		throw $exception;
	}
	echo 'BLOCKED';
}
PHP);
		$input = new InputStream();
		$worker = $this->sessionWorker($script, $reservation->sessionId, '', $input);
		try {
			$worker->start();
			while (!str_contains($worker->getOutput(), "READY\n") && $worker->isRunning()) {
				$worker->checkTimeout();
				usleep(10_000);
			}
			self::assertSame("READY\n", $worker->getOutput(), $worker->getErrorOutput());
			$store = $this->storeObservingQueries(function (int $query) use ($worker, $input): void {
				if ($query === 2) {
					$input->write("GO\n");
					$input->close();
					$worker->wait();
				}
			});

			$store->recordReservedSignature($reservation, 'synthetic-signature');

			self::assertSame("READY\nBLOCKED", $worker->getOutput(), $worker->getErrorOutput());
		} finally {
			$input->close();
			$worker->stop(0);
			@unlink($script);
		}
		self::assertSame('signature_received', $this->sessions->get($reservation->sessionId, 'synthetic-user')['status']);
	}

	public function testContinuationIsNotSavedForASessionThatExpiresWhileTheWriteWaits(): void {
		$row = $this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));

		$this->whileAnotherProcessWritesTheSession((string)$row['id'], 'expiry', 2, function (SessionStore $store) use ($row): void {
			try {
				$store->saveContinuation((string)$row['id'], 'synthetic-user', (int)$row['revision'], ['pollingToken' => 'synthetic-token']);
				self::fail('A continuation was saved for a session that expired while the write waited');
			} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
			}
		});

		self::assertSame([], $this->sessions->readContinuation((string)$row['id'], 'synthetic-user'));
		self::assertSame((int)$row['revision'], (int)$this->sessions->get((string)$row['id'], 'synthetic-user')['revision']);
	}

	/** @param \Closure(SessionStore): void $operation */
	private function whileAnotherProcessWritesTheSession(string $id, string $change, int $contestedQuery, \Closure $operation): void {
		$script = tempnam(sys_get_temp_dir(), 'ls-concurrent-write-');
		self::assertIsString($script);
		$contestedTransactionReached = $script . '.reached';
		file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);
define('PHPUNIT_RUN', 1);
if ($argv[4] !== '') {
	define('PHPUNIT_CONFIG_DIR', $argv[4]);
}
require $argv[1] . '/lib/base.php';
$db = \OCP\Server::get(\OCP\IDBConnection::class);
$updateSession = function (string $column, mixed $value) use ($db, $argv): void {
	$qb = $db->getQueryBuilder();
	$qb->update('libresign_ext_sign_session')
		->set($column, $value instanceof \DateTime ? $qb->createNamedParameter($value, 'datetime') : $qb->createFunction($value))
		->where($qb->expr()->eq('public_id', $qb->createNamedParameter($argv[2])))
		->executeStatement();
};
$db->beginTransaction();
$updateSession('revision', $argv[3] === 'revision' ? 'revision + 1' : 'revision');
echo "LOCKED\n";
fflush(STDOUT);
$deadline = microtime(true) + 30;
while (!file_exists(__FILE__ . '.reached')) {
	if (microtime(true) > $deadline) {
		fwrite(STDERR, 'The contested transaction was never reached');
		exit(1);
	}
	usleep(10_000);
	clearstatcache();
}
if ($argv[3] === 'expiry') {
	$expiresAt = time() + 2;
	$updateSession('expires_at', new \DateTime('@' . $expiresAt));
	time_sleep_until($expiresAt + 1);
} else {
	usleep(500_000);
}
$releasedAt = microtime(true);
$db->commit();
echo $releasedAt . "\n";
PHP);
		$worker = $this->sessionWorker($script, $id, $change);
		try {
			$worker->start();
			while (!str_contains($worker->getOutput(), "LOCKED\n") && $worker->isRunning()) {
				$worker->checkTimeout();
				usleep(10_000);
			}
			self::assertSame("LOCKED\n", $worker->getOutput(), $worker->getErrorOutput());

			$contestedQueryFinishedAt = null;
			$operation($this->storeObservingQueries(function (int $query) use ($contestedQuery, &$contestedQueryFinishedAt): void {
				if ($query === $contestedQuery + 1) {
					$contestedQueryFinishedAt = microtime(true);
				}
			}, static fn (): bool => touch($contestedTransactionReached)));

			self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
			self::assertNotNull($contestedQueryFinishedAt);
			self::assertGreaterThanOrEqual((float)substr($worker->getOutput(), strlen("LOCKED\n")), $contestedQueryFinishedAt,
				'The contested query did not wait for the concurrent write');
		} finally {
			$worker->stop(0);
			@unlink($contestedTransactionReached);
			@unlink($script);
		}
	}

	/**
	 * @param \Closure(int): void $beforeQuery
	 * @param null|\Closure(): mixed $beforeTransaction
	 */
	private function storeObservingQueries(\Closure $beforeQuery, ?\Closure $beforeTransaction = null): SessionStore {
		$queries = 0;
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(function () use (&$queries, $beforeQuery) {
			$beforeQuery(++$queries);
			return $this->db->getQueryBuilder();
		});
		$connection->method('beginTransaction')->willReturnCallback(function () use ($beforeTransaction): void {
			if ($beforeTransaction instanceof \Closure) {
				$beforeTransaction();
			}
			$this->db->beginTransaction();
		});
		$connection->method('commit')->willReturnCallback(fn () => $this->db->commit());
		$connection->method('rollBack')->willReturnCallback(fn () => $this->db->rollBack());
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn(true);
		return new SessionStore($connection, Server::get(ICrypto::class), $features, $this->integrations, new DatabasePacketLimit($this->db));
	}

	/** @return array<string, array{array<string, string>, int}> */
	public static function reconcileCommandUsageErrors(): array {
		return [
			'abandon without a session' => [['--abandon' => '1'], \Symfony\Component\Console\Command\Command::INVALID],
			'release without a session' => [['--release-signer' => '1'], \Symfony\Component\Console\Command\Command::INVALID],
			'release and abandon together' => [['session' => str_repeat('a', 32), '--abandon' => '1', '--release-signer' => '1'], \Symfony\Component\Console\Command\Command::INVALID],
			'non positive release revision' => [['session' => str_repeat('a', 32), '--release-signer' => '0'], \Symfony\Component\Console\Command\Command::INVALID],
			'negative cursor' => [['--after' => '-1'], \Symfony\Component\Console\Command\Command::INVALID],
			'non numeric cursor' => [['--after' => 'next'], \Symfony\Component\Console\Command\Command::INVALID],
			'integration filter with a session' => [['session' => str_repeat('a', 32), '--integration' => str_repeat('b', 32)], \Symfony\Component\Console\Command\Command::INVALID],
			'cursor with a session' => [['session' => str_repeat('a', 32), '--after' => '5'], \Symfony\Component\Console\Command\Command::INVALID],
			'unknown session' => [['session' => str_repeat('a', 32)], \Symfony\Component\Console\Command\Command::FAILURE],
			'malformed session' => [['session' => 'not-a-session'], \Symfony\Component\Console\Command\Command::FAILURE],
		];
	}

	/** @param array<string, string> $input */
	#[DataProvider('reconcileCommandUsageErrors')]
	public function testReconcileCommandRefusesInvalidUsage(array $input, int $exitCode): void {
		$tester = new \Symfony\Component\Console\Tester\CommandTester(new \OCA\Libresign\Command\Signing\ReconcileExternal($this->sessions, $this->artifactCleanup()));

		self::assertSame($exitCode, $tester->execute($input));
	}

	public function testReconcileCommandRefusesANonPositiveRevisionWithoutChangingTheSession(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$row = $this->advance($this->claim($row), SessionState::UNCERTAIN);
		$this->moveExpiryToThePast((string)$row['id']);
		$before = $this->sessions->inspectForOperator((string)$row['id']);
		$tester = new \Symfony\Component\Console\Tester\CommandTester(new \OCA\Libresign\Command\Signing\ReconcileExternal($this->sessions, $this->artifactCleanup()));

		self::assertSame(\Symfony\Component\Console\Command\Command::INVALID, $tester->execute(['session' => (string)$row['id'], '--abandon' => '0']));
		self::assertSame($before, $this->sessions->inspectForOperator((string)$row['id']));
	}

	private function storeWithConcurrentChangeBeforeQuery(int $queryNumber, \Closure $concurrentChange): SessionStore {
		$queries = 0;
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(function () use (&$queries, $queryNumber, $concurrentChange) {
			if (++$queries === $queryNumber) {
				$concurrentChange();
			}
			return $this->db->getQueryBuilder();
		});
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn(true);
		return new SessionStore($connection, Server::get(ICrypto::class), $features, $this->integrations, new DatabasePacketLimit($this->db));
	}

	/** @return array<string, int|string> */
	private function completing(): array {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$reservation = $this->sessions->claimSigning((string)$row['id'], 'synthetic-user', (int)$row['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
		$this->sessions->recordReservedSignature($reservation, 'synthetic-signature');
		return $this->reserve($this->sessions->get($reservation->sessionId, 'synthetic-user'));
	}

	private function completeConcurrently(array $completing): \Closure {
		return fn (): array => $this->sessions->markCompleted((string)$completing['id'], 'synthetic-user', (int)$completing['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	public function testCompletionPreparationIsReadFromTheSameRowAsItsStatus(): void {
		$completing = $this->completing();
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, $this->completeConcurrently($completing));

		$prepared = $store->preparedForCompletion((string)$completing['id'], 'synthetic-user',
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);

		self::assertSame($this->prepared('synthetic-source-pdf')->upstream->state, $prepared->upstream->state);
	}

	public function testCompletionCertificateIsReadFromTheSameRowAsItsStatus(): void {
		$completing = $this->completing();
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, $this->completeConcurrently($completing));

		self::assertSame($this->certificate, $store->certificateForCompletion((string)$completing['id'], 12345, 'synthetic-user'));
	}

	public function testReceivedSignatureIsReadFromTheSameRowAsItsStatus(): void {
		$completing = $this->completing();
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, $this->completeConcurrently($completing));

		self::assertSame('synthetic-signature', $store->readSignature((string)$completing['id'], 'synthetic-user'));
	}

	public function testResumedPreparationIsReadFromTheSameRowAsItsStatus(): void {
		$row = $this->advance($this->create(), SessionState::READY_TO_SIGN);
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, function () use ($row): void {
			$this->moveExpiryToThePast((string)$row['id']);
			$this->sessions->expire((string)$row['id'], 'synthetic-user', (int)$row['revision']);
		});

		$prepared = $store->resume((string)$row['id'], 'synthetic-user', 'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);

		self::assertSame($this->prepared('synthetic-source-pdf')->upstream->state, $prepared->upstream->state);
	}

	public function testContinuationIsReadFromTheSameSnapshotAsItsStatus(): void {
		$created = $this->create();
		$row = $this->sessions->saveContinuation((string)$created['id'], 'synthetic-user', (int)$created['revision'], ['sad' => 'synthetic-authorization']);
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, fn (): array => $this->advance($row, SessionState::REJECTED));

		self::assertSame(['sad' => 'synthetic-authorization'], $store->readContinuation((string)$row['id'], 'synthetic-user'));
	}

	public function testContinuationIsNotSavedForASessionThatExpiresBeforeTheWrite(): void {
		$row = $this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));
		$store = $this->storeWithConcurrentChangeBeforeQuery(2, fn () => $this->moveExpiryToThePast((string)$row['id']));

		try {
			$store->saveContinuation((string)$row['id'], 'synthetic-user', (int)$row['revision'], ['pollingToken' => 'synthetic-token']);
			$this->fail('A continuation was saved for an expired session');
		} catch (\OCA\Libresign\Exception\ExternalSigningRevisionConflictException) {
		}

		self::assertSame([], $this->sessions->readContinuation((string)$row['id'], 'synthetic-user'));
		self::assertSame((int)$row['revision'], (int)$this->sessions->get((string)$row['id'], 'synthetic-user')['revision']);
	}

	/** @return array<string, array{string, bool}> */
	public static function signRequestHolders(): array {
		return [
			'preparing' => ['preparing', false],
			'interaction required' => ['interaction_required', true],
			'interaction required past its expiry' => ['expired interaction_required', false],
			'authorization pending' => ['authorization_pending', true],
			'ready to sign' => ['ready_to_sign', false],
			'signing pending' => ['signing_pending', true],
			'uncertain' => ['uncertain', true],
			'signature received' => ['signature_received', true],
			'completing' => ['completing', true],
			'completed' => ['completed', false],
			'rejected' => ['rejected', false],
			'expired' => ['expired', false],
			'failed before submission' => ['failed', false],
			'failed after submission' => ['failed after submission', true],
			'abandoned by the operator' => ['abandoned', true],
			'abandoned and released by the operator' => ['released', false],
		];
	}

	#[DataProvider('signRequestHolders')]
	public function testTellsWhetherAnExternalSessionHoldsTheSignRequest(string $situation, bool $holds): void {
		$this->sessionIn($situation);

		self::assertSame($holds, $this->sessions->holdsSignRequest(12345));
	}

	public function testASignRequestWithoutExternalSessionIsNotHeld(): void {
		$this->claim($this->advance($this->create(), SessionState::READY_TO_SIGN));

		self::assertFalse($this->sessions->holdsSignRequest(12346));
	}

	public function testAnExternalSessionStillHoldsTheSignRequestWhileExperimentalFeaturesAreOff(): void {
		$this->sessionIn('uncertain');
		$this->enabled = false;

		self::assertTrue($this->sessions->holdsSignRequest(12345));
	}

	private function sessionIn(string $situation): void {
		$ready = fn (): array => $this->advance($this->create(), SessionState::READY_TO_SIGN);
		match ($situation) {
			'preparing' => $this->create(),
			'interaction_required' => $this->advance($this->create(), SessionState::INTERACTION_REQUIRED),
			'expired interaction_required' => $this->moveExpiryToThePast((string)$this->advance($this->create(), SessionState::INTERACTION_REQUIRED)['id']),
			'authorization_pending' => $this->advance($this->create(), SessionState::AUTHORIZATION_PENDING),
			'ready_to_sign' => $ready(),
			'signing_pending' => $this->claim($ready()),
			'uncertain', 'signature_received', 'completing' => $this->submittedSession(SessionState::from($situation)),
			'completed' => $this->completedSession(),
			'rejected' => $this->advance($ready(), SessionState::REJECTED),
			'expired' => $this->expiredSession($ready()),
			'failed' => $this->advance($ready(), SessionState::FAILED),
			'failed after submission' => $this->failedSubmission(),
			'abandoned' => $this->abandonedSubmission(),
			'released' => $this->releasedSubmission(),
		};
	}

	/** @return array<string, int|string> */
	private function completedSession(): array {
		$completing = $this->submittedSession(SessionState::COMPLETING);
		return $this->sessions->markCompleted((string)$completing['id'], 'synthetic-user', (int)$completing['revision'],
			'file-123-etag-456', 'synthetic-source-pdf', $this->certificate);
	}

	/**
	 * @param array<string, int|string> $ready
	 * @return array<string, int|string>
	 */
	private function expiredSession(array $ready): array {
		$this->moveExpiryToThePast((string)$ready['id']);
		return $this->sessions->expire((string)$ready['id'], 'synthetic-user', (int)$ready['revision']);
	}

	/** @return array<string, int|string> */
	private function failedSubmission(): array {
		$received = $this->submittedSession(SessionState::SIGNATURE_RECEIVED);
		return $this->sessions->failReceivedSignature((string)$received['id'], 'synthetic-user', (int)$received['revision']);
	}

	/** @return array<string, int|string> */
	private function abandonedSubmission(): array {
		$uncertain = $this->submittedSession(SessionState::UNCERTAIN);
		$this->moveExpiryToThePast((string)$uncertain['id']);
		$this->sessions->abandonForOperator((string)$uncertain['id'], (int)$uncertain['revision']);
		return $this->sessions->get((string)$uncertain['id'], 'synthetic-user');
	}

	private function releasedSubmission(): void {
		$abandoned = $this->abandonedSubmission();
		$this->sessions->releaseForOperator((string)$abandoned['id'], (int)$abandoned['revision']);
	}
}
