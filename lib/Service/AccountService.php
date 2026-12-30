<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use InvalidArgumentException;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\FileTypeMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Db\UserElement;
use OCA\Libresign\Db\UserElementMapper;
use OCA\Libresign\Enum\CRLReason;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\InvalidPasswordException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Helper\FileUploadHelper;
use OCA\Libresign\Helper\ValidateHelper;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\IdentifyMethod\Email;
use OCA\Libresign\Service\Policy\PolicyAuthorizationService;
use OCA\Libresign\Service\Policy\RequestSignAuthorizationService;
use OCA\Settings\Mailer\NewUserMailHelper;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use Sabre\DAV\UUIDUtil;
use Throwable;

class AccountService {
	public function __construct(
		private IL10N $l10n,
		private SignRequestMapper $signRequestMapper,
		private IUserManager $userManager,
		private IAccountManager $accountManager,
		private IRootFolder $root,
		private IMimeTypeDetector $mimeTypeDetector,
		private FileMapper $fileMapper,
		private FileTypeMapper $fileTypeMapper,
		private SignFileService $signFileService,
		private RequestSignatureService $requestSignatureService,
		private CertificateEngineFactory $certificateEngineFactory,
		private IAppConfig $appConfig,
		private IUserConfig $userConfig,
		private IMountProviderCollection $mountProviderCollection,
		private NewUserMailHelper $newUserMail,
		private IdentifyMethodService $identifyMethodService,
		private IdentifyMethodMapper $identifyMethodMapper,
		private ValidateHelper $validateHelper,
		private IURLGenerator $urlGenerator,
		private Pkcs12Handler $pkcs12Handler,
		private IGroupManager $groupManager,
		private PolicyAuthorizationService $policyAuthorizationService,
		private IdDocsPolicyService $idDocsPolicyService,
		private IdDocsService $idDocsService,
		private SignerElementsService $signerElementsService,
		private UserElementMapper $userElementMapper,
		private FolderService $folderService,
		private IClientService $clientService,
		private ITimeFactory $timeFactory,
		private FileUploadHelper $uploadHelper,
		private CrlService $crlService,
		private RequestSignAuthorizationService $requestSignAuthorizationService,
	) {
	}

	public function validateCreateToSign(array $data): void {
		$signRequest = $this->getSignRequestToCreateAccount($data['uuid']);
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		if (!array_key_exists('identify', $data['user'])) {
			// TRANSLATORS Account setup error when the identification method linked to the signature request is invalid for account creation.
			throw new LibresignException($this->l10n->t('Invalid identification method'), 1);
		}
		foreach ($data['user']['identify'] as $method => $value) {
			if (!array_key_exists($method, $identifyMethods)) {
				// TRANSLATORS Account setup error when the identification method linked to the signature request is invalid for account creation.
				throw new LibresignException($this->l10n->t('Invalid identification method'), 1);
			}
			foreach ($identifyMethods[$method] as $identifyMethod) {
				$identifyMethod->setCodeSentByUser($data['code'] ?? '');
				$identifyMethod->validateToCreateAccount($value);
			}
		}
		if (empty($data['password'])) {
			// TRANSLATORS Account setup error when creating a guest account to sign and the Nextcloud password is missing.
			throw new LibresignException($this->l10n->t('Password is mandatory'), 1);
		}
		$file = $this->getFileByUuid($data['uuid']);
		if (empty($file['fileToSign'])) {
			// TRANSLATORS Account setup error when the document linked to the signature-request UUID cannot be found.
			throw new LibresignException($this->l10n->t('File not found'));
		}
	}

	/**
	 * Send to the email of the signer the code that allows to create the account
	 *
	 * @throws LibresignException
	 */
	public function requestCodeToCreateAccount(string $uuid): void {
		$signRequest = $this->getSignRequestToCreateAccount($uuid);
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		foreach ($identifyMethods[IdentifyMethodService::IDENTIFY_EMAIL] ?? [] as $identifyMethod) {
			if ($identifyMethod instanceof Email) {
				$identifyMethod->requestCodeToCreateAccount();
				return;
			}
		}
		// TRANSLATORS Account setup error when the identification method linked to the signature request is invalid for account creation.
		throw new LibresignException($this->l10n->t('Invalid identification method'), 1);
	}

