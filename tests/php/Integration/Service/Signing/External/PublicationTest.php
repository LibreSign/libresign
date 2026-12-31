<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Command\Signing\ReconcileExternal;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCA\Libresign\Service\SequentialSigningService;
use OCA\Libresign\Service\Signature\ExternalPdfSigningService;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\DocumentRevision;
use OCA\Libresign\Service\Signing\External\DocumentSource;
use OCA\Libresign\Service\Signing\External\FileOwnerSession;
use OCA\Libresign\Service\Signing\External\ImmutableArtifactStore;
use OCA\Libresign\Service\Signing\External\Publication;
use OCA\Libresign\Service\Signing\External\PublicationArtifactCleanup;
use OCA\Libresign\Service\Signing\External\PublicationCommitter;
use OCA\Libresign\Service\Signing\External\PublicationContext;
use OCA\Libresign\Service\Signing\External\PublicationEligibility;
use OCA\Libresign\Service\Signing\External\PublicationLock;
use OCA\Libresign\Service\Signing\External\PublicationNotifications;
use OCA\Libresign\Service\Signing\External\PublicationPreparer;
use OCA\Libresign\Service\Signing\External\PublicationTransaction;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SignedFileWriter;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureActorDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureMetadataDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureProfile;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Lock\LockedException;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('DB')]
final class PublicationTest extends \OCA\Libresign\Tests\Integration\TestCase {
	use SyntheticTimestamps;

	private const string DIGEST_INFO_SHA256 = '3031300d060960864801650304020105000420';

