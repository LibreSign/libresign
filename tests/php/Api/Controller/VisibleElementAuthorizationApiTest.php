<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use ByJG\ApiTools\Base\Schema;
use OCA\Libresign\Db\File;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * @internal
 */
#[Group('DB')]
final class VisibleElementAuthorizationApiTest extends ApiTestCase {
	public static function unauthorizedRequests(): array {
		return [
			'different owner, PATCH' => ['other-owner-patch'],
			'same owner, different document, PATCH' => ['other-document-patch'],
			'signer from different document, POST' => ['other-document-signer'],
			'different owner, DELETE' => ['other-owner-delete'],
			'same owner, different document, DELETE' => ['other-document-delete'],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('unauthorizedRequests')]
	public function testUnauthorizedRequestCannotChangePersistedElements(string $scenario): void {
		$owner = $this->createAccount('element_owner_a', 'password');
		$owner->setEMailAddress('element-a@test.coop');
		$otherOwner = $this->createAccount('element_owner_b', 'password');
		$otherOwner->setEMailAddress('element-b@test.coop');

		$createFile = fn ($user, string $email, string $name): File => $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => $name,
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'email',
					'mandatory' => 0,
					'value' => $email,
				]],
			]],
			'userManager' => $user,
		]);

		$firstFile = $createFile($owner, 'element-a@test.coop', 'document A');
		$secondFile = $createFile($otherOwner, 'element-b@test.coop', 'document B');
		$thirdFile = $createFile($owner, 'element-a@test.coop', 'document C');
		$firstSignerId = $this->getSignersFromFileId($firstFile->getId())[0]->getId();
		$secondSignerId = $this->getSignersFromFileId($secondFile->getId())[0]->getId();
		$thirdSignerId = $this->getSignersFromFileId($thirdFile->getId())[0]->getId();
		$coordinates = ['page' => 1, 'llx' => 10, 'lly' => 10, 'urx' => 110, 'ury' => 60];

		$element = \OCP\Server::get(FileElementService::class)->saveVisibleElement([
			'uuid' => $firstFile->getUuid(),
			'fileId' => $firstFile->getId(),
			'signRequestId' => $firstSignerId,
			'type' => 'signature',
			'coordinates' => $coordinates,
			'metadata' => [],
		]);
		$elementId = $element->getId();
		$this->assertGreaterThan(0, $elementId);

		$readRows = static function (): array {
			$db = \OCP\Server::get(IDBConnection::class);
			$qb = $db->getQueryBuilder();
			$qb->select('id', 'file_id', 'sign_request_id', 'type', 'page', 'llx', 'lly', 'urx', 'ury')
				->from('libresign_file_element')
				->orderBy('id', \SortDirection::Ascending);
			$result = $qb->executeQuery();
			try {
				return $result->fetchAllAssociative();
			} finally {
				$result->closeCursor();
			}
		};
		$before = $readRows();
		$this->assertCount(1, $before);
		$this->assertSame($firstFile->getId(), (int)$before[0]['file_id']);

		$targetFile = $secondFile;
		$targetSignerId = $secondSignerId;
		$user = 'element_owner_b';
		$method = 'PATCH';
		$body = [
			'fileId' => $targetFile->getId(),
			'signRequestId' => $targetSignerId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'llx' => 20, 'lly' => 20, 'urx' => 120, 'ury' => 70],
		];

		switch ($scenario) {
			case 'other-document-patch':
				$user = 'element_owner_a';
				$targetFile = $thirdFile;
				$targetSignerId = $thirdSignerId;
				break;
			case 'other-document-signer':
				$user = 'element_owner_a';
				$targetFile = $firstFile;
				$targetSignerId = $secondSignerId;
				$method = 'POST';
				break;
			case 'other-owner-delete':
				$method = 'DELETE';
				break;
			case 'other-document-delete':
				$user = 'element_owner_a';
				$targetFile = $thirdFile;
				$targetSignerId = $thirdSignerId;
				$method = 'DELETE';
				break;
		}

		$path = '/api/v1/file-element/' . $targetFile->getUuid();
		if ($method !== 'POST') {
			$path .= '/' . $elementId;
		}
		$this->request
			->withPath($path)
			->withMethod($method)
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode($user . ':password'),
				'Content-Type' => 'application/json',
			])
			->expectStatus(404);
		if ($method !== 'DELETE') {
			$body['fileId'] = $targetFile->getId();
			$body['signRequestId'] = $targetSignerId;
			$this->request->withRequestBody($body);
		}
		$this->assertRequest();
		$this->assertSame($before, $readRows(), 'Denied operations must not modify persisted records');
	}

	/** @return array<string, array{bool}> */
	public static function envelopeFieldDeletionCases(): array {
		return [
			'own envelope direct child' => [true],
			'unrelated envelope of same owner' => [false],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('envelopeFieldDeletionCases')]
	public function testDeleteFieldViaEnvelopeUuidChecksDirectChild(bool $sameEnvelope): void {
		$owner = $this->createAccount('envelope-element-owner', 'password');
		$owner->setEMailAddress('owner@example.invalid');

		$childFile = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'Child document',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'email',
					'mandatory' => 0,
					'value' => 'owner@example.invalid',
				]],
			]],
			'userManager' => $owner,
		]);

		$envelopes = \OCP\Server::get(EnvelopeService::class);
		$ownEnvelope = $envelopes->createEnvelope('Owner envelope', $owner->getUID(), 1);
		$envelopes->addFileToEnvelope($ownEnvelope->getId(), $childFile);
		$targetEnvelope = $sameEnvelope
			? $ownEnvelope
			: $envelopes->createEnvelope('Another envelope', $owner->getUID(), 1);
		$fileMapper = \OCP\Server::get(\OCA\Libresign\Db\FileMapper::class);
		$storedChild = $fileMapper->getById($childFile->getId());
		$storedTarget = $fileMapper->getByUuid($targetEnvelope->getUuid());
		$this->assertSame($ownEnvelope->getId(), $storedChild->getParentFileId());
		$this->assertSame($targetEnvelope->getId(), $storedTarget->getId());
		$this->assertTrue($storedTarget->isEnvelope());
		if (!$sameEnvelope) {
			$this->assertNotSame($ownEnvelope->getId(), $targetEnvelope->getId());
			$this->assertNotSame($ownEnvelope->getUuid(), $targetEnvelope->getUuid());
			$this->assertNotSame($storedChild->getParentFileId(), $storedTarget->getId());
		}

		$signRequestId = $this->getSignersFromFileId($childFile->getId())[0]->getId();
		$element = \OCP\Server::get(FileElementService::class)->saveVisibleElement([
			'uuid' => $childFile->getUuid(),
			'fileId' => $childFile->getId(),
			'signRequestId' => $signRequestId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'llx' => 10, 'lly' => 10, 'urx' => 110, 'ury' => 60],
			'metadata' => [],
		]);
		$elementId = $element->getId();
		$db = \OCP\Server::get(IDBConnection::class);
		$rowExists = static function () use ($db, $elementId): bool {
			$qb = $db->getQueryBuilder();
			$qb->select('id')
				->from('libresign_file_element')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($elementId)));
			$result = $qb->executeQuery();
			try {
				return (bool)$result->fetchAssociative();
			} finally {
				$result->closeCursor();
			}
		};
		$this->assertTrue($rowExists());

		$this->request
			->withPath('/api/v1/file-element/' . $targetEnvelope->getUuid() . '/' . $elementId)
			->withMethod('DELETE')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('envelope-element-owner:password'),
			])
			->expectStatus($sameEnvelope ? 200 : 404);

		$this->assertRequest();
		$this->assertSame(!$sameEnvelope, $rowExists(), 'Only the owning envelope may delete its direct child field');
	}

	/** @return array<string, array{string, int}> */
	public static function elementsOfRequestUpdate(): array {
		return [
			'element of the own document' => ['own', 200],
			'element of another person' => ['elementId', 422],
			'document of another person, by ID' => ['fileId', 422],
			'document of another person, by UUID' => ['uuid', 422],
			'signer of another person' => ['signRequestId', 422],
			'unknown element' => ['unknown', 422],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('elementsOfRequestUpdate')]
	public function testRequestUpdateOnlyChangesElementsOfTheOwnDocument(string $scenario, int $expectedStatus): void {
		$this->getMockAppConfig()->setValueString('libresign', 'groups_request_sign', '{"allowGroups":["admin","testGroup"],"denyGroups":[]}');
		$own = $this->createDocumentWithElement('own-owner');
		$other = $this->createDocumentWithElement('other-owner');

		$element = [
			'elementId' => $own['elementId'],
			'fileId' => $own['file']->getId(),
			'signRequestId' => $own['signRequestId'],
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'llx' => 20, 'lly' => 20, 'urx' => 120, 'ury' => 70],
		];
		$element = match ($scenario) {
			'elementId' => ['elementId' => $other['elementId']] + $element,
			'fileId' => ['elementId' => 0, 'fileId' => $other['file']->getId()] + $element,
			'uuid' => ['elementId' => 0, 'uuid' => $other['file']->getUuid()] + $element,
			'signRequestId' => ['elementId' => 0, 'signRequestId' => $other['signRequestId']] + $element,
			'unknown' => ['elementId' => 999999] + $element,
			default => $element,
		};

		if ($scenario === 'uuid') {
			// The API accepts this property, but the contract does not list it.
			$data = $this->removeBasePath(json_decode(file_get_contents('openapi-full.json'), true));
			$data['servers'][] = ['url' => '/ocs/v2.php/ocsapp/apps/libresign'];
			$data['components']['schemas']['VisibleElement']['additionalProperties'] = true;
			$this->setSchema(Schema::getInstance($data));
		}

		$before = $this->readElements();
		$this->request
			->withPath('/api/v1/request-signature')
			->withMethod('PATCH')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('own-owner:password'),
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'uuid' => $own['file']->getUuid(),
				'visibleElements' => [$element],
			])
			->expectStatus($expectedStatus);
		$this->assertRequest();

		$after = $this->readElements();
		if ($expectedStatus === 200) {
			$this->assertSame(20, (int)$after[$own['elementId']]['llx']);
			$before[$own['elementId']] = $after[$own['elementId']];
		}
		$this->assertSame($before, $after, 'Only the element of the own document may change');
	}

	/** @return array{file: File, signRequestId: int, elementId: int} */
	private function createDocumentWithElement(string $ownerId): array {
		$owner = $this->createAccount($ownerId, 'password', 'testGroup');
		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'document of ' . $ownerId,
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'email',
					'mandatory' => 0,
					'value' => $ownerId . '@test.coop',
				]],
			]],
			'userManager' => $owner,
		]);
		$signRequestId = $this->getSignersFromFileId($file->getId())[0]->getId();
		$element = \OCP\Server::get(FileElementService::class)->saveVisibleElement([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequestId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'llx' => 10, 'lly' => 10, 'urx' => 110, 'ury' => 60],
		]);
		return ['file' => $file, 'signRequestId' => $signRequestId, 'elementId' => $element->getId()];
	}

	/** @return array<int, array<string, mixed>> the elements indexed by ID */
	private function readElements(): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('id', 'file_id', 'sign_request_id', 'type', 'page', 'llx', 'lly', 'urx', 'ury')
			->from('libresign_file_element')
			->orderBy('id', \SortDirection::Ascending);
		$result = $qb->executeQuery();
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return array_column($rows, null, 'id');
	}
}
