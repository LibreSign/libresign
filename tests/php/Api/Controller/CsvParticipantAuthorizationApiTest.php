<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use GuzzleHttp\Psr7\Request;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Tests\Api\ApiRequester;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Sabre\DAV\UUIDUtil;

/** @group DB */
final class CsvParticipantAuthorizationApiTest extends TestCase {
	public static function actors(): array {
		$cases = [];
		foreach (['preview', 'import'] as $action) {
			foreach (['owner', 'participant', 'unrelated', 'anonymous', 'manager-disabled', 'owner-no-csrf'] as $actor) {
				$cases[$action . '-' . $actor] = [$action, $actor];
			}
		}
		foreach (['invalid-record-type', 'out-of-range-record', 'duplicate-selection', 'malformed-csv', 'state-changed', 'duplicate-identity'] as $invalid) {
			$cases['import-owner-' . $invalid] = ['import', 'owner-' . $invalid];
		}
		return $cases;
	}

	#[DataProvider('actors')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testOnlyCurrentOwnerMayPreviewOrImport(string $action, string $actor): void {
		$owner = $this->createAccount('csv_api_owner', 'synthetic-password', 'admin');
		$participant = $this->createAccount('csv_api_participant', 'synthetic-password', 'admin');
		$this->createAccount('csv_api_unrelated', 'synthetic-password', 'admin');
		$this->createAccount('csv_api_disabled', 'synthetic-password', 'csv_no_manager');
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('Synthetic draft');
		$file->setStatus(0);
		$file->setUserId($owner->getUID());
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		$file = Server::get(FileMapper::class)->insert($file);
		$request = new SignRequest();
		$request->setFileId($file->getId());
		$request->setUuid(UUIDUtil::getUUID());
		$request->setCreatedAt(new \DateTime());
		$request->setDisplayName('Existing participant');
		$request = Server::get(SignRequestMapper::class)->insert($request);
		$identity = new IdentifyMethod();
		$identity->setSignRequestId($request->getId());
		$identity->setIdentifierKey('account');
		$identity->setIdentifierValue($participant->getUID());
		Server::get(IdentifyMethodMapper::class)->insert($identity);
		$headers = ['Host' => 'localhost', 'Accept' => 'application/json', 'Content-Type' => 'application/json', 'OCS-APIRequest' => 'true'];
		$uid = match ($actor) {
			'owner', 'owner-no-csrf' => $owner->getUID(),
			'participant' => $participant->getUID(),
			'unrelated' => 'csv_api_unrelated',
			'manager-disabled' => 'csv_api_disabled',
			default => null,
		};
		if (str_starts_with($actor, 'owner-') && $actor !== 'owner-no-csrf') {
			$uid = $owner->getUID();
		}
		if ($uid !== null) {
			$headers['Authorization'] = 'Basic ' . base64_encode($uid . ':synthetic-password');
		}
		if ($actor === 'owner-no-csrf') {
			unset($headers['OCS-APIRequest']);
		}
		$db = Server::get(\OCP\IDBConnection::class);
		$countDeliveries = static function () use ($db): int {
			$qb = $db->getQueryBuilder();
			return (int)$qb->select($qb->func()->count('*'))->from('libresign_notification_delivery')->executeQuery()->fetchOne();
		};
		$beforeDeliveries = $countDeliveries();
		$beforeDetail = Server::get(\OCA\Libresign\Service\File\FileListService::class)->formatFileWithChildren($file, [], $owner);
		$this->assertStringNotContainsString('imported@example.test', json_encode($beforeDetail));
		$payload = ['csv' => "email,name\nimported@example.test,Imported\n", 'records' => [1]];
		if ($actor === 'owner-invalid-record-type') {
			$payload['records'] = ['1'];
		} elseif ($actor === 'owner-out-of-range-record') {
			$payload['records'] = [2];
		} elseif ($actor === 'owner-duplicate-selection') {
			$payload['records'] = [1, 1];
		} elseif ($actor === 'owner-malformed-csv') {
			$payload['csv'] = "email,name\na@example.test,\"unterminated";
		} elseif ($actor === 'owner-state-changed') {
			$preview = Server::get(\OCA\Libresign\Service\RequestSignatureWorkflowService::class)->previewCsvParticipants($owner, $file->getUuid(), $payload['csv']);
			$this->assertSame([], $preview['rows'][0]['errors']);
			$qb = $db->getQueryBuilder();
			$qb->update('libresign_file')->set('status', $qb->createNamedParameter(1))->where($qb->expr()->eq('id', $qb->createNamedParameter($file->getId())))->executeStatement();
		} elseif ($actor === 'owner-duplicate-identity') {
			$email = new IdentifyMethod();
			$email->setSignRequestId($request->getId());
			$email->setIdentifierKey('email');
			$email->setIdentifierValue('imported@example.test');
			Server::get(IdentifyMethodMapper::class)->insert($email);
		}
		$http = new Request('POST', 'https://localhost/ocs/v2.php/ocsapp/apps/libresign/api/v1/request-signature/' . $file->getUuid() . '/csv/' . $action, $headers, json_encode($payload));
		$method = new \ReflectionMethod(ApiRequester::class, 'handleRequest');
		$response = $method->invoke(new ApiRequester(), $http);
		$body = json_decode((string)$response->getBody(), true);
		$rows = Server::get(SignRequestMapper::class)->getByFileIdForUpdate($file->getId());
		if ($actor === 'owner') {
			$this->assertSame(200, $response->getStatusCode(), json_encode($body));
			$this->assertCount($action === 'import' ? 2 : 1, $rows);
			if ($action === 'preview') {
				$this->assertSame([], $body['ocs']['data']['rows'][0]['errors']);
			} else {
				$this->assertStringContainsString('imported@example.test', json_encode($body));
				$this->assertSame($file->getId(), $body['ocs']['data']['id']);
				$this->assertCount(2, $body['ocs']['data']['signers']);
				$this->assertSame(array_map(static fn (SignRequest $row): int => $row->getId(), $rows), array_column($body['ocs']['data']['signers'], 'signRequestId'));
			}
		} else {
			$this->assertSame($actor === 'anonymous' ? 401 : ($actor === 'owner-no-csrf' ? 412 : 422), $response->getStatusCode(), json_encode($body));
			if (in_array($actor, ['participant', 'unrelated'], true)) {
				$this->assertStringContainsString('You do not have permission for this action.', json_encode($body));
			} elseif ($actor === 'manager-disabled') {
				$this->assertStringContainsString('You are not allowed to create signature requests', json_encode($body));
			}
			$this->assertCount(1, $rows);
			$this->assertSame($request->getId(), $rows[0]->getId());
		}
		$this->assertSame($beforeDeliveries, $countDeliveries(), 'No preview, import or denied request may register invitations');
	}
}