	private function getSignRequestToCreateAccount(string $uuid): SignRequest {
		if (!UUIDUtil::validateUUID($uuid)) {
			// TRANSLATORS Account setup error when the signature-request UUID used to create a guest account is invalid.
			throw new LibresignException($this->l10n->t('Invalid UUID'), 1);
		}
		try {
			return $this->getSignRequestByUuid($uuid);
		} catch (\Throwable) {
			// TRANSLATORS Account setup error when the signature-request UUID used to create a guest account cannot be found.
			throw new LibresignException($this->l10n->t('UUID not found'), 1);
		}
	}

	public function getFileByUuid(string $uuid): array {
		$signRequest = $this->getSignRequestByUuid($uuid);
		$fileData = $this->fileMapper->getById($signRequest->getFileId());
		$nodeId = $fileData->getNodeId();
		$fileToSign = $this->root->getUserFolder($fileData->getUserId())->getFirstNodeById($nodeId);

		return [
			'fileData' => $fileData,
			'fileToSign' => $fileToSign instanceof File ? $fileToSign : null,
		];
	}

	public function validateCertificateData(array $data): void {
		if (array_key_exists('email', $data['user']) && empty($data['user']['email'])) {
			// TRANSLATORS Account setup error when the user must have an email address in their Nextcloud profile before continuing.
			throw new LibresignException($this->l10n->t('You must have an email. You can define the email in your profile.'), 1);
		}
		if (!empty($data['user']['email']) && !filter_var($data['user']['email'], FILTER_VALIDATE_EMAIL)) {
			// TRANSLATORS Account setup error when the email provided to create or update a signing account is invalid.
			throw new LibresignException($this->l10n->t('Invalid email'), 1);
		}
		if (empty($data['signPassword'])) {
			// TRANSLATORS Account setup error when the dedicated password used to unlock the signing certificate is missing.
			throw new LibresignException($this->l10n->t('Password to sign is mandatory'), 1);
		}
	}

	/**
	 * Get signRequest by Uuid
	 */
	public function getSignRequestByUuid(string $uuid): SignRequest {
		return $this->signRequestMapper->getByUuid($uuid);
	}

	public function createToSign(string $uuid, string $email, string $password, ?string $signPassword): void {
		$signRequest = $this->getSignRequestByUuid($uuid);

		$newUser = $this->userManager->createUser($email, $password);
		$newUser->setDisplayName($signRequest->getDisplayName());
		$newUser->setSystemEMailAddress($email);

		$this->updateIdentifyMethodToAccount($signRequest->getId(), $email, $newUser->getUID());

		if ($this->appConfig->getValueString('core', 'newUser.sendEmail', 'yes') === 'yes') {
			try {
				$emailTemplate = $this->newUserMail->generateTemplate($newUser, false);
				$this->newUserMail->sendMail($newUser, $emailTemplate);
			} catch (\Exception) {
				throw new LibresignException('Unable to send the invitation', 1);
			}
		}

		if ($signPassword) {
			$certificate = $this->pkcs12Handler->generateCertificate(
				[
					'host' => $newUser->getPrimaryEMailAddress(),
					'uid' => 'account:' . $newUser->getUID(),
					'name' => $newUser->getDisplayName()
				],
				$signPassword,
				$newUser->getDisplayName()
			);
			$this->pkcs12Handler->savePfx($newUser->getPrimaryEMailAddress(), $certificate);
		}
	}

	public function getCertificateEngineName(): string {
		return $this->certificateEngineFactory->getEngine()->getName();
	}