	private IDBConnection $db;
	private ExternalIntegrationStore $integrations;
	private SessionStore $sessions;
	private ExternalPdfSigningService $pdfSigning;
	private PdfSignatureValidationService $signatureValidation;
	private bool $enabled = true;
	/** @var list<string> */
	private array $createdSessions = [];
	/** @var list<string> */
	private array $createdIntegrations = [];
	private string $certificate;
	private \OpenSSLAsymmetricKey $key;
	private Folder $folder;
	private File $source;
	private FileEntity $file;
	private SignRequest $request;
	private string $actor;
	private PublicationNotifications $notifications;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->integrations = Server::get(ExternalIntegrationStore::class);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$this->sessions = new SessionStore($this->db, Server::get(ICrypto::class), $features, $this->integrations, new DatabasePacketLimit($this->db));
		$l10n = Server::get(IFactory::class)->get('libresign');
		$this->signatureValidation = new PdfSignatureValidationService(
			$this->getMockAppConfigWithReset(), $l10n, Server::get(LoggerInterface::class));
		$this->pdfSigning = new ExternalPdfSigningService($this->signatureValidation, new DocMdpHandler($l10n));
		[$this->certificate, $this->key] = $this->signer();
		$this->notifications = new class() implements PublicationNotifications {
			/** @var list<array{int, ?int}> */
			public array $dispatched = [];
			/** @var list<list<int>> */
			public array $activated = [];

			/**
			 * @param SignRequest[] $activated
			 */
			#[\Override]
			public function dispatch(FileEntity $file, SignRequest $request, File $output, int $previousStatus, array $activated): void {
				$this->activated[] = array_map(static fn (SignRequest $signer): int => (int)$signer->getId(), $activated);
				$qb = Server::get(IDBConnection::class)->getQueryBuilder();
				$status = $qb->select('status')->from('libresign_sign_request')
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$request->getId(), IQueryBuilder::PARAM_INT)))
					->executeQuery()->fetchOne();
				$this->dispatched[] = [(int)$status, $output->getId()];
			}
		};
		$this->persistRequest();
	}

	#[\Override]
	public function tearDown(): void {
		try {
			foreach ($this->createdSessions as $id) {
				foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))->executeStatement();
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_ext_sign_session')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			foreach ($this->createdIntegrations as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_signing_integration')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		} finally {
			parent::tearDown();
		}
	}

	/** @return array{string, \OpenSSLAsymmetricKey} */
	private function signer(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
		$config = tempnam(sys_get_temp_dir(), 'ls-publication-cert-');
		self::assertIsString($config);
		try {
			file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[v3_signer]\nbasicConstraints = critical,CA:FALSE\nkeyUsage = critical,digitalSignature,nonRepudiation\nsubjectKeyIdentifier = hash\n");
			$csr = openssl_csr_new(['commonName' => 'Synthetic external signer'], $key);
			self::assertNotFalse($csr);
			$certificate = openssl_csr_sign($csr, null, $key, 1, [
				'config' => $config, 'x509_extensions' => 'v3_signer', 'digest_alg' => 'sha256',
			]);
			self::assertNotFalse($certificate);
			self::assertTrue(openssl_x509_export($certificate, $pem));
			return [$pem, $key];
		} finally {
			@unlink($config);
		}
	}

	private function pdf(): string {
		$pdf = file_get_contents(dirname(__DIR__, 4) . '/fixtures/pdfs/small_valid.pdf');
		self::assertIsString($pdf);
		return $pdf;
	}

	private function persistRequest(): void {
		$user = $this->createAccount('publication-owner-' . bin2hex(random_bytes(5)), 'discard-after-test');
		$this->folder = Server::get(IRootFolder::class)->getUserFolder($user->getUID())->newFolder('contracts');
		$this->source = $this->folder->newFile('contract.pdf', $this->pdf());
		$file = new FileEntity();
		$file->setUuid(bin2hex(random_bytes(16)));
		$file->setName($this->source->getName());
		$file->setNodeId($this->source->getId());
		$file->setUserId($user->getUID());
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$this->file = Server::get(FileMapper::class)->insert($file);
		$request = new SignRequest();
		$request->setUuid(bin2hex(random_bytes(16)));
		$request->setFileId($this->file->getId());
		$request->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$request->setDisplayName('Synthetic external signer');
		$request->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$this->request = Server::get(SignRequestMapper::class)->insert($request);
		$this->actor = 'sign-request:' . $this->request->getId();
	}

	private function integration(): ExternalIntegrationRecord {
		$record = $this->integrations->create('csc', 'Synthetic provider', ['serviceUrl' => 'https://example.invalid'], []);
		$this->createdIntegrations[] = $record->id;
		return $this->integrations->setEnabled($record->id, $record->revision, true);
	}

	private function context(string $pdf): SigningContextDto {
		return new SigningContextDto(new PdfContentDto($pdf), new SigningOptionsDto(
			metadata: new SignatureMetadataDto(actor: new SignatureActorDto(name: 'Synthetic external signer')),
			signatureProfile: SignatureProfile::PdfBasic, useDefaultAppearance: false,
		), new SigningCertificateDto($this->certificate));
	}

	/** @return array<string, int|string> */
	private function completingSession(?\OpenSSLAsymmetricKey $signingKey = null, ?SignRequest $request = null, ?File $source = null, bool $timestamped = false, string $addedToTheSource = ''): array {
		$request ??= $this->request;
		$source ??= $this->source;
		$actor = 'sign-request:' . $request->getId();
		$pdf = $source->getContent();
		$etag = DocumentRevision::freshEntry($source)->getEtag();
		$prepared = $this->pdfSigning->prepare($this->context($pdf . $addedToTheSource));
		$session = $this->sessions->create($actor, $request->getId(), 'publication-attempt',
			$this->integration(), 'synthetic-credential', $this->certificate, $etag, $pdf, $prepared,
			new \DateTimeImmutable('+1 hour'), footer: $addedToTheSource);
		$this->createdSessions[] = (string)$session['id'];
		$session = $this->sessions->advance((string)$session['id'], $actor, (int)$session['revision'],
			SessionState::READY_TO_SIGN, $etag, $pdf, $this->certificate);
		$reservation = $this->sessions->claimSigning((string)$session['id'], $actor, (int)$session['revision'],
			$etag, $pdf, $this->certificate);
		self::assertTrue(openssl_private_encrypt(hex2bin(self::DIGEST_INFO_SHA256) . $prepared->upstream->payload->input(),
			$signature, $signingKey ?? $this->key, OPENSSL_PKCS1_PADDING));
		$this->sessions->recordReservedSignature($reservation, $signature);
		$received = $this->sessions->get((string)$session['id'], $actor);
		$documentTimestamp = null;
		if ($timestamped) {
			$this->timestampUrl = 'https://tsa.example.org';
			$signedPdf = $this->pdfSigning->complete($prepared, $signature, $pdf, $this->certificate);
			$documentTimestamp = $this->timestamper(new SyntheticTimestampAuthority())->request($signedPdf);
		}
		return $this->sessions->reservePublication((string)$session['id'], $actor, (int)$received['revision'],
			$etag, $pdf, $this->certificate, $documentTimestamp);
	}

	private function preparer(): PublicationPreparer {
		return new PublicationPreparer($this->sessions, Server::get(FileMapper::class),
			Server::get(DocumentSource::class), Server::get(ImmutableArtifactStore::class),
			$this->pdfSigning, $this->integrations, Server::get(PublicationEligibility::class), $this->timestamper());
	}

	private function committer(?IDBConnection $db = null, ?NotificationDeliveryMapper $deliveries = null): PublicationCommitter {
		return new PublicationCommitter($db ?? $this->db, $this->sessions, Server::get(FileMapper::class),
			Server::get(SignRequestMapper::class), Server::get(FileStatusService::class),
			Server::get(SigningWorkflowStatusResolver::class), Server::get(SequentialSigningService::class),
			$deliveries ?? Server::get(NotificationDeliveryMapper::class), Server::get(PublicationEligibility::class),
			Server::get(IdDocApprovalGuard::class), Server::get(LoggerInterface::class), Server::get(SignedFileWriter::class));
	}

	private function cleanup(): PublicationArtifactCleanup {
		return new PublicationArtifactCleanup($this->sessions, Server::get(FileMapper::class),
			Server::get(IRootFolder::class), Server::get(IUserManager::class), Server::get(PublicationLock::class),
			Server::get(FileOwnerSession::class), Server::get(SignedFileWriter::class),
			Server::get(LoggerInterface::class));
	}

	private function publication(?PublicationTransaction $transaction = null): Publication {
		return new Publication($this->preparer(), $transaction ?? $this->committer(),
			$this->notifications, $this->cleanup(), $this->sessions,
			Server::get(PublicationLock::class), Server::get(LoggerInterface::class));
	}

	/** @return list<string> */
	private function names(): array {
		$names = array_map(static fn (\OCP\Files\Node $node): string => $node->getName(), $this->folder->getDirectoryListing());
		sort($names);
		return $names;
	}

	private function storedRequest(): SignRequest {
		Server::get(SignRequestMapper::class)->invalidateEntityCache($this->request);
		return Server::get(SignRequestMapper::class)->getById($this->request->getId());
	}

	private function storedSignRequest(int $id): SignRequest {
		$signRequests = Server::get(SignRequestMapper::class);
		$signRequest = new SignRequest();
		$signRequest->setId($id);
		$signRequests->invalidateEntityCache($signRequest);
		return $signRequests->getById($id);
	}

	private function storedFile(): FileEntity {
		Server::get(FileMapper::class)->invalidateEntityCache($this->file);
		return Server::get(FileMapper::class)->getById($this->file->getId());
	}

	/** @param list<string> $files */
	private function assertNothingWasPublished(array $files = ['contract.pdf']): void {
		self::assertSame([], $this->notifications->dispatched);
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedRequest()->getStatusEnum());
		self::assertNull($this->storedRequest()->getSignedHash());
		self::assertNull($this->storedFile()->getSignedNodeId());
		self::assertSame($files, $this->names());
	}

	public function testTheApplicationContainerBuildsThePublication(): void {
		self::assertInstanceOf(Publication::class, Server::get(Publication::class));
	}

	public function testARetriedPublicationWritesTheSameTimestampedPdf(): void {
		$session = $this->completingSession(timestamped: true);
		$first = $this->preparer()->prepare($this->storedFile(), $this->storedRequest(), $this->actor, (string)$session['id'], $this->certificate);

		$published = $this->publication()->publish($this->storedFile(), $this->storedRequest(), $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame($first->signedHash, $published['signedHash']);
		self::assertSame(2, (new PdfSignatureInventoryReader())->readFromString($first->output->getContent())->activeSignatureCount);
	}

	public function testARetriedPublicationWritesTheSamePreparedPdf(): void {
		$session = $this->completingSession(addedToTheSource: "% footer\n");
		$first = $this->preparer()->prepare($this->storedFile(), $this->storedRequest(), $this->actor, (string)$session['id'], $this->certificate);

		$published = $this->publication()->publish($this->storedFile(), $this->storedRequest(), $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame($first->signedHash, $published['signedHash']);
		self::assertStringStartsWith($this->pdf() . "% footer\n", $first->output->getContent());
		self::assertSame($this->pdf(), $this->source->getContent());
	}

	public function testATimestampThatDoesNotBelongToTheSignedPdfClosesThePublication(): void {
		$session = $this->completingSession(timestamped: true);
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('timestamp_enc', $qb->createNamedParameter(Server::get(ICrypto::class)->encrypt(base64_encode((string)gzcompress('another timestamp')))))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter((string)$session['id'])))
			->executeStatement();

		$this->expectException(ExternalSigningPublicationClosedException::class);
		$this->preparer()->prepare($this->storedFile(), $this->storedRequest(), $this->actor, (string)$session['id'], $this->certificate);
	}

	public function testTheSignedPdfIsPublishedIntoTheSigningRequestExactlyOnce(): void {
		$session = $this->completingSession();
		$original = $this->source->getContent();

		$published = $this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame('completed', $published['status']);
		self::assertSame('completed', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		$stored = $this->storedRequest();
		self::assertSame(SignRequestStatus::SIGNED, $stored->getStatusEnum());
		self::assertSame($published['signedHash'], $stored->getSignedHash());
		self::assertSame($published['signedNodeId'], $this->storedFile()->getSignedNodeId());
		self::assertSame(FileStatus::SIGNED->value, $this->storedFile()->getStatus());
		self::assertSame($original, $this->source->getContent());
		$output = $this->folder->getFirstNodeById($published['signedNodeId']);
		self::assertInstanceOf(File::class, $output);
		self::assertSame($published['signedHash'], hash('sha256', $output->getContent()));
		$validations = $this->signatureValidation->validateFromString($output->getContent());
		self::assertCount(1, $validations);
		self::assertTrue($validations[0]['signatureValidation']['isValid']);
		self::assertSame([[SignRequestStatus::SIGNED->value, $published['signedNodeId']]], $this->notifications->dispatched);

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A completed publication must not publish again');
		} catch (\DomainException $exception) {
			self::assertStringContainsString('has not been reserved', $exception->getMessage());
		}
		self::assertCount(2, $this->names());
	}

	private function secondSigner(): SignRequest {
		$second = new SignRequest();
		$second->setUuid(bin2hex(random_bytes(16)));
		$second->setFileId($this->file->getId());
		$second->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$second->setDisplayName('Second synthetic signer');
		$second->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		return Server::get(SignRequestMapper::class)->insert($second);
	}

	public function testALaterSignerSignsTheSameSignedPdfLikeTheNativeSigningFlow(): void {
		$second = $this->secondSigner();
		$first = $this->publication()->publish($this->file, $this->request, $this->actor,
			(string)$this->completingSession()['id'], $this->certificate);
		$signed = $this->folder->getFirstNodeById($first['signedNodeId']);
		self::assertInstanceOf(File::class, $signed);
		$secondActor = 'sign-request:' . $second->getId();
		$session = $this->completingSession(null, $second, $signed);

		$published = $this->publication()->publish($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);

		self::assertSame($first['signedNodeId'], $published['signedNodeId']);
		self::assertSame($first['signedNodeId'], $this->storedFile()->getSignedNodeId());
		self::assertSame(FileStatus::SIGNED->value, $this->storedFile()->getStatus());
		self::assertCount(2, $this->names());
		$content = $this->folder->getFirstNodeById($first['signedNodeId'])->getContent();
		self::assertSame($published['signedHash'], hash('sha256', $content));
		self::assertSame($published['signedHash'], $this->storedSignRequest((int)$second->getId())->getSignedHash());
		$validations = $this->signatureValidation->validateFromString($content);
		self::assertCount(2, $validations);
		self::assertTrue($validations[0]['signatureValidation']['isValid']);
		self::assertTrue($validations[1]['signatureValidation']['isValid']);
		self::assertSame('completed', $this->sessions->get((string)$session['id'], $secondActor)['status']);
	}

	/** @return array{SignRequest, string, array<string, int|string>, File, string} */
	private function laterSignerSession(): array {
		$second = $this->secondSigner();
		$first = $this->publication()->publish($this->file, $this->request, $this->actor,
			(string)$this->completingSession()['id'], $this->certificate);
		$signed = $this->folder->getFirstNodeById($first['signedNodeId']);
		self::assertInstanceOf(File::class, $signed);
		$previous = $signed->getContent();
		$session = $this->completingSession(null, $second, $signed);
		return [$second, 'sign-request:' . $second->getId(), $session, $signed, $previous];
	}

	/** @param \Closure(PublicationContext): void $before */
	private function commitAfter(\Closure $before): PublicationTransaction {
		return new class($this->committer(), $before) implements PublicationTransaction {
			public function __construct(
				private PublicationTransaction $inner,
				private \Closure $before,
			) {
			}

			#[\Override]
			public function commit(PublicationContext $context): array {
				($this->before)($context);
				return $this->inner->commit($context);
			}
		};
	}

	/** Runs a publication whose transaction is rolled back at its last step. */
	private function publishAndRollBack(SignRequest $request, string $sessionId): void {
		try {
			$this->publication($this->commitAfter(function (): void {
				$this->enabled = false;
			}))->publish($this->storedFile(), $request, 'sign-request:' . $request->getId(), $sessionId, $this->certificate);
			self::fail('The publication transaction should have been rolled back');
		} catch (\DomainException $exception) {
			self::assertNotInstanceOf(ExternalSigningPublicationClosedException::class, $exception);
		} finally {
			$this->enabled = true;
		}
	}

	public function testARolledBackUpdateRestoresTheSignedPdfAndARetryPublishesTheSameBytes(): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();

		$this->publishAndRollBack($second, (string)$session['id']);

		self::assertSame($previous, $signed->getContent());
		self::assertSame(strlen($previous), $this->folder->get($signed->getName())->getSize());
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedSignRequest((int)$second->getId())->getStatusEnum());
		self::assertSame('completing', $this->sessions->get((string)$session['id'], $secondActor)['status']);
		$journal = $this->sessions->publicationArtifact((string)$session['id'], $secondActor);
		self::assertNotNull($journal);

		$published = $this->publication()->publish($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);

		self::assertSame($journal->sha256, $published['signedHash']);
		self::assertSame($published['signedHash'], hash('sha256', $signed->getContent()));
		self::assertSame(strlen($signed->getContent()), $this->folder->get($signed->getName())->getSize());
	}

	public function testAnUpdateWrittenBeforeAnInterruptedCommitIsPublishedByTheRetry(): void {
		[$second, $secondActor, $session, $signed] = $this->laterSignerSession();
		$context = $this->preparer()->prepare($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);
		self::assertNotNull($context->pendingContent);
		$signed->putContent($context->pendingContent);

		$published = $this->publication()->publish($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);

		self::assertSame($context->signedHash, $published['signedHash']);
		self::assertSame(SignRequestStatus::SIGNED, $this->storedSignRequest((int)$second->getId())->getStatusEnum());
		self::assertCount(2, $this->signatureValidation->validateFromString($signed->getContent()));
		self::assertSame('completed', $this->sessions->get((string)$session['id'], $secondActor)['status']);
	}

	/** @return array<string, array{bool, string}> */
	public static function unpublishedUpdates(): array {
		return [
			'unchanged update' => [false, 'removed'],
			'update edited by a user' => [true, 'preserved'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unpublishedUpdates')]
	public function testTheOperatorRestoresTheSignedPdfOfAnUnpublishedUpdate(bool $editedAfterwards, string $result): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();
		$context = $this->preparer()->prepare($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);
		self::assertNotNull($context->pendingContent);
		$written = $editedAfterwards ? $context->pendingContent . "\n%edited" : $context->pendingContent;
		$signed->putContent($written);

		self::assertSame($result, $this->cleanup()->discard((string)$session['id']));

		self::assertSame($editedAfterwards ? $written : $previous, $signed->getContent());
	}

	public function testTheOperatorSeesWhichSignedPdfAnUnpublishedUpdateChanged(): void {
		[$second, $secondActor, $session, $signed] = $this->laterSignerSession();
		$this->preparer()->prepare($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id']]));

		self::assertStringContainsString('update of file ' . $signed->getId(), $command->getDisplay());
	}

	public function testUndoingTheUpdateOfADeletedRequestWaitsForThePublicationOfItsSession(): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();
		$sessionId = (string)$session['id'];
		$context = $this->preparer()->prepare($this->storedFile(), $second, $secondActor, $sessionId, $this->certificate);
		$signed->putContent((string)$context->pendingContent);
		Server::get(SignRequestMapper::class)->delete($second);
		$this->expire($sessionId);
		$this->sessions->abandonForOperator($sessionId, $this->sessions->inspectForOperator($sessionId)['revision']);

		try {
			Server::get(PublicationLock::class)->run($sessionId, fn (): string => $this->cleanup()->discard($sessionId));
			self::fail('The update must not be undone while its session is being published');
		} catch (LockedException) {
		}

		self::assertSame($context->pendingContent, $signed->getContent());
		self::assertSame('removed', $this->cleanup()->discard($sessionId));
		self::assertSame($previous, $signed->getContent());
	}

	public function testASignedPdfEditedBeforeTheUpdateIsCommittedClosesThePublicationAndKeepsTheEdit(): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();
		$context = $this->preparer()->prepare($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);
		$edited = $previous . "\n%edited";
		$signed->putContent($edited);

		try {
			$this->committer()->commit($context);
			self::fail('An edited signed PDF must not be overwritten');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame($edited, $signed->getContent());
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedSignRequest((int)$second->getId())->getStatusEnum());
	}

	public function testASignedPdfCannotBeEditedWhileItsUpdateIsBeingCommitted(): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();
		$context = $this->preparer()->prepare($this->storedFile(), $second, $secondActor, (string)$session['id'], $this->certificate);
		$refused = false;
		$deliveries = $this->createMock(NotificationDeliveryMapper::class);
		$deliveries->method('cancelPendingInvitations')->willReturnCallback(function () use ($signed, $previous, &$refused): int {
			try {
				$signed->putContent($previous . "\n%edited");
			} catch (LockedException) {
				$refused = true;
			}
			return 0;
		});

		$this->committer(null, $deliveries)->commit($context);

		self::assertTrue($refused);
		self::assertSame($context->signedHash, hash('sha256', $signed->getContent()));
		self::assertSame(SignRequestStatus::SIGNED, $this->storedSignRequest((int)$second->getId())->getStatusEnum());
	}

	public function testASignedPdfIsRestoredWhenTheOperatorClosesTheSessionBeforeTheUpdateIsWritten(): void {
		[$second, $secondActor, $session, $signed, $previous] = $this->laterSignerSession();
		$sessionId = (string)$session['id'];
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));
		$closing = null;
		$transaction = $this->commitAfter(function () use ($command, $sessionId, &$closing): void {
			$this->expire($sessionId);
			$revision = $this->sessions->inspectForOperator($sessionId)['revision'];
			$closing = $command->execute(['session' => $sessionId, '--abandon' => (string)$revision]);
		});

		try {
			$this->publication($transaction)->publish($this->storedFile(), $second, $secondActor, $sessionId, $this->certificate);
			self::fail('A session closed by the operator must not be published');
		} catch (\DomainException) {
		}

		self::assertSame(1, $closing, 'The operator has to retry the removal while the publication is running');
		self::assertSame($previous, $signed->getContent());
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedSignRequest((int)$second->getId())->getStatusEnum());
		$state = $this->sessions->inspectForOperator($sessionId);
		self::assertSame('failed', $state['status']);
		self::assertTrue($state['artifactRemoved']);
	}

	public function testTheNextSignerFollowsTheSigningOrderInForceWhenPublishing(): void {
		$signRequests = Server::get(SignRequestMapper::class);
		$this->file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->file = Server::get(FileMapper::class)->update($this->file);
		$next = $this->draftSigner(3);
		$session = $this->completingSession();
		$transaction = $this->commitAfter(function () use ($signRequests): void {
			$reordered = $this->storedRequest();
			$reordered->setSigningOrder(2);
			$signRequests->update($reordered);
		});

		$this->publication($transaction)->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedSignRequest((int)$next->getId())->getStatusEnum());
		self::assertSame([[(int)$next->getId()]], $this->notifications->activated);
	}

	private function draftSigner(int $order): SignRequest {
		$signer = new SignRequest();
		$signer->setUuid(bin2hex(random_bytes(16)));
		$signer->setFileId($this->file->getId());
		$signer->setSigningOrder($order);
		$signer->setStatusEnum(SignRequestStatus::DRAFT);
		$signer->setDisplayName('Next signer');
		$signer->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		return Server::get(SignRequestMapper::class)->insert($signer);
	}

	public function testTheSignerCertificateIsStoredLikeTheNativeSigningFlow(): void {
		$session = $this->completingSession();

		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		$parsed = openssl_x509_parse($this->certificate);
		self::assertIsArray($parsed);
		$metadata = $this->storedRequest()->getMetadata();
		self::assertEquals([
			'serialNumber' => $parsed['serialNumber'],
			'serialNumberHex' => $parsed['serialNumberHex'],
			'hash' => $parsed['hash'],
			'subject' => $parsed['subject'],
		], $metadata['certificate_info']);
		self::assertEquals(['sessionId' => (string)$session['id'], 'driver' => 'csc'], $metadata['external_signing']);
	}

	public function testAChangedSourceClosesThePublicationWithoutPublishing(): void {
		$session = $this->completingSession();
		$this->source->putContent($this->pdf() . "\n% changed after signing");

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A changed document must never be published as signed');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame('failed', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedRequest()->getStatusEnum());
		self::assertNull($this->storedFile()->getSignedNodeId());
		self::assertNull($this->sessions->findForSignRequest($this->request->getId(), $this->actor));
	}

	public function testASourceChangedWhileTheSignedPdfIsCreatedReleasesTheSigner(): void {
		$session = $this->completingSession();
		$armed = true;
		Server::get(IEventDispatcher::class)->addListener('\\' . \OCP\Files::class . '::postCreate',
			function (GenericEvent $event) use (&$armed): void {
				$node = $event->getSubject();
				if (!$armed || !$node instanceof Node || !str_contains($node->getName(), '_signed_')) {
					return;
				}
				$armed = false;
				$this->source->putContent($this->pdf() . "\n% changed while signing");
			});

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A changed document must never be published as signed');
		} catch (ExternalSigningPublicationClosedException) {
		} finally {
			$armed = false;
		}

		self::assertFalse($armed);
		self::assertSame(['contract.pdf'], $this->names());
		self::assertNull($this->sessions->findForSignRequest($this->request->getId(), $this->actor));
	}

	/** @return array<string, array{bool}> */
	public static function signedPdfsLeftByAnEarlierAttempt(): array {
		return [
			'removed because unchanged' => [false],
			'kept because changed by a user' => [true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('signedPdfsLeftByAnEarlierAttempt')]
	public function testAChangedSourceLeavesTheSignerToTheOperatorOnlyWhenTheSignedPdfIsKept(bool $kept): void {
		$session = $this->completingSession();
		$context = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		if ($kept) {
			$context->output->putContent('changed by a user');
		}
		$this->source->putContent($this->pdf() . "\n% changed after signing");

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A changed document must never be published as signed');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame($kept, $this->sessions->inspectForOperator((string)$session['id'])['artifactKept']);
		self::assertSame($kept ? 'failed' : null, $this->sessions->findForSignRequest($this->request->getId(), $this->actor)['status'] ?? null);
		$qb = $this->db->getQueryBuilder();
		$released = $qb->select('id')->from('libresign_ext_sign_audit')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter((string)$session['id'])))
			->andWhere($qb->expr()->eq('event', $qb->createNamedParameter('released_after_source_change')))
			->executeQuery()->fetchOne();
		self::assertSame(!$kept, $released !== false);
	}

	public function testASignatureThatFailsValidationClosesThePublicationWithoutPublishing(): void {
		[, $otherKey] = $this->signer();
		$session = $this->completingSession($otherKey);

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('An invalid signature must never be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame('failed', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		$this->assertNothingWasPublished();
		self::assertSame('failed', $this->sessions->findForSignRequest($this->request->getId(), $this->actor)['status'] ?? null);
	}

	/** @return array<string, array{\Closure(self): void}> */
	public static function closedRequests(): array {
		return [
			'canceled document' => [static function (self $test): void {
				$test->setFileStatus(FileStatus::CANCELED);
			}],
			'deleted document' => [static function (self $test): void {
				$test->setFileStatus(FileStatus::DELETED);
			}],
			'document inside an envelope' => [static function (self $test): void {
				$test->placeInsideAnEnvelope();
			}],
			'rejected identification document' => [static function (self $test): void {
				$test->rejectAsIdentificationDocument();
			}],
		];
	}

	public function setFileStatus(FileStatus $status): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_file')
			->set('status', $qb->createNamedParameter($status->value, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->file->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		Server::get(FileMapper::class)->invalidateEntityCache($this->file);
	}

	public function placeInsideAnEnvelope(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_file')
			->set('parent_file_id', $qb->createNamedParameter($this->file->getId(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->file->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		Server::get(FileMapper::class)->invalidateEntityCache($this->file);
	}

	public function rejectAsIdentificationDocument(): void {
		$document = new IdDocs();
		$document->setFileId($this->file->getId());
		$document->setSignRequestId($this->request->getId());
		$document->setFileType('IDENTIFICATION');
		$document->setRejectedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$document->setRejectedBy('approver');
		Server::get(IdDocsMapper::class)->insert($document);
	}

	/** @param \Closure(self): void $close */
	#[\PHPUnit\Framework\Attributes\DataProvider('closedRequests')]
	public function testARequestThatCanNoLongerBeSignedIsNeverPublished(\Closure $close): void {
		$session = $this->completingSession();
		$close($this);

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A closed request must never be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame('failed', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertNull($this->sessions->inspectForOperator((string)$session['id'])['artifact']);
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedRequest()->getStatusEnum());
		self::assertNull($this->storedFile()->getSignedNodeId());
		self::assertSame(['contract.pdf'], $this->names());
	}

	public function testAStaleNativeSigningReservationIsClearedWhenPublishing(): void {
		$session = $this->completingSession();
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_file')
			->set('metadata', $qb->createNamedParameter(json_encode(['id_doc_approval_previous_status' => FileStatus::ABLE_TO_SIGN->value])))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->file->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		Server::get(FileMapper::class)->invalidateEntityCache($this->file);

		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertArrayNotHasKey('id_doc_approval_previous_status', $this->storedFile()->getMetadata() ?? []);
	}

	public function testARequestSignedElsewhereClosesThePublicationAndRemovesItsFile(): void {
		$session = $this->completingSession();
		$transaction = $this->commitAfter(function (): void {
			$qb = $this->db->getQueryBuilder();
			$qb->update('libresign_sign_request')
				->set('status', $qb->createNamedParameter(SignRequestStatus::SIGNED->value, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($this->request->getId(), IQueryBuilder::PARAM_INT)))
				->executeStatement();
		});

		try {
			$this->publication($transaction)->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A request completed elsewhere must not be published again');
		} catch (ExternalSigningPublicationClosedException) {
		}

		$state = $this->sessions->inspectForOperator((string)$session['id']);
		self::assertSame('failed', $state['status']);
		self::assertNotNull($state['artifact']);
		self::assertTrue($state['artifactRemoved']);
		self::assertSame(['contract.pdf'], $this->names());
		self::assertNull($this->storedFile()->getSignedNodeId());
	}

	public function testARolledBackPublicationLeavesNoSignerStateBehindAndARetryActivatesTheNextSigner(): void {
		$files = Server::get(FileMapper::class);
		$signRequests = Server::get(SignRequestMapper::class);
		$this->file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$this->file = $files->update($this->file);
		$next = $this->draftSigner(2);
		$session = $this->completingSession();
		$this->publishAndRollBack($this->request, (string)$session['id']);

		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $signRequests->getById((int)$this->request->getId())->getStatusEnum());
		self::assertSame(SignRequestStatus::DRAFT, $signRequests->getById((int)$next->getId())->getStatusEnum());
		self::assertSame(SignRequestStatus::DRAFT, $signRequests->getByUuid($next->getUuid())->getStatusEnum());
		self::assertSame(FileStatus::ABLE_TO_SIGN->value, $files->getById((int)$this->file->getId())->getStatus());

		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedSignRequest((int)$next->getId())->getStatusEnum());
		self::assertSame(FileStatus::PARTIAL_SIGNED->value, $this->storedFile()->getStatus());
		self::assertSame([[(int)$next->getId()]], $this->notifications->activated);
	}

	public function testADocumentBeingSignedElsewhereKeepsThePublicationRetriable(): void {
		$session = $this->completingSession();
		$this->setFileStatus(FileStatus::SIGNING_IN_PROGRESS);

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A document being signed elsewhere must not be published');
		} catch (\DomainException $exception) {
			self::assertNotInstanceOf(ExternalSigningPublicationClosedException::class, $exception);
		}

		self::assertSame('completing', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertNull($this->sessions->publicationArtifact((string)$session['id'], $this->actor));
		self::assertSame(['contract.pdf'], $this->names());
		$this->assertNothingWasPublished();

		$this->setFileStatus(FileStatus::ABLE_TO_SIGN);
		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame(SignRequestStatus::SIGNED, $this->storedRequest()->getStatusEnum());
	}

	public function testAnIdentificationDocumentThatStartsBeingSignedAfterItWasReadKeepsThePublicationRetriable(): void {
		$document = new IdDocs();
		$document->setFileId($this->file->getId());
		$document->setSignRequestId($this->request->getId());
		$document->setFileType('IDENTIFICATION');
		Server::get(IdDocsMapper::class)->insert($document);
		$readBeforeSigningStarted = Server::get(FileMapper::class)->getById((int)$this->file->getId());
		$this->setFileStatus(FileStatus::SIGNING_IN_PROGRESS);

		try {
			Server::get(PublicationEligibility::class)->assertOpen($readBeforeSigningStarted);
			self::fail('A document being signed elsewhere must not be published');
		} catch (\DomainException $exception) {
			self::assertNotInstanceOf(ExternalSigningPublicationClosedException::class, $exception);
		}
	}

	public function testADocumentThatStartsBeingSignedElsewhereDuringCommitKeepsThePublicationRetriable(): void {
		$session = $this->completingSession();
		$transaction = $this->commitAfter(fn () => $this->setFileStatus(FileStatus::SIGNING_IN_PROGRESS));

		try {
			$this->publication($transaction)->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A document being signed elsewhere must not be published');
		} catch (\DomainException $exception) {
			self::assertNotInstanceOf(ExternalSigningPublicationClosedException::class, $exception);
		}

		self::assertSame('completing', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertNotNull($this->sessions->publicationArtifact((string)$session['id'], $this->actor));
		self::assertSame(['contract.pdf'], $this->names());

		$this->setFileStatus(FileStatus::ABLE_TO_SIGN);
		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame(SignRequestStatus::SIGNED, $this->storedRequest()->getStatusEnum());
	}

	private function connectionThatFailsToCommit(): IDBConnection {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(fn () => $this->db->getQueryBuilder());
		$connection->method('beginTransaction')->willReturnCallback(fn () => $this->db->beginTransaction());
		$connection->method('rollBack')->willReturnCallback(fn () => $this->db->rollBack());
		$connection->method('commit')->willReturnCallback(function (): never {
			$this->db->rollBack();
			throw new \RuntimeException('Commit outcome unknown');
		});
		return $connection;
	}

	/** @return array{0: string, 1: \OCA\Libresign\Service\Signing\External\PublicationArtifact} */
	private function publicationWhoseCommitOutcomeIsUnknown(): array {
		$sessionId = (string)$this->completingSession()['id'];
		try {
			$this->publication($this->committer($this->connectionThatFailsToCommit()))
				->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
			self::fail('The commit should have failed');
		} catch (\RuntimeException $exception) {
			self::assertSame('Commit outcome unknown', $exception->getMessage());
		}
		$journal = $this->sessions->publicationArtifact($sessionId, $this->actor);
		self::assertNotNull($journal);
		return [$sessionId, $journal];
	}

	public function testAnUnknownCommitOutcomeKeepsTheSignedPdfAndTheReservation(): void {
		[$sessionId, $journal] = $this->publicationWhoseCommitOutcomeIsUnknown();

		self::assertSame('completing', $this->sessions->get($sessionId, $this->actor)['status']);
		self::assertSame(['contract.pdf', $journal->name], $this->names());
		self::assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedRequest()->getStatusEnum());
		$this->assertNothingWasPublished(['contract.pdf', $journal->name]);

		$published = $this->publication()->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
		self::assertSame($journal->name, $this->folder->getFirstNodeById($published['signedNodeId'])?->getName());
	}

	public function testAnUnpublishedSignedPdfEditedBeforeTheRetryClosesThePublicationAndIsKept(): void {
		[$sessionId, $journal] = $this->publicationWhoseCommitOutcomeIsUnknown();
		$edited = $this->folder->get($journal->name);
		self::assertInstanceOf(File::class, $edited);
		$edited->putContent('edited by the owner');

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
			self::fail('An edited signed PDF must not be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame('failed', $this->sessions->get($sessionId, $this->actor)['status']);
		self::assertSame(['contract.pdf', $journal->name], $this->names());
		self::assertSame('edited by the owner', $edited->getContent());
		$this->assertNothingWasPublished(['contract.pdf', $journal->name]);
	}

	public function testASourceMovedBeforeTheRetryClosesThePublicationAndRemovesItsSignedPdf(): void {
		[$sessionId] = $this->publicationWhoseCommitOutcomeIsUnknown();
		$this->source->move($this->folder->getParent()->getPath() . '/contract.pdf');

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
			self::fail('A signed PDF recorded for another folder must not be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame('failed', $this->sessions->get($sessionId, $this->actor)['status']);
		self::assertSame([], $this->names());
		$this->assertNothingWasPublished([]);
	}

	public function testASignedPdfChangedDuringTheCommitClosesThePublicationAndIsKept(): void {
		$session = $this->completingSession();
		$transaction = $this->commitAfter(static fn (PublicationContext $context) => $context->output->putContent('edited during publication'));

		try {
			$this->publication($transaction)->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
			self::fail('A signed PDF changed during the commit must not be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		$journal = $this->sessions->publicationArtifact((string)$session['id'], $this->actor);
		self::assertNotNull($journal);
		self::assertSame('failed', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertSame(['contract.pdf', $journal->name], $this->names());
		$this->assertNothingWasPublished(['contract.pdf', $journal->name]);
	}

	public function testAStaleCachedDocumentStateDoesNotCloseThePublication(): void {
		$session = $this->completingSession();
		$this->setFileStatus(FileStatus::DELETED);
		Server::get(FileMapper::class)->getById((int)$this->file->getId());
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_file')
			->set('status', $qb->createNamedParameter(FileStatus::ABLE_TO_SIGN->value, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->file->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame(SignRequestStatus::SIGNED, $this->storedRequest()->getStatusEnum());
	}

	public function testARolledBackPublicationRemovesItsFileAndARetryPublishesTheSameBytes(): void {
		$session = $this->completingSession();
		$this->publishAndRollBack($this->request, (string)$session['id']);

		$journal = $this->sessions->publicationArtifact((string)$session['id'], $this->actor);
		self::assertNotNull($journal);
		self::assertSame('completing', $this->sessions->get((string)$session['id'], $this->actor)['status']);
		self::assertSame(['contract.pdf'], $this->names());
		$this->assertNothingWasPublished();

		$published = $this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame($journal->sha256, $published['signedHash']);
		self::assertSame($journal->name, $this->folder->getFirstNodeById($published['signedNodeId'])?->getName());
	}

	public function testACommitNeverReferencesAFileRemovedAfterItWasPrepared(): void {
		$session = $this->completingSession();
		$context = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame('removed', $this->cleanup()->discard((string)$session['id']));
		try {
			$this->committer()->commit($context);
			self::fail('A removed file must not be published');
		} catch (\RuntimeException) {
		}

		$this->assertNothingWasPublished();
		self::assertSame('completing', $this->sessions->get((string)$session['id'], $this->actor)['status']);
	}

	public function testACompletedPublicationKeepsItsFile(): void {
		$session = $this->completingSession();
		$published = $this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);

		self::assertSame('preserved', $this->cleanup()->discard((string)$session['id']));

		self::assertInstanceOf(File::class, $this->folder->getFirstNodeById($published['signedNodeId']));
	}

	private function expire(string $sessionId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute', new \DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)))
			->executeStatement();
	}

	/** @return array<string, array{string, bool}> */
	public static function orphans(): array {
		return [
			'unchanged orphan' => ['unchanged', true],
			'orphan changed by a user' => ['modified', false],
			'orphan referenced by another document' => ['referenced', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('orphans')]
	public function testTheOperatorRemovesOnlyAnUnchangedUnreferencedOrphan(string $change, bool $removed): void {
		$session = $this->completingSession();
		$context = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		$orphan = $context->output;
		if ($change === 'modified') {
			$orphan->putContent('changed by a user');
		} elseif ($change === 'referenced') {
			$other = new FileEntity();
			$other->setUuid(bin2hex(random_bytes(16)));
			$other->setName('other.pdf');
			$other->setNodeId($orphan->getId());
			$other->setUserId($this->file->getUserId());
			$other->setStatus(FileStatus::ABLE_TO_SIGN->value);
			$other->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
			Server::get(FileMapper::class)->insert($other);
		}
		$this->expire((string)$session['id']);
		$revision = $this->sessions->inspectForOperator((string)$session['id'])['revision'];
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$revision]));

		$state = $this->sessions->inspectForOperator((string)$session['id']);
		self::assertSame('failed', $state['status']);
		self::assertSame($removed, $state['artifactRemoved']);
		self::assertSame(!$removed, $this->folder->nodeExists($orphan->getName()));
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->storedRequest()->getStatusEnum());
		self::assertSame(0, $command->execute(['session' => (string)$session['id']]));
		self::assertMatchesRegularExpression('/Unpublished signed PDF\s+' . ($removed ? 'removed' : 'kept') . '\s/', $command->getDisplay());
		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--release-signer' => (string)$state['revision']]));
		self::assertNull($this->sessions->findForSignRequest($this->request->getId(), $this->actor));
	}

	public function testAnOperatorClosingThePublicationWhileItsFileIsBeingCreatedLeavesNoFileBehind(): void {
		$session = $this->completingSession();
		$sessionId = (string)$session['id'];
		$armed = true;
		$removalRefused = false;
		Server::get(IEventDispatcher::class)->addListener('\\' . \OCP\Files::class . '::preCreate',
			function (GenericEvent $event) use (&$armed, &$removalRefused, $sessionId): void {
				$node = $event->getSubject();
				if (!$armed || !$node instanceof Node || !str_contains($node->getName(), '_signed_')) {
					return;
				}
				$armed = false;
				$this->expire($sessionId);
				$this->sessions->abandonForOperator($sessionId, $this->sessions->inspectForOperator($sessionId)['revision']);
				try {
					$this->cleanup()->discard($sessionId);
				} catch (LockedException) {
					$removalRefused = true;
				}
			});

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
			self::fail('A publication closed by the operator must not complete');
		} catch (\Throwable $exception) {
			self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $exception);
		} finally {
			$armed = false;
		}

		self::assertTrue($removalRefused, 'The removal must not be recorded while the file is being created');
		$state = $this->sessions->inspectForOperator($sessionId);
		self::assertSame('failed', $state['status']);
		self::assertTrue($state['artifactRemoved']);
		self::assertSame(['contract.pdf'], $this->names());
		$this->assertNothingWasPublished();
	}

	public function testRetentionDuringTheCreationOfTheSignedPdfOfADeletedRequestLeavesNoFileBehind(): void {
		$session = $this->completingSession();
		$sessionId = (string)$session['id'];
		$armed = true;
		$keptWhileCreating = false;
		Server::get(IEventDispatcher::class)->addListener('\\' . \OCP\Files::class . '::preCreate',
			function (GenericEvent $event) use (&$armed, &$keptWhileCreating, $sessionId): void {
				$node = $event->getSubject();
				if (!$armed || !$node instanceof Node || !str_contains($node->getName(), '_signed_')) {
					return;
				}
				$armed = false;
				Server::get(SignRequestMapper::class)->delete($this->request);
				$this->expire($sessionId);
				$this->retentionJob()->run(null);
				$keptWhileCreating = $this->sessionStillStored($sessionId);
			});

		try {
			$this->publication()->publish($this->file, $this->request, $this->actor, $sessionId, $this->certificate);
			self::fail('A publication of a deleted request must not complete');
		} catch (\Throwable $exception) {
			self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $exception);
		} finally {
			$armed = false;
		}

		self::assertTrue($keptWhileCreating, 'The session must not be forgotten while its file is being created');
		self::assertSame(['contract.pdf'], $this->names());

		$this->retentionJob()->run(null);

		self::assertFalse($this->sessionStillStored($sessionId));
		self::assertSame(['contract.pdf'], $this->names());
	}

	private function sessionStillStored(string $sessionId): bool {
		try {
			$this->sessions->inspectForOperator($sessionId);
			return true;
		} catch (\OutOfBoundsException) {
			return false;
		}
	}

	private function retentionJob(): \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions {
		return new \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions(
			Server::get(\OCP\AppFramework\Utility\ITimeFactory::class),
			new \OCA\Libresign\Service\Signing\External\SessionRetention($this->sessions, $this->cleanup(), Server::get(\Psr\Log\LoggerInterface::class)),
		);
	}

	public function testTheOperatorDoesNotListThePublishedPdfOfACompletedSessionAsUnpublished(): void {
		$session = $this->completingSession();
		$this->publication()->publish($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		$journal = $this->sessions->publicationArtifact((string)$session['id'], $this->actor);
		self::assertNotNull($journal);
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id']]));

		self::assertStringNotContainsString($journal->name, $command->getDisplay());
	}

	public function testTheOperatorIsToldToRetryWhenTheOrphanCannotBeRemovedYet(): void {
		$session = $this->completingSession();
		$orphan = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate)->output;
		$this->expire((string)$session['id']);
		$revision = $this->sessions->inspectForOperator((string)$session['id'])['revision'];
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));
		$orphan->lock(\OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
		try {
			self::assertSame(1, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$revision]));
		} finally {
			$orphan->unlock(\OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
		}

		$state = $this->sessions->inspectForOperator((string)$session['id']);
		self::assertSame('failed', $state['status']);
		self::assertFalse($state['artifactRemoved']);
		self::assertStringContainsString('--abandon=' . $state['revision'], $command->getDisplay());

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$state['revision']]));
		self::assertFalse($this->folder->nodeExists($orphan->getName()));
	}

	/** @return array<string, array{bool}> */
	public static function removedRequests(): array {
		return [
			'signer removed from the request' => [false],
			'whole request deleted' => [true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('removedRequests')]
	public function testTheOperatorRemovesTheOrphanOfARequestThatNoLongerExists(bool $deleteFile): void {
		$session = $this->completingSession();
		$orphan = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate)->output;
		Server::get(SignRequestMapper::class)->delete($this->request);
		if ($deleteFile) {
			Server::get(FileMapper::class)->delete($this->file);
		}
		$this->expire((string)$session['id']);
		$revision = $this->sessions->inspectForOperator((string)$session['id'])['revision'];
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$revision]));

		$state = $this->sessions->inspectForOperator((string)$session['id']);
		self::assertSame('failed', $state['status']);
		self::assertTrue($state['artifactRemoved']);
		self::assertFalse($this->folder->nodeExists($orphan->getName()));
	}

	public function testTheOperatorRemovesTheOrphanWhenOnlyTheFileRowIsGone(): void {
		$session = $this->completingSession();
		$orphan = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate)->output;
		Server::get(FileMapper::class)->delete($this->file);
		$this->expire((string)$session['id']);
		$revision = $this->sessions->inspectForOperator((string)$session['id'])['revision'];
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$revision]));

		self::assertTrue($this->sessions->inspectForOperator((string)$session['id'])['artifactRemoved']);
		self::assertFalse($this->folder->nodeExists($orphan->getName()));
	}

	public function testRetentionRemovesTheUnpublishedSignedPdfOfADeletedRequestBeforeForgettingItsSession(): void {
		$session = $this->completingSession();
		$orphan = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate)->output;
		Server::get(SignRequestMapper::class)->delete($this->request);
		$this->expire((string)$session['id']);
		$job = new \OCA\Libresign\BackgroundJob\PurgeExternalSigningSessions(
			Server::get(\OCP\AppFramework\Utility\ITimeFactory::class),
			new \OCA\Libresign\Service\Signing\External\SessionRetention($this->sessions, $this->cleanup(), Server::get(\Psr\Log\LoggerInterface::class)),
		);

		$job->run(null);

		self::assertFalse($this->folder->nodeExists($orphan->getName()));
		self::assertSame(['contract.pdf'], $this->names());
		$this->expectException(\OutOfBoundsException::class);
		$this->sessions->inspectForOperator((string)$session['id']);
	}

	public function testRetentionClosesTheSessionBeforeRemovingTheSignedPdfOfADeletedRequest(): void {
		$session = $this->completingSession();
		$sessionId = (string)$session['id'];
		$orphan = $this->preparer()->prepare($this->file, $this->request, $this->actor, $sessionId, $this->certificate)->output;
		Server::get(SignRequestMapper::class)->delete($this->request);
		$this->expire($sessionId);
		$statusWhenTheFileWasRemoved = null;
		Server::get(IEventDispatcher::class)->addListener('\\' . \OCP\Files::class . '::preDelete',
			function (GenericEvent $event) use (&$statusWhenTheFileWasRemoved, $sessionId, $orphan): void {
				$node = $event->getSubject();
				if ($statusWhenTheFileWasRemoved === null && $node instanceof Node && $node->getName() === $orphan->getName()) {
					$statusWhenTheFileWasRemoved = $this->sessions->inspectForOperator($sessionId)['status'];
				}
			});

		$this->retentionJob()->run(null);

		self::assertSame('failed', $statusWhenTheFileWasRemoved);
		self::assertFalse($this->folder->nodeExists($orphan->getName()));
	}

	public function testAMissingOwnerCountsAsARemovedSignedPdfAndIsLogged(): void {
		$session = $this->completingSession();
		$context = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		$failed = $this->sessions->failPublication((string)$session['id'], $this->actor, $context->sessionRevision);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('owner'), $this->callback(fn (array $context): bool => $context['session'] === (string)$session['id']));

		self::assertSame('absent', $this->cleanupWithoutOwners($logger)->discard((string)$session['id']));

		self::assertTrue($this->sessions->inspectForOperator((string)$session['id'])['artifactRemoved']);
		$this->sessions->releaseForOperator((string)$session['id'], (int)$failed['revision']);
		self::assertNull($this->sessions->findForSignRequest($this->request->getId(), $this->actor));
	}

	public function testTheOperatorAbandonsAPublicationWhoseOwnerIsMissing(): void {
		$session = $this->completingSession();
		$this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		$this->expire((string)$session['id']);
		$inspected = $this->sessions->inspectForOperator((string)$session['id']);
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanupWithoutOwners(Server::get(LoggerInterface::class))));

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$inspected['revision']]));

		$current = $this->sessions->inspectForOperator((string)$session['id']);
		self::assertSame('failed', $current['status']);
		self::assertTrue($current['artifactRemoved']);
	}

	private function cleanupWithoutOwners(LoggerInterface $logger): PublicationArtifactCleanup {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn(null);
		return new PublicationArtifactCleanup($this->sessions, Server::get(FileMapper::class),
			Server::get(IRootFolder::class), $users, Server::get(PublicationLock::class),
			Server::get(FileOwnerSession::class), Server::get(SignedFileWriter::class), $logger);
	}

	public function testTheOperatorCanRetryTheRemovalOfAFailedPublication(): void {
		$session = $this->completingSession();
		$context = $this->preparer()->prepare($this->file, $this->request, $this->actor, (string)$session['id'], $this->certificate);
		$failed = $this->sessions->failPublication((string)$session['id'], $this->actor, $context->sessionRevision);
		$command = new CommandTester(new ReconcileExternal($this->sessions, $this->cleanup()));

		self::assertSame(0, $command->execute(['session' => (string)$session['id'], '--abandon' => (string)$failed['revision']]));

		self::assertTrue($this->sessions->inspectForOperator((string)$session['id'])['artifactRemoved']);
		self::assertSame(['contract.pdf'], $this->names());
	}
}
