<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionThrottle;
use OCA\Libresign\Service\IdentifyMethodService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
final class IdDocSubmissionThrottleTest extends TestCase {
	private IDBConnection $db;
	private FileMapper $files;
	private SignRequestMapper $requests;
	private IdentifyMethodMapper $identifyMethods;
	private IdDocsMapper $documents;
	private NotificationDeliveryMapper $deliveries;
	private int $sequence = 0;
	/** @var list<File> */
	private array $createdFiles = [];
	/** @var list<SignRequest> */
	private array $createdRequests = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->files = Server::get(FileMapper::class);
		$this->requests = Server::get(SignRequestMapper::class);
		$this->identifyMethods = Server::get(IdentifyMethodMapper::class);
		$this->documents = Server::get(IdDocsMapper::class);
		$this->deliveries = Server::get(NotificationDeliveryMapper::class);
		$this->db->beginTransaction();
	}

	protected function tearDown(): void {
		try {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
		} finally {
			foreach ($this->createdFiles as $file) {
				$this->files->invalidateCachedEntity($file);
			}
			foreach ($this->createdRequests as $request) {
				$this->requests->invalidateCachedEntity($request);
			}
			$this->createdFiles = [];
			$this->createdRequests = [];
			parent::tearDown();
		}
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function signerContexts(): array {
		return [
			'account signer' => [true],
			'external signer' => [false],
		];
	}

	/**
	 * @return array<string, array{bool, string}>
	 */
	public static function reviewNotificationCases(): array {
		return [
			'account signer after rejection notice' => [true, 'id_doc_rejected'],
			'account signer after approval notice' => [true, IdDocEvent::Approved->value],
			'external signer after rejection notice' => [false, 'id_doc_rejected'],
			'external signer after approval notice' => [false, IdDocEvent::Approved->value],
		];
	}

	/**
	 * @return array<string, array{NotificationDeliveryState}>
	 */
	public static function nonAcceptedStates(): array {
		return [
			'pending' => [NotificationDeliveryState::PENDING],
			'temporary failure' => [NotificationDeliveryState::TEMPORARY_FAILURE],
			'sending' => [NotificationDeliveryState::SENDING],
			'canceled' => [NotificationDeliveryState::CANCELED],
			'failed' => [NotificationDeliveryState::FAILED],
			'permanent failure' => [NotificationDeliveryState::PERMANENT_FAILURE],
			'unknown' => [NotificationDeliveryState::UNKNOWN],
		];
	}

	#[DataProvider('signerContexts')]
	public function testCA03SuppressesUnreviewedReplacementsWithinOneHourAndExpiresAtOneHour(bool $accountSigner): void {
		$uploader = $accountSigner ? 'maria-throttle' : null;
		[$firstRequest, $firstFile, $firstDoc] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$firstFile->getId(),
			$firstRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		// Deleting the unreviewed document removes libresign_id_docs and libresign_file,
		// while retaining sign_request, identify_method and notification_delivery.
		$this->documents->deleteIfUnrejected($firstDoc);
		$this->files->delete($firstFile);

		[$replacementOneRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $firstRequest,
		);

		// Non-UTC local clock (-03:00): 07:15:00-03:00 == 10:15:00 UTC (15m after 10:00:00 UTC).
		$this->assertTrue($this->throttleAt('2026-11-11 07:15:00', 'America/Sao_Paulo')
			->shouldSuppress($replacementOneRequest, $uploader));

		// Multiple replacements inside the 1-hour window stay suppressed up to 3599s.
		[$replacementTwoRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $firstRequest,
		);
		$this->assertTrue($this->throttleAt('2026-11-11 10:59:59', 'UTC')
			->shouldSuppress($replacementTwoRequest, $uploader));

		// Once 3600s have elapsed, the suppression window has expired.
		$this->assertFalse($this->throttleAt('2026-11-11 11:00:00', 'UTC')
			->shouldSuppress($replacementTwoRequest, $uploader));
	}

	#[DataProvider('reviewNotificationCases')]
	public function testCA04AllowsNotificationAfterReviewNotificationEvenWhenDocumentWasDeleted(
		bool $accountSigner,
		string $reviewEventType,
	): void {
		$uploader = $accountSigner ? 'maria-review-notice' : null;
		[$firstRequest, $firstFile, $firstDoc] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$firstFile->getId(),
			$firstRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);
		$this->recordDelivery(
			$reviewEventType,
			NotificationDeliveryState::PENDING,
			$firstFile->getId(),
			$firstRequest->getId(),
			'owner-user',
			'2026-11-11 10:10:00',
		);

		if ($reviewEventType === IdDocEvent::Approved->value) {
			$this->documents->deleteIfUnrejected($firstDoc);
			$this->files->delete($firstFile);
		}

		[$nextRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $firstRequest,
		);

		$this->assertFalse($this->throttleAt('2026-11-11 10:12:00', 'UTC')
			->shouldSuppress($nextRequest, $uploader));
	}

	#[DataProvider('signerContexts')]
	public function testCA04AllowsNotificationAfterRejectionInIdDocsWithoutNotificationDelivery(bool $accountSigner): void {
		$uploader = $accountSigner ? 'maria-reject-db' : null;
		[$firstRequest, $firstFile, $firstDoc] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$firstFile->getId(),
			$firstRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		$this->assertTrue($this->documents->rejectIfPending(
			$firstDoc,
			'reviewer-uid',
			'Unreadable document',
			new \DateTime('2026-11-11 10:10:00', new \DateTimeZone('UTC')),
		));

		[$nextRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $firstRequest,
		);

		$this->assertFalse($this->throttleAt('2026-11-11 10:12:00', 'UTC')
			->shouldSuppress($nextRequest, $uploader));
	}

	#[DataProvider('signerContexts')]
	public function testCA04AllowsNotificationAfterApprovalInIdDocsWithoutNotificationDelivery(bool $accountSigner): void {
		$uploader = $accountSigner ? 'maria-approve-db' : null;
		[$firstRequest, $firstFile] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$firstFile->getId(),
			$firstRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		$this->markDocumentApproved($firstFile, '2026-11-11 10:10:00');

		[$nextRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $firstRequest,
		);

		$this->assertFalse($this->throttleAt('2026-11-11 10:12:00', 'UTC')
			->shouldSuppress($nextRequest, $uploader));
	}

	#[DataProvider('signerContexts')]
	public function testCA04PriorRejectionBeforeLatestAcceptedSubmissionDoesNotUnlockUnreviewedReplacement(bool $accountSigner): void {
		$uploader = $accountSigner ? 'maria-old-rejection' : null;

		// Doc 1 submitted at 10:00 and rejected at 10:05.
		[$docOneRequest, $docOneFile, $docOne] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docOneFile->getId(),
			$docOneRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);
		$this->assertTrue($this->documents->rejectIfPending(
			$docOne,
			'reviewer-uid',
			'Expired ID',
			new \DateTime('2026-11-11 10:05:00', new \DateTimeZone('UTC')),
		));
		$this->recordDelivery(
			'id_doc_rejected',
			NotificationDeliveryState::ACCEPTED,
			$docOneFile->getId(),
			$docOneRequest->getId(),
			'owner-user',
			'2026-11-11 10:05:00',
		);

		// Doc 2 submitted and accepted at 10:06.
		[$docTwoRequest, $docTwoFile, $docTwo] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docOneRequest,
		);
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docTwoFile->getId(),
			$docTwoRequest->getId(),
			'owner-user',
			'2026-11-11 10:06:00',
		);

		// At 10:07 Doc 2 (unreviewed) is removed and Doc 3 is uploaded: must be suppressed!
		$this->documents->deleteIfUnrejected($docTwo);
		$this->files->delete($docTwoFile);
		[$docThreeRequest] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docOneRequest,
		);

		$this->assertTrue($this->throttleAt('2026-11-11 10:07:00', 'UTC')
			->shouldSuppress($docThreeRequest, $uploader));
	}

	#[DataProvider('signerContexts')]
	public function testCA04SameSecondPriorDocumentReviewDoesNotUnlockSubsequentUnreviewedReplacement(bool $accountSigner): void {
		$uploader = $accountSigner ? 'maria-same-second' : null;

		// Doc 1 submitted, rejected (with delivery + DB record) at 10:00:00, and Doc 0 approved at 10:00:00.
		[$docZeroRequest, $docZeroFile] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->markDocumentApproved($docZeroFile, '2026-11-11 10:00:00');
		$this->recordDelivery(
			IdDocEvent::Approved->value,
			NotificationDeliveryState::ACCEPTED,
			$docZeroFile->getId(),
			$docZeroRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		[$docOneRequest, $docOneFile, $docOne] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docZeroRequest,
		);
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docOneFile->getId(),
			$docOneRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);
		$this->assertTrue($this->documents->rejectIfPending(
			$docOne,
			'reviewer-uid',
			'Blurry scan',
			new \DateTime('2026-11-11 10:00:00', new \DateTimeZone('UTC')),
		));
		$this->recordDelivery(
			'id_doc_rejected',
			NotificationDeliveryState::ACCEPTED,
			$docOneFile->getId(),
			$docOneRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		// Replacement Doc 2 is uploaded and accepted in the EXACT SAME SECOND (10:00:00).
		[$docTwoRequest, $docTwoFile, $docTwo] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docZeroRequest,
		);
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docTwoFile->getId(),
			$docTwoRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		// Unreviewed Doc 2 is replaced by Doc 3 at 10:05:00: prior reviews from 10:00:00 must NOT unlock Doc 3.
		$this->documents->deleteIfUnrejected($docTwo);
		$this->files->delete($docTwoFile);
		[$docThreeRequest, $docThreeFile, $docThree] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docZeroRequest,
		);
		$this->assertTrue($this->throttleAt('2026-11-11 10:05:00', 'UTC')
			->shouldSuppress($docThreeRequest, $uploader));

		// However, if Doc 3 itself (file_id >= lastFileId) is rejected in the same second of its own delivery,
		// or an earlier batch sibling is rejected in a later second, suppression resets normally.
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docThreeFile->getId(),
			$docThreeRequest->getId(),
			'owner-user',
			'2026-11-11 10:06:00',
		);
		$this->assertTrue($this->documents->rejectIfPending(
			$docThree,
			'reviewer-uid',
			'Still blurry',
			new \DateTime('2026-11-11 10:06:00', new \DateTimeZone('UTC')),
		));
		[$earlierSiblingRequest, , $earlierSiblingDoc] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docZeroRequest,
		);
		[$docFourRequest, $docFourFile] = $this->createUploadedIdDoc(
			$uploader,
			'owner-user',
			$accountSigner ? null : $docZeroRequest,
		);
		$this->assertFalse($this->throttleAt('2026-11-11 10:06:00', 'UTC')
			->shouldSuppress($docFourRequest, $uploader));

		// And an earlier sibling (file_id < lastFileId) rejected in a later second still unlocks normally.
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docFourFile->getId(),
			$docFourRequest->getId(),
			'owner-user',
			'2026-11-11 10:07:00',
		);
		$this->assertTrue($this->documents->rejectIfPending(
			$earlierSiblingDoc,
			'reviewer-uid',
			'Expired sibling',
			new \DateTime('2026-11-11 10:07:01', new \DateTimeZone('UTC')),
		));
		$this->assertFalse($this->throttleAt('2026-11-11 10:07:02', 'UTC')
			->shouldSuppress($earlierSiblingRequest, $uploader));
	}

	public function testCA04DoesNotTreatRejectedDocumentWithSignedTimestampAsApproved(): void {
		$uploader = 'maria-rejected-not-approved';
		[$docOneRequest, $docOneFile, $docOne] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->assertTrue($this->documents->rejectIfPending(
			$docOne,
			'reviewer-uid',
			'Expired ID',
			new \DateTime('2026-11-11 10:00:00', new \DateTimeZone('UTC')),
		));
		// Even if an anomalous file/request row bears SIGNED after 10:05, a rejected doc is never an approval.
		$this->markDocumentApproved($docOneFile, '2026-11-11 10:06:00');

		[$docTwoRequest, $docTwoFile, $docTwo] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$docTwoFile->getId(),
			$docTwoRequest->getId(),
			'owner-user',
			'2026-11-11 10:05:00',
		);
		$this->documents->deleteIfUnrejected($docTwo);
		$this->files->delete($docTwoFile);

		[$docThreeRequest] = $this->createUploadedIdDoc($uploader, 'owner-user');
		$this->assertTrue($this->throttleAt('2026-11-11 10:07:00', 'UTC')
			->shouldSuppress($docThreeRequest, $uploader));
	}

	public function testCA05IsolatesSuppressionAcrossSignRequestsAccountsAndSharedFileOwner(): void {
		// External guest uploads on Request A whose main PDF belongs to 'alice'.
		[$guestRequestA, $guestFileA] = $this->createUploadedIdDoc(null, 'alice');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$guestFileA->getId(),
			$guestRequestA->getId(),
			'alice',
			'2026-11-11 10:00:00',
		);

		[$guestRequestB] = $this->createUploadedIdDoc(null, 'alice');
		[$aliceAccountRequest, $aliceAccountFile] = $this->createUploadedIdDoc('alice', 'alice');
		[$bobAccountRequest] = $this->createUploadedIdDoc('bob', 'bob');

		$throttle = $this->throttleAt('2026-11-11 10:10:00', 'UTC');
		$this->assertTrue($throttle->shouldSuppress($guestRequestA, null));
		$this->assertFalse($throttle->shouldSuppress($guestRequestB, null));
		// Guest delivery stored with owner_id='alice' must NOT suppress alice's own account upload.
		$this->assertFalse($throttle->shouldSuppress($aliceAccountRequest, 'alice'));

		// Once alice's own account upload is delivered, only alice's account context is suppressed.
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			NotificationDeliveryState::ACCEPTED,
			$aliceAccountFile->getId(),
			$aliceAccountRequest->getId(),
			'alice',
			'2026-11-11 10:10:00',
		);
		[$aliceSecondAccountRequest] = $this->createUploadedIdDoc('alice', 'alice');
		$laterThrottle = $this->throttleAt('2026-11-11 10:15:00', 'UTC');
		$this->assertTrue($laterThrottle->shouldSuppress($aliceSecondAccountRequest, 'alice'));
		$this->assertFalse($laterThrottle->shouldSuppress($bobAccountRequest, 'bob'));
		$this->assertFalse($laterThrottle->shouldSuppress($guestRequestB, null));
	}

	#[DataProvider('nonAcceptedStates')]
	public function testCA06DoesNotSuppressWhenPriorSubmissionsWereNeverAccepted(NotificationDeliveryState $state): void {
		[$accountRequest, $accountFile] = $this->createUploadedIdDoc('maria-pending', 'maria-pending');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			$state,
			$accountFile->getId(),
			$accountRequest->getId(),
			'maria-pending',
			'2026-11-11 10:00:00',
		);

		[$externalRequest, $externalFile] = $this->createUploadedIdDoc(null, 'owner-user');
		$this->recordDelivery(
			IdDocEvent::Submitted->value,
			$state,
			$externalFile->getId(),
			$externalRequest->getId(),
			'owner-user',
			'2026-11-11 10:00:00',
		);

		$throttle = $this->throttleAt('2026-11-11 10:05:00', 'UTC');
		$this->assertFalse($throttle->shouldSuppress($accountRequest, 'maria-pending'));
		$this->assertFalse($throttle->shouldSuppress($externalRequest, null));
	}

	private function throttleAt(string $time, string $timezone): IdDocSubmissionThrottle {
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getDateTime')->willReturn(new \DateTime($time, new \DateTimeZone($timezone)));
		return new IdDocSubmissionThrottle($this->db, $clock);
	}

	/**
	 * @return array{SignRequest, File, IdDocs}
	 */
	private function createUploadedIdDoc(
		?string $uploaderUid,
		string $fileOwnerUid,
		?SignRequest $existingExternalRequest = null,
	): array {
		$idDocFile = $this->insertFile($fileOwnerUid);
		if ($uploaderUid !== null) {
			$request = $this->insertSignRequest($idDocFile->getId());
			$method = new IdentifyMethod();
			$method->setSignRequestId($request->getId());
			$method->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
			$method->setIdentifierValue($uploaderUid);
			$method->setRequirement(IdentifyMethodRequirement::REQUIRED->value);
			$this->identifyMethods->insert($method);
		} elseif ($existingExternalRequest instanceof SignRequest) {
			$request = $existingExternalRequest;
		} else {
			$contractFile = $this->insertFile($fileOwnerUid);
			$request = $this->insertSignRequest($contractFile->getId());
			$method = new IdentifyMethod();
			$method->setSignRequestId($request->getId());
			$method->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
			$method->setIdentifierValue('guest@example.invalid');
			$method->setRequirement(IdentifyMethodRequirement::REQUIRED->value);
			$this->identifyMethods->insert($method);
		}

		$document = $this->documents->save(
			$idDocFile->getId(),
			$request->getId(),
			$uploaderUid,
			'IDENTIFICATION_' . (++$this->sequence),
		);
		return [$request, $idDocFile, $document];
	}

	private function insertFile(string $ownerUid): File {
		$seq = ++$this->sequence;
		$file = new File();
		$file->setNodeId(980000 + $seq);
		$file->setUserId($ownerUid);
		$file->setUuid(sprintf('a0000000-0000-4000-8000-%012d', $seq));
		$file->setCreatedAt(new \DateTime('2026-11-11 10:00:00', new \DateTimeZone('UTC')));
		$file->setName('id-doc-' . $seq . '.pdf');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$created = $this->files->insert($file);
		$this->createdFiles[] = $created;
		return $created;
	}

	private function insertSignRequest(int $fileId): SignRequest {
		$seq = ++$this->sequence;
		$request = new SignRequest();
		$request->setFileId($fileId);
		$request->setDisplayName('Signer ' . $seq);
		$request->setUuid(sprintf('b0000000-0000-4000-8000-%012d', $seq));
		$request->setCreatedAt(new \DateTime('2026-11-11 10:00:00', new \DateTimeZone('UTC')));
		$created = $this->requests->insert($request);
		$this->createdRequests[] = $created;
		return $created;
	}

	private function markDocumentApproved(File $idDocFile, string $utcTimestamp): void {
		$idDocFile->setStatus(FileStatus::SIGNED->value);
		$this->files->update($idDocFile);

		$approverRequest = $this->insertSignRequest($idDocFile->getId());
		$approverRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$approverRequest->setSigned(new \DateTime($utcTimestamp, new \DateTimeZone('UTC')));
		$this->requests->update($approverRequest);
	}

	private function recordDelivery(
		string $eventType,
		NotificationDeliveryState $state,
		int $fileId,
		int $signRequestId,
		string $ownerId,
		string $utcTimestamp,
	): NotificationDelivery {
		$seq = ++$this->sequence;
		$delivery = $this->deliveries->register(
			hash('sha256', 'throttle-event-' . $seq . '-' . bin2hex(random_bytes(8))),
			hash('sha256', 'throttle-correl-' . $seq),
			$eventType,
			'mail',
			$fileId,
			$signRequestId,
			$ownerId,
			'encrypted-recipient',
		);
		$at = new \DateTime($utcTimestamp, new \DateTimeZone('UTC'));
		$qb = $this->db->getQueryBuilder();
		$qb->update('libresign_notification_delivery')
			->set('state', $qb->createNamedParameter($state->value))
			->set('created_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->set('updated_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($delivery->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return $this->deliveries->findById($delivery->getId());
	}
}
