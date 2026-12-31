<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OC\AppConfig;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

trait SignRequestFixtures {
	use FreshLibresignServices;

	private ?string $requestOwnerId = null;
	/** @var array<string, array{configvalue: string, type: int, lazy: int}|null> */
	private array $replacedConfiguration = [];
	/** @var list<int> */
	private array $earlierNotificationIds = [];

	#[Before]
	protected function rememberEarlierNotifications(): void {
		$this->earlierNotificationIds = $this->notificationIds();
	}

	#[After]
	protected function discardNotificationsOfThisTest(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_diff($this->notificationIds(), $this->earlierNotificationIds) as $notificationId) {
			Server::get(IJobList::class)->remove(DeliverNotification::class, ['id' => $notificationId]);
			foreach (['libresign_notification_attempt' => 'delivery_id', 'libresign_notification_delivery' => 'id'] as $table => $column) {
				$delete = $db->getQueryBuilder();
				$delete->delete($table)
					->where($delete->expr()->eq($column, $delete->createNamedParameter($notificationId, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
		}
	}

	/** @return list<int> */
	private function notificationIds(): array {
		$select = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $select->select('id')->from('libresign_notification_delivery')->executeQuery();
		$notificationIds = array_map(intval(...), $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $notificationIds;
	}

	private function enableExternalSigningIdentification(): void {
		$this->configureForEveryService('identify_methods', [
			['name' => 'email', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'emailToken' => ['enabled' => true],
				'clickToSign' => ['enabled' => true],
			]],
			['name' => 'account', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'clickToSign' => ['enabled' => true],
				'password' => ['enabled' => true],
			]],
		]);
		$this->configureForEveryService('experimental_features', true);
		$this->forgetServicesResolvedByOtherTests();
	}

	private function configureForEveryService(string $key, array|bool|string $value): void {
		if (!array_key_exists($key, $this->replacedConfiguration)) {
			$this->replacedConfiguration[$key] = $this->storedConfiguration($key);
		}
		$this->deleteStoredConfiguration($key);
		$installedConfiguration = Server::get(AppConfig::class);
		$installedConfiguration->clearCache();
		foreach ([$installedConfiguration, $this->getMockAppConfig()] as $configuration) {
			if (is_array($value)) {
				$configuration->setValueArray(Application::APP_ID, $key, $value);
			} elseif (is_string($value)) {
				$configuration->setValueString(Application::APP_ID, $key, $value);
			} else {
				$configuration->setValueBool(Application::APP_ID, $key, $value);
			}
		}
	}

	private function restoreReplacedConfiguration(): void {
		foreach ($this->replacedConfiguration as $key => $row) {
			$this->deleteStoredConfiguration($key);
			if ($row !== null) {
				$insert = Server::get(IDBConnection::class)->getQueryBuilder();
				$insert->insert('appconfig')
					->values([
						'appid' => $insert->createNamedParameter(Application::APP_ID),
						'configkey' => $insert->createNamedParameter($key),
						'configvalue' => $insert->createNamedParameter($row['configvalue']),
						'type' => $insert->createNamedParameter($row['type'], IQueryBuilder::PARAM_INT),
						'lazy' => $insert->createNamedParameter($row['lazy'], IQueryBuilder::PARAM_INT),
					])
					->executeStatement();
			}
		}
		$this->replacedConfiguration = [];
		Server::get(AppConfig::class)->clearCache();
	}

	/** @return array{configvalue: string, type: int, lazy: int}|null */
	private function storedConfiguration(string $key): ?array {
		$select = Server::get(IDBConnection::class)->getQueryBuilder();
		$select->select('configvalue', 'type', 'lazy')
			->from('appconfig')
			->where($select->expr()->eq('appid', $select->createNamedParameter(Application::APP_ID)))
			->andWhere($select->expr()->eq('configkey', $select->createNamedParameter($key)));
		$result = $select->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if (!is_array($row)) {
			return null;
		}
		return ['configvalue' => (string)$row['configvalue'], 'type' => (int)$row['type'], 'lazy' => (int)$row['lazy']];
	}

	private function deleteStoredConfiguration(string $key): void {
		$delete = Server::get(IDBConnection::class)->getQueryBuilder();
		$delete->delete('appconfig')
			->where($delete->expr()->eq('appid', $delete->createNamedParameter(Application::APP_ID)))
			->andWhere($delete->expr()->eq('configkey', $delete->createNamedParameter($key)))
			->executeStatement();
	}

	private function account(string $userId): IUser {
		return $this->createAccount($userId, 'password');
	}

	private function accountWithEmail(string $userId, string $email): IUser {
		$account = $this->account($userId);
		$account->setSystemEMailAddress($email);
		return $account;
	}

	private function accountSignRequest(string $identifier, bool $identified = true): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'account', 'value' => $identifier, 'mandatory' => 1], 'account ' . $identifier);
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		self::assertCount(1, $entities);
		$entities[0]->setIdentifiedAtDate($identified ? new \DateTime() : null);
		$identifyMethods->update($entities[0]);
		return $signRequest;
	}

	private function emailSignRequest(string $email, ?string $signingCode, bool $identified = true): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'email', 'value' => $email, 'mandatory' => 1], 'email ' . $email);
		if ($signingCode !== null) {
			$identifyMethods = Server::get(IdentifyMethodMapper::class);
			$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
			self::assertCount(1, $entities);
			$entities[0]->setCode(Server::get(IHasher::class)->hash($signingCode));
			if ($identified) {
				$entities[0]->setIdentifiedAtDate(new \DateTime());
			}
			$identifyMethods->update($entities[0]);
		}
		return $signRequest;
	}

	/** @param array{method: string, value: string, mandatory: int} $identifyMethod */
	private function emailAndAccountSignRequest(string $email, string $signingCode, string $userId): SignRequest {
		$signRequest = $this->emailSignRequest($email, $signingCode);
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		$identifyMethods->deleteBySignRequestId($signRequest->getId());
		foreach (['email' => [$email, Server::get(IHasher::class)->hash($signingCode)], 'account' => [$userId, null]] as $key => [$value, $code]) {
			$factor = new IdentifyMethod();
			$factor->setSignRequestId($signRequest->getId());
			$factor->setIdentifierKey($key);
			$factor->setIdentifierValue($value);
			$factor->setMandatory(1);
			$factor->setCode($code);
			$factor->setIdentifiedAtDate(new \DateTime());
			$identifyMethods->insert($factor);
		}
		return $signRequest;
	}

	private function signRequestFor(array $identifyMethod, string $name): SignRequest {
		$this->requestOwnerId ??= 'external-signing-owner-' . bin2hex(random_bytes(4));
		$owner = $this->account($this->requestOwnerId);
		$folders = Server::get(FolderService::class);
		$previousFolderUser = $folders->getUserId();
		$folders->setUserId($owner->getUID());
		try {
			$file = $this->requestSignFile([
				'file' => ['base64' => base64_encode((string)file_get_contents(__DIR__ . '/../../../../fixtures/pdfs/small_valid.pdf'))],
				'name' => 'external signing ' . $name,
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => [['displayName' => 'Synthetic signer', 'identifyMethods' => [$identifyMethod]]],
				'userManager' => $owner,
			]);
		} finally {
			$folders->setUserId($previousFolderUser);
		}
		self::assertInstanceOf(File::class, $file);
		$signRequestMapper = Server::get(SignRequestMapper::class);
		$signRequests = $signRequestMapper->getByFileId($file->getId());
		self::assertCount(1, $signRequests);
		$signRequest = $signRequests[0];
		$signRequest->setMetadata([...($signRequest->getMetadata() ?? []), RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::SIGNER_CHOICE->value]);
		$signRequestMapper->update($signRequest);
		return $signRequest;
	}
}