	public function isSetupOk(): bool {
		return $this->certificateEngineFactory->getEngine()->isSetupOk();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getConfig(?IUser $user = null): array {
		$info['identificationDocumentsFlow'] = $this->idDocsPolicyService->isIdentificationDocumentsEnabled($user);
		$info['hasSignatureFile'] = $this->hasSignatureFile($user);
		$info['phoneNumber'] = $this->getPhoneNumber($user);
		$info['isApprover'] = $this->validateHelper->userCanApproveValidationDocuments($user, false);
		$info['id_docs_filters'] = $this->getUserConfigIdDocsFilters($user);
		$info['id_docs_sort'] = $this->getUserConfigIdDocsSort($user);
		$info['crl_filters'] = $this->getUserConfigCrlFilters($user);
		$info['crl_sort'] = $this->getUserConfigCrlSort($user);
		$info['files_list_grid_view'] = $this->getUserConfigByKey('files_list_grid_view', $user) === '1';
		$info['files_list_signer_identify_tab'] = $this->getUserConfigByKey('files_list_signer_identify_tab', $user);
		$info['files_list_sorting_mode'] = $this->getUserConfigByKey('files_list_sorting_mode', $user) ?: 'name';
		$info['files_list_sorting_direction'] = $this->getUserConfigByKey('files_list_sorting_direction', $user) ?: 'asc';
		$info['policy_workbench_catalog_compact_view'] = $this->getUserConfigByKey('policy_workbench_catalog_compact_view', $user) === '1';
		$info['policy_workbench_catalog_collapsed'] = $this->getUserConfigByKey('policy_workbench_catalog_collapsed', $user) === '1';
		$info['policy_workbench_category_collapsed_state'] = $this->getUserConfigJsonByKey('policy_workbench_category_collapsed_state', $user);
		$info['can_manage_group_policies'] = $this->policyAuthorizationService->canUserManageGroupPolicies($user);
		$info['manageable_policy_group_ids'] = $this->policyAuthorizationService->getManageablePolicyGroupIds($user);

		return array_filter($info, static fn (mixed $value): bool => $value !== null && $value !== '');
	}

	public function getConfigFilters(?IUser $user = null): array {
		$info['files_list_filter_modified'] = $this->getUserConfigByKey('files_list_filter_modified', $user);
		$info['files_list_filter_status'] = $this->getUserConfigByKey('files_list_filter_status', $user);

		return $info;
	}

	public function getConfigSorting(?IUser $user = null): array {
		$info['files_list_sorting_mode'] = $this->getUserConfigByKey('files_list_sorting_mode', $user) ?: 'name';
		$info['files_list_sorting_direction'] = $this->getUserConfigByKey('files_list_sorting_direction', $user) ?: 'asc';

		return $info;
	}

	private function updateIdentifyMethodToAccount(int $signRequestId, string $email, string $uid): void {
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signRequestId);
		foreach ($identifyMethods as $name => $methods) {
			if ($name === IdentifyMethodService::IDENTIFY_EMAIL) {
				foreach ($methods as $identifyMethod) {
					$entity = $identifyMethod->getEntity();
					if ($entity->getIdentifierValue() === $email) {
						$entity->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
						$entity->setIdentifierValue($uid);
						$entity->setCode(null);
						$this->identifyMethodMapper->update($entity);
					}
				}
			}
		}
	}

	private function getPhoneNumber(?IUser $user): string {
		if (!$user) {
			return '';
		}
		$userAccount = $this->accountManager->getAccount($user);
		return $userAccount->getProperty(IAccountManager::PROPERTY_PHONE)->getValue();
	}

	public function hasSignatureFile(?IUser $user = null): bool {
		if (!$user) {
			return false;
		}
		try {
			$this->pkcs12Handler->getPfxOfCurrentSigner($user->getUID());
			return true;
		} catch (LibresignException) {
			return false;
		}
	}

	private function getUserConfigByKey(string $key, ?IUser $user = null): string {
		if (!$user) {
			return '';
		}
		return $this->userConfig->getValueString($user->getUID(), Application::APP_ID, $key);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function getUserConfigJsonByKey(string $key, ?IUser $user = null): ?array {
		if (!$user) {
			return null;
		}

		$value = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, $key, '');
		if (empty($value)) {
			return null;
		}

		$decoded = json_decode($value, true);
		return is_array($decoded) ? $decoded : null;
	}

	private function getUserConfigIdDocsFilters(?IUser $user = null): array {
		if (!$user) {
			return [];
		}

		$value = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'id_docs_filters', '');
		if (empty($value)) {
			return [];
		}

