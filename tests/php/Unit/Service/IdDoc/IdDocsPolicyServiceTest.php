<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Service\IdDoc\IdDocsPolicyService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class IdDocsPolicyServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private PolicyService&MockObject $policyService;
	private IGroupManager&MockObject $groupManager;
	private IL10N&MockObject $l10n;
	private IdDocsMapper&MockObject $idDocsMapper;
	private FileMapper&MockObject $fileMapper;
	private SignRequestMapper&MockObject $signRequestMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->l10n = $this->createConfiguredMock(IL10N::class, [
			't' => 'You are not allowed to approve user profile documents.',
		]);
		$this->idDocsMapper = $this->createMock(IdDocsMapper::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
	}

	private function getService(): IdDocsPolicyService {
		return new IdDocsPolicyService(
			$this->policyService,
			$this->groupManager,
			$this->l10n,
			$this->idDocsMapper,
			$this->fileMapper,
			$this->signRequestMapper,
		);
	}

	private function allowCurrentReviewerPolicy(): void {
		$this->policyService->method('resolveForUser')->willReturnCallback(static function (string $key): ResolvedPolicy {
			$value = $key === IdentificationDocumentsPolicy::KEY
				? ['enabled' => true, 'approvers' => ['reviewers']]
				: ['reviewers'];
			return (new ResolvedPolicy())->setEffectiveValue($value);
		});
		$this->groupManager->method('getUserGroupIds')->willReturn(['reviewers']);
	}

	#[DataProvider('provideCanApproverSignIdDocScenarios')]
	public function testCanApproverSignIdDoc(
		array $identificationDocumentsValue,
		bool $userCanApprove,
		int $fileStatus,
		bool $idDocExists,
		bool $expectedResult,
	): void {
		$user = $this->createMock(IUser::class);
		$fileId = 123;
		$idDocs = new IdDocs();
		$idDocs->setFileId($fileId);

		if ($idDocExists) {
			$this->idDocsMapper->expects($this->atLeastOnce())
				->method('getByFileId')
				->with($fileId)
				->willReturn($idDocs);
		} else {
			$this->idDocsMapper->expects($this->atLeastOnce())
				->method('getByFileId')
				->with($fileId)
				->willThrowException(new DoesNotExistException(''));
		}

		$this->policyService
			->method('resolveForUser')
			->willReturnCallback(static function (string $policyKey, IUser $resolvedUser) use ($user, $identificationDocumentsValue, $userCanApprove): ResolvedPolicy {
				self::assertSame($user, $resolvedUser);

				if ($policyKey === IdentificationDocumentsPolicy::KEY) {
					return (new ResolvedPolicy())->setEffectiveValue($identificationDocumentsValue);
				}

				if ($policyKey === ApprovalGroupsPolicy::KEY) {
					return (new ResolvedPolicy())->setEffectiveValue($userCanApprove ? ['approvers'] : ['admin']);
				}

				throw new \RuntimeException('Unexpected policy key: ' . $policyKey);
			});

		$this->groupManager
			->method('getUserGroupIds')
			->with($user)
			->willReturn($userCanApprove ? ['approvers'] : ['users']);

		$result = $this->getService()->canApproverSignIdDoc($user, $fileId, $fileStatus);

		$this->assertSame($expectedResult, $result);
	}

	public function testRejectedIdentificationDocumentCannotBeApprovedEvenWhenFileStatusIsSignable(): void {
		$user = $this->createStub(IUser::class);
		$idDoc = new IdDocs();
		$idDoc->setFileId(123);
		$idDoc->setRejectedAt(new \DateTime('2026-11-11T13:00:00+00:00'));
		$this->idDocsMapper->expects($this->once())
			->method('getByFileId')
			->with(123)
			->willReturn($idDoc);
		$this->policyService->expects($this->never())->method('resolveForUser');
		$this->groupManager->expects($this->never())->method('getUserGroupIds');
		$this->assertFalse($this->getService()->canApproverSignIdDoc(
			$user,
			123,
			FileStatus::ABLE_TO_SIGN->value,
		));
	}

	public function testIsIdentificationDocumentsEnabledPrefersDocumentSnapshot(): void {
		$user = $this->createStub(IUser::class);
		$signRequest = new SignRequest();
		$signRequest->setFileId(501);

		$file = new File();
		$file->setMetadata([
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => [
						'enabled' => true,
						'approvers' => ['legal'],
					],
					'sourceScope' => 'request',
				],
			],
		]);

		$this->fileMapper
			->expects($this->once())
			->method('getById')
			->with(501)
			->willReturn($file);

		$this->policyService
			->expects($this->never())
			->method('resolveForUser');

		$this->policyService
			->expects($this->never())
			->method('resolve');

		$this->assertTrue($this->getService()->isIdentificationDocumentsEnabled($user, $signRequest));
	}

	public function testDisabledSnapshotPreventsReviewEvenWhenCurrentPolicyEnabled(): void {
		$user = $this->createStub(IUser::class);
		$idDoc = new IdDocs();
		$idDoc->setFileId(123);
		$idDoc->setSignRequestId(77);
		$signRequest = new SignRequest();
		$signRequest->setId(77);
		$signRequest->setFileId(501);
		$file = new File();
		$file->setMetadata([
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => ['enabled' => false, 'approvers' => ['reviewers']],
				],
			],
		]);
		$this->idDocsMapper->expects($this->atLeastOnce())->method('getByFileId')->with(123)->willReturn($idDoc);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getById')->with(77)->willReturn($signRequest);
		$this->fileMapper->expects($this->atLeastOnce())->method('getById')->with(501)->willReturn($file);
		$this->policyService->expects($this->never())->method('resolveForUser');

		$this->assertFalse($this->getService()->canApproverSignIdDoc(
			$user, 123, FileStatus::ABLE_TO_SIGN->value,
		));
	}

	public function testCanApproverSignIdDocUsesSnapshotFromLinkedSignRequest(): void {
		$user = $this->createMock(IUser::class);
		$fileId = 123;
		$linkedSignRequestId = 77;
		$requestedFileId = 501;

		$idDocs = new IdDocs();
		$idDocs->setFileId($fileId);
		$idDocs->setSignRequestId($linkedSignRequestId);

		$signRequest = new SignRequest();
		$signRequest->setId($linkedSignRequestId);
		$signRequest->setFileId($requestedFileId);

		$file = new File();
		$file->setMetadata([
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => [
						'enabled' => true,
						'approvers' => ['legal'],
					],
					'sourceScope' => 'request',
				],
			],
		]);

		$this->idDocsMapper
			->expects($this->once())
			->method('getByFileId')
			->with($fileId)
			->willReturn($idDocs);

		$this->signRequestMapper
			->expects($this->once())
			->method('getById')
			->with($linkedSignRequestId)
			->willReturn($signRequest);

		$this->fileMapper
			->expects($this->once())
			->method('getById')
			->with($requestedFileId)
			->willReturn($file);

		$this->policyService
			->expects($this->once())
			->method('resolveForUser')
			->willReturnCallback(static function (string $policyKey, IUser $resolvedUser) use ($user): ResolvedPolicy {
				self::assertSame($user, $resolvedUser);
				self::assertSame(ApprovalGroupsPolicy::KEY, $policyKey);

				return (new ResolvedPolicy())->setEffectiveValue(['approvers']);
			});

		$this->groupManager
			->expects($this->once())
			->method('getUserGroupIds')
			->with($user)
			->willReturn(['approvers']);

		$this->assertTrue(
			$this->getService()->canApproverSignIdDoc($user, $fileId, FileStatus::ABLE_TO_SIGN->value)
		);
	}

	/**
	 * A link to the request whose policy must govern this identity document
	 * cannot be silently replaced by today's account policy if that link is gone.
	 */
	public function testMissingLinkedRequestCannotAuthorizeIdentityDocumentReview(): void {
		$user = $this->createStub(IUser::class);
		$idDoc = new IdDocs();
		$idDoc->setFileId(123);
		$idDoc->setSignRequestId(77);
		$this->idDocsMapper->expects($this->atLeastOnce())->method('getByFileId')->with(123)->willReturn($idDoc);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getById')->with(77)
			->willThrowException(new DoesNotExistException('The original signing request is unavailable'));
		$this->allowCurrentReviewerPolicy();

		$this->assertFalse($this->getService()->canApproverSignIdDoc($user, 123, FileStatus::ABLE_TO_SIGN->value));
	}

	public function testUnexpectedLinkedRequestLookupFailureCannotFallBackToCurrentPolicy(): void {
		$user = $this->createStub(IUser::class);
		$idDoc = new IdDocs();
		$idDoc->setFileId(123);
		$idDoc->setSignRequestId(77);
		$this->idDocsMapper->expects($this->atLeastOnce())->method('getByFileId')->with(123)->willReturn($idDoc);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getById')->with(77)
			->willThrowException(new \RuntimeException('Synthetic database lookup failure'));
		$this->allowCurrentReviewerPolicy();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Synthetic database lookup failure');
		$this->getService()->canApproverSignIdDoc($user, 123, FileStatus::ABLE_TO_SIGN->value);
	}

	public function testMissingOriginalDocumentCannotFallBackToEnabledCurrentPolicy(): void {
		$user = $this->createStub(IUser::class);
		$idDoc = new IdDocs();
		$idDoc->setFileId(123);
		$idDoc->setSignRequestId(77);
		$signRequest = new SignRequest();
		$signRequest->setId(77);
		$signRequest->setFileId(501);
		$this->idDocsMapper->expects($this->atLeastOnce())->method('getByFileId')->with(123)->willReturn($idDoc);
		$this->signRequestMapper->expects($this->atLeastOnce())->method('getById')->with(77)->willReturn($signRequest);
		$this->fileMapper->expects($this->atLeastOnce())->method('getById')->with(501)
			->willThrowException(new DoesNotExistException('Signed file was removed'));
		$this->allowCurrentReviewerPolicy();

		$this->assertFalse($this->getService()->canApproverSignIdDoc($user, 123, FileStatus::ABLE_TO_SIGN->value));
	}

	#[DataProvider('provideGetApproverGroupsScenarios')]
	public function testGetApproverGroups(
		array $identificationDocumentsValue,
		array $expectedApprovers,
	): void {
		$this->policyService->expects($this->atLeastOnce())
			->method('resolve')
			->with(IdentificationDocumentsPolicy::KEY)
			->willReturn(
				(new ResolvedPolicy())->setEffectiveValue($identificationDocumentsValue)
			);

		$result = $this->getService()->getApproverGroups();

		$this->assertSame($expectedApprovers, $result);
	}

	public static function provideCanApproverSignIdDocScenarios(): array {
		return [
			'feature disabled' => [
				'identificationDocumentsValue' => ['enabled' => false, 'approvers' => ['admin']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::ABLE_TO_SIGN->value,
				'idDocExists' => true,
				'expectedResult' => false,
			],
			'user cannot approve' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => false,
				'fileStatus' => FileStatus::ABLE_TO_SIGN->value,
				'idDocExists' => true,
				'expectedResult' => false,
			],
			'file status is draft' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::DRAFT->value,
				'idDocExists' => true,
				'expectedResult' => false,
			],
			'file status is deleted' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::DELETED->value,
				'idDocExists' => true,
				'expectedResult' => false,
			],
			'file is not an id doc' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::ABLE_TO_SIGN->value,
				'idDocExists' => false,
				'expectedResult' => false,
			],
			'all conditions met with ABLE_TO_SIGN' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::ABLE_TO_SIGN->value,
				'idDocExists' => true,
				'expectedResult' => true,
			],
			'all conditions met with PARTIAL_SIGNED' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::PARTIAL_SIGNED->value,
				'idDocExists' => true,
				'expectedResult' => true,
			],
			'file is already signed' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['approvers']],
				'userCanApprove' => true,
				'fileStatus' => FileStatus::SIGNED->value,
				'idDocExists' => true,
				'expectedResult' => false,
			],
		];
	}

	public static function provideGetApproverGroupsScenarios(): array {
		return [
			'returns custom approvers' => [
				'identificationDocumentsValue' => ['enabled' => true, 'approvers' => ['group1', 'group2']],
				'expectedApprovers' => ['group1', 'group2'],
			],
			'returns default approvers' => [
				'identificationDocumentsValue' => ['enabled' => false, 'approvers' => ['admin']],
				'expectedApprovers' => ['admin'],
			],
		];
	}
}