		$decoded = json_decode($value, true);
		return is_array($decoded) ? $decoded : [];
	}

	private function getUserConfigCrlFilters(?IUser $user = null): array {
		if (!$user || !$this->groupManager->isAdmin($user->getUID())) {
			return [];
		}

		$value = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'crl_filters', '');
		if (empty($value)) {
			return [];
		}

		$decoded = json_decode($value, true);
		return is_array($decoded) ? $decoded : [];
	}

	private function getUserConfigCrlSort(?IUser $user): array {
		if (!$user || !$this->groupManager->isAdmin($user->getUID())) {
			return ['sortBy' => 'revoked_at', 'sortOrder' => 'DESC'];
		}

		$value = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'crl_sort', '');
		if (empty($value)) {
			return ['sortBy' => 'revoked_at', 'sortOrder' => 'DESC'];
		}

		$decoded = json_decode($value, true);
		return is_array($decoded) ? $decoded : ['sortBy' => 'revoked_at', 'sortOrder' => 'DESC'];
	}

	private function getUserConfigIdDocsSort(?IUser $user): array {
		if (!$user || !$this->validateHelper->userCanApproveValidationDocuments($user, false)) {
			return ['sortBy' => null, 'sortOrder' => null];
		}

		$value = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, 'id_docs_sort', '');
		if (empty($value)) {
			return ['sortBy' => null, 'sortOrder' => null];
		}

		$decoded = json_decode($value, true);
		return is_array($decoded) ? $decoded : ['sortBy' => null, 'sortOrder' => null];
	}

	/**
	 * @psalm-suppress MixedReturnStatement
	 * @throws Throwable
	 */
	public function getPdfByUuid(string $uuid): File {
		$fileData = $this->fileMapper->getByUuid($uuid);

		if (in_array($fileData->getStatus(), [FileStatus::PARTIAL_SIGNED->value, FileStatus::SIGNED->value])) {
			$nodeId = $fileData->getSignedNodeId();
		} else {
			$nodeId = $fileData->getNodeId();
		}
		if ($nodeId === null) {
			throw new DoesNotExistException('Not found');
		}

		$userId = $this->fileMapper->getStorageUserIdByUuid($uuid);
		$this->folderService->setUserId($userId);
		try {
			return $this->folderService->getFileByNodeId($nodeId);
		} catch (NotFoundException) {
			throw new DoesNotExistException('Not found');
		}
	}

	public function getFileByNodeId(int $nodeId): File {
		try {
			return $this->folderService->getFileByNodeId($nodeId);
		} catch (NotFoundException) {
			throw new DoesNotExistException('Not found');
		}
	}

	public function canRequestSign(?IUser $user = null): bool {
		return $this->requestSignAuthorizationService->canRequestSign($user);
	}

	public function getSettings(?IUser $user = null): array {
		$return['canRequestSign'] = $this->canRequestSign($user);
		$return['hasSignatureFile'] = $this->hasSignatureFile($user);
		$return['phoneNumber'] = $this->getPhoneNumber($user);
		return $return;
	}

	public function addFilesToAccount(array $files, IUser $user): void {
		$this->idDocsService->addIdDocs($files, $user);
	}

	public function deleteFileFromAccount(int $nodeId, IUser $user): void {
		$this->idDocsService->deleteIdDoc($nodeId, $user);
	}

	public function saveVisibleElements(array $elements, string $sessionId, ?IUser $user): void {
		foreach ($elements as $element) {
			$this->saveVisibleElement($element, $sessionId, $user);
		}
	}

	public function saveVisibleElement(array $data, string $sessionId, ?IUser $user): void {
		if (isset($data['elementId'])) {
			$this->updateFileOfVisibleElement($data);
			$this->updateDataOfVisibleElement($data);
		} elseif ($user instanceof IUser) {
			$file = $this->saveFileOfVisibleElementUsingUser($data, $user);
			$this->insertVisibleElement($data, $user, $file);
		} else {
			$file = $this->saveFileOfVisibleElementUsingSession($data, $sessionId);
		}
	}

	private function updateFileOfVisibleElement(array $data): void {
		if (!isset($data['file'])) {
			return;
		}
		$userElement = $this->userElementMapper->findOne(['id' => $data['elementId']]);
		$file = $this->folderService->getFileByNodeId($userElement->getNodeId());
		$file->putContent($this->getFileRaw($data));
	}

	private function updateDataOfVisibleElement(array $data): void {
		if (!isset($data['starred'])) {
			return;
		}
		$userElement = $this->userElementMapper->findOne(['id' => $data['elementId']]);
		$userElement->setStarred($data['starred'] ? 1 : 0);
		$this->userElementMapper->update($userElement);
	}

	private function saveFileOfVisibleElementUsingUser(array $data, IUser $user): File {
		$rootSignatureFolder = $this->folderService->getFolder();
		$folderName = $this->folderService->getFolderName($data, $user);
		$folderToFile = $rootSignatureFolder->newFolder($folderName);
		return $folderToFile->newFile(UUIDUtil::getUUID() . '.png', $this->getFileRaw($data));
	}

	private function saveFileOfVisibleElementUsingSession(array $data, string $sessionId): File {
		if (!empty($data['nodeId'])) {
			return $this->updateFileOfVisibleElementUsingSession($data, $sessionId);
		}
		return $this->createFileOfVisibleElementUsingSession($data, $sessionId);
	}

	private function updateFileOfVisibleElementUsingSession(array $data, string $sessionId): File {
		$fileList = $this->signerElementsService->getElementsFromSession();
		$element = array_filter($fileList, fn (File $element) => $element->getId() === $data['nodeId']);
		$element = current($element);
		if (!$element instanceof File) {
			// TRANSLATORS Error when loading a LibreSign file for the account flow and the file cannot be found.
			throw new \Exception($this->l10n->t('File not found'));
		}
		$element->putContent($this->getFileRaw($data));
		return $element;
	}

	private function createFileOfVisibleElementUsingSession(array $data, string $sessionId): File {
		$rootSignatureFolder = $this->folderService->getFolder();
		$folderName = $sessionId;
		$folderToFile = $rootSignatureFolder->newFolder($folderName);
		$filename = implode(
			'_',
			[
				$data['type'],
				$this->timeFactory->getDateTime()->getTimestamp(),
			]
		) . '.png';
		return $folderToFile->newFile($filename, $this->getFileRaw($data));
	}

	private function insertVisibleElement(array $data, IUser $user, File $file): void {
		$userElement = new UserElement();
		$userElement->setType($data['type']);
		$userElement->setNodeId($file->getId());
		$userElement->setUserId($user->getUID());
		$userElement->setStarred(isset($data['starred']) && $data['starred'] ? 1 : 0);
		$userElement->setCreatedAt($this->timeFactory->getDateTime());
		$this->userElementMapper->insert($userElement);
	}

	private function getFileRaw(array $data): string {
		if (!empty($data['file']['url'])) {
			if (!filter_var($data['file']['url'], FILTER_VALIDATE_URL)) {
				// TRANSLATORS Error when a visible signature element is provided via URL and the URL is invalid.
				throw new \Exception($this->l10n->t('Invalid URL file'));
			}
			$response = $this->clientService->newClient()->get($data['file']['url']);
			$content = (string)$response->getBody();
			if (empty($content)) {
				// TRANSLATORS Error when uploading a visible signature element file that is empty.
				throw new \Exception($this->l10n->t('Empty file'));
			}
			$this->validateHelper->validateContent($content, ValidateHelper::TYPE_VISIBLE_ELEMENT_USER);
			return $content;
		}
		$this->validateHelper->validateBase64($data['file']['base64'], ValidateHelper::TYPE_VISIBLE_ELEMENT_USER);
		$withMime = explode(',', (string)$data['file']['base64']);
		if (count($withMime) === 2) {
			$content = base64_decode($withMime[1]);
		} else {
			$content = base64_decode((string)$data['file']['base64']);
		}
		if (!$content) {
			return '';
		}
		return $content;
	}

	public function deleteSignatureElement(?IUser $user, string $sessionId, int $nodeId): void {
		if ($user instanceof IUser) {
			$element = $this->userElementMapper->findOne([
				'node_id' => $nodeId,
				'user_id' => $user->getUID(),
			]);
			$this->userElementMapper->delete($element);
			try {
				$file = $this->folderService->getFileByNodeId($element->getNodeId());
				$file->delete();
			} catch (\Throwable) {
			}
			return;
		}

		$this->deleteSignatureElementFromSession($sessionId, $nodeId);
	}

	private function deleteSignatureElementFromSession(string $sessionId, int $nodeId): void {
		$rootSignatureFolder = $this->folderService->getFolder();
		try {
			/** @var \OCP\Files\Folder $sessionFolder */
			$sessionFolder = $rootSignatureFolder->get($sessionId);
		} catch (NotFoundException) {
			// TRANSLATORS Error when a visible signature element linked to the user account cannot be found.
			throw new DoesNotExistException($this->l10n->t('Element not found'));
		}

		$element = $sessionFolder->getFirstNodeById($nodeId);
		if (!$element instanceof File) {
			// TRANSLATORS Error when a visible signature element linked to the user account cannot be found.
			throw new DoesNotExistException($this->l10n->t('Element not found'));
		}
		$element->delete();

		// Clean up empty session folder
		if (count($sessionFolder->getDirectoryListing()) === 0) {
			$sessionFolder->delete();
		}
	}

	/**
	 * @throws LibresignException at savePfx
	 * @throws InvalidArgumentException
	 */
	public function uploadPfx(array $file, IUser $user): void {
		try {
			$this->uploadHelper->validateUploadedFile($file);
		} catch (InvalidArgumentException) {
			// TRANSLATORS Error when the uploaded certificate file is not valid
			throw new InvalidArgumentException($this->l10n->t('Invalid file provided. Need to be a .pfx file.'));
		}

		if ($file['size'] > 10 * 1024) {
			// TRANSLATORS Error when the certificate file is bigger than normal
			throw new InvalidArgumentException($this->l10n->t('File is too big'));
		}
		$content = file_get_contents($file['tmp_name']);
		$mimetype = $this->mimeTypeDetector->detectString($content);
		if ($mimetype !== 'application/octet-stream') {
			// TRANSLATORS Error when the mimetype of uploaded file is not valid
			throw new InvalidArgumentException($this->l10n->t('Invalid file provided. Need to be a .pfx file.'));
		}
		$extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
		if ($extension !== 'pfx') {
			// TRANSLATORS Error when the certificate file is not a pfx file
			throw new InvalidArgumentException($this->l10n->t('Invalid file provided. Need to be a .pfx file.'));
		}
		unlink($file['tmp_name']);
		$this->pkcs12Handler->savePfx($user->getUID(), $content);
	}

	public function deletePfx(IUser $user): void {
		$uid = $user->getUID();

		$this->crlService->revokeUserCertificates(
			$uid,
			CRLReason::CESSATION_OF_OPERATION,
			'Certificate deleted by account owner.',
			$uid,
		);

		$this->pkcs12Handler->deletePfx($uid);
	}

	/**
	 * @throws LibresignException when have not a certificate file
	 */
	public function updatePfxPassword(IUser $user, string $current, string $new): void {
		try {
			$pfx = $this->pkcs12Handler->updatePassword($user->getUID(), $current, $new);
		} catch (InvalidPasswordException) {
			// TRANSLATORS Authentication error shown when the account credentials used to access LibreSign are invalid.
			throw new LibresignException($this->l10n->t('Invalid user or password'));
		}
	}

	/**
	 * @throws LibresignException when have not a certificate file
	 */
	public function readPfxData(IUser $user, string $password): array {
		try {
			return $this->pkcs12Handler
				->setCertificate($this->pkcs12Handler->getPfxOfCurrentSigner($user->getUID()))
				->setPassword($password)
				->readCertificate();
		} catch (InvalidPasswordException) {
			// TRANSLATORS Authentication error shown when the account credentials used to access LibreSign are invalid.
			throw new LibresignException($this->l10n->t('Invalid user or password'));
		}
	}
}
