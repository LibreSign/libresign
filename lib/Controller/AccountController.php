<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller;

use InvalidArgumentException;
use OC\Authentication\Login\Chain;
use OC\Authentication\Login\LoginData;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Controller\Attribute\RequestFile;
use OCA\Libresign\Enum\UserInterfaceSetting;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\AccountService;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\SignFileService;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\DataResponse;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type LibresignCertificatePfxData from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignAccountMeResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignAccountSettingsUpdateResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignActionMessageResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignConfigValueResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignUserConfigValue from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignCreateToSignResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignIdDocFile from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignMessageResponse from \OCA\Libresign\ResponseDefinitions
 * @psalm-import-type LibresignPagination from \OCA\Libresign\ResponseDefinitions
 */
class AccountController extends AEnvironmentAwareOCSController implements ISignatureUuid {
	use LibresignTrait;
	public function __construct(
		IRequest $request,
		protected IL10N $l10n,
		private IAccountManager $accountManager,
		private AccountService $accountService,
		protected SignFileService $signFileService,
		private Pkcs12Handler $pkcs12Handler,
		private Chain $loginChain,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		protected IUserSession $userSession,
		protected SessionService $sessionService,
		private IUserConfig $userConfig,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Request the code to create an account to sign a document
	 *
	 * The code is sent to the email of the signer and needs to be informed to create the account.
	 *
	 * @param string $uuid Sign request uuid to allow account creation
	 * @return DataResponse<Http::STATUS_OK, LibresignMessageResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignMessageResponse, array{}>
	 *
	 * 200: OK
	 * 422: Unable to send the code
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 10, period: 300)]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/account/create/{uuid}/code', requirements: ['apiVersion' => '(v1)'])]
	public function requestCodeToCreateAccount(string $uuid): DataResponse {
		try {
			$this->accountService->requestCodeToCreateAccount($uuid);
		} catch (\Throwable $th) {
			$this->logger->error('Unable to send verification code to create account.', ['exception' => $th]);
			return new DataResponse(
				// TRANSLATORS Generic error shown when a verification code cannot be delivered.
				['message' => $this->l10n->t('Unable to send verification code.')],
				Http::STATUS_UNPROCESSABLE_ENTITY,
			);
		}
		return new DataResponse(
			// TRANSLATORS Success message shown after sending a one-time verification code used to confirm the signer identity before signing.
			['message' => $this->l10n->t('Verification code sent.')],
			Http::STATUS_OK,
		);
	}

	/**
	 * Create account to sign a document
	 *
	 * @param string $uuid Sign request uuid to allow account creation
	 * @param string $email email to the new account
	 * @param string $password the password to then new account
	 * @param string|null $signPassword The password to create certificate
	 * @param string|null $code The code sent to the email of the signer
	 * @return DataResponse<Http::STATUS_OK, LibresignCreateToSignResponse, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, LibresignActionMessageResponse, array{}>
	 *
	 * 200: OK
	 * 422: Validation page not accessible if unauthenticated
	 */
	#[NoAdminRequired]
	#[CORS]
	#[NoCSRFRequired]
	#[PublicPage]
	#[UseSession]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/account/create/{uuid}', requirements: ['apiVersion' => '(v1)'])]
	public function createToSign(string $uuid, string $email, string $password, ?string $signPassword, ?string $code = null): DataResponse {
		try {
			$data = [
				'uuid' => $uuid,
				'user' => [
					'identify' => [
						'email' => $email,
					]
				],
				'password' => $password,
				'signPassword' => $signPassword,
				'code' => $code,
			];
			$this->accountService->validateCreateToSign($data);

			$fileToSign = $this->accountService->getFileByUuid($uuid);
			$signRequest = $this->accountService->getSignRequestByUuid($uuid);

			$this->accountService->createToSign($uuid, $email, $password, $signPassword);
			$data = [
				// TRANSLATORS Success message shown after a guest creates an account and is redirected to sign a pending document.
				'message' => $this->l10n->t('Success'),
				'action' => JSActions::ACTION_SIGN,
				'pdf' => [
					'url' => $this->urlGenerator->linkToRoute('libresign.page.getPdfFile', ['uuid' => $uuid])
				],
				'filename' => $fileToSign['fileData']->getName(),
				'description' => $signRequest->getDescription()
			];

			$loginData = new LoginData(
				$this->request,
				trim($email),
				$password
			);
			$this->loginChain->process($loginData);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage(),
					'action' => JSActions::ACTION_DO_NOTHING
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}
		return new DataResponse(
			$data,
			Http::STATUS_OK
		);
	}

	/**
	 * Create PFX file using self-signed certificate
	 *
	 * @param string $signPassword The password that will be used to encrypt the certificate file
	 *
	 * @return DataResponse<Http::STATUS_OK, \stdClass, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_INTERNAL_SERVER_ERROR, LibresignMessageResponse, array{}>
	 *
	 * 200: Settings saved
	 * 422: Invalid data to create the PFX file
	 * 500: Failure to create PFX file
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/account/signature', requirements: ['apiVersion' => '(v1)'])]
	public function signatureGenerate(
		string $signPassword,
	): DataResponse {
		try {
			$identify = $this->userSession->getUser()->getEMailAddress();
			if (!$identify) {
				$identify = $this->userSession->getUser()->getUID()
					. '@'
					. $this->request->getServerHost();
			}
			$data = [
				'user' => [
					'host' => $identify,
					'uid' => 'account:' . $this->userSession->getUser()->getUID(),
					'name' => $this->userSession->getUser()->getDisplayName(),
				],
				'signPassword' => $signPassword,
				'userId' => $this->userSession->getUser()->getUID()
			];
			$this->accountService->validateCertificateData($data);
			$certificate = $this->pkcs12Handler->generateCertificate(
				$data['user'],
				$data['signPassword'],
				$this->userSession->getUser()->getDisplayName()
			);
			$this->pkcs12Handler->savePfx($this->userSession->getUser()->getUID(), $certificate);

			return new DataResponse(new \stdClass(), Http::STATUS_OK);
		} catch (\Exception $exception) {
			$this->logger->error($exception->getMessage());
			return new DataResponse(
				[
					'message' => $exception->getMessage()
				],
				$exception instanceof LibresignException || $exception instanceof InvalidArgumentException
					? Http::STATUS_UNPROCESSABLE_ENTITY
					: Http::STATUS_INTERNAL_SERVER_ERROR,
			);
		}
	}

	/**
	 * Who am I
	 *
	 * Validates API access data and returns the authenticated user's data.
	 *
	 * @return DataResponse<Http::STATUS_OK, LibresignAccountMeResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignMessageResponse, array{}>
	 *
	 * 200: OK
	 * 404: Invalid user or password
	 */
	#[NoAdminRequired]
	#[CORS]
	#[NoCSRFRequired]
	#[PublicPage]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'GET', url: '/api/{apiVersion}/account/me', requirements: ['apiVersion' => '(v1)'])]
	public function me(): DataResponse {
		$user = $this->userSession->getUser();
		if (!$user) {
			return new DataResponse(
				[
					// TRANSLATORS Error shown when the user credentials are invalid or the account does not exist.
					'message' => $this->l10n->t('Invalid user or password')
				],
				Http::STATUS_NOT_FOUND
			);
		}
		return new DataResponse(
			[
				'account' => [
					'uid' => $user->getUID(),
					'emailAddress' => $user->getEMailAddress() ?? '',
					'displayName' => $user->getDisplayName()
				],
				'settings' => $this->accountService->getSettings($this->userSession->getUser())
			],
			Http::STATUS_OK
		);
	}

	/**
	 * Update the account phone number
	 *
	 * @param string|null $phone the phone number to be defined. If null will remove the phone number
	 *
	 * @return DataResponse<Http::STATUS_OK, LibresignAccountSettingsUpdateResponse, array{}>|DataResponse<Http::STATUS_NOT_FOUND, LibresignMessageResponse, array{}>
	 *
	 * 200: Settings saved
	 * 404: Invalid data to update phone number
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'PATCH', url: '/api/{apiVersion}/account/settings', requirements: ['apiVersion' => '(v1)'])]
	public function updateSettings(?string $phone = null): DataResponse {
		try {
			$user = $this->userSession->getUser();
			$userAccount = $this->accountManager->getAccount($user);
			$updatable = [
				IAccountManager::PROPERTY_PHONE => ['value' => $phone],
			];
			foreach ($updatable as $property => $data) {
				$property = $userAccount->getProperty($property);
				if ($data['value'] !== null) {
					$property->setValue($data['value']);
				}
			}
			$this->accountManager->updateAccount($userAccount);
		} catch (\Throwable $th) {
			return new DataResponse(
				[
					'message' => $th->getMessage(),
				],
				Http::STATUS_NOT_FOUND
			);
		}
		return new DataResponse(
			[
				'data' => [
					'userId' => $user->getUID(),
					'phone' => $userAccount->getProperty(IAccountManager::PROPERTY_PHONE)->getValue(),
					// TRANSLATORS Success message shown after the signed-in user saves account settings such as phone number.
					'message' => $this->l10n->t('Settings saved'),
				],
			],
			Http::STATUS_OK
		);
	}

	/**
	 * Delete PFX file
	 *
	 * @return DataResponse<Http::STATUS_ACCEPTED, LibresignMessageResponse, array{}>
	 *
	 * 202: Certificate deleted with success
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/{apiVersion}/account/pfx', requirements: ['apiVersion' => '(v1)'])]
	public function deletePfx(): DataResponse {
		$this->accountService->deletePfx($this->userSession->getUser());
		return new DataResponse(
			[
				// TRANSLATORS Feedback to user after delete the certificate file that is used to sign documents with success
				'message' => $this->l10n->t('Certificate file deleted with success.')
			],
			Http::STATUS_ACCEPTED
		);
	}

	/**
	 * Upload PFX file
	 *
	 * @return DataResponse<Http::STATUS_ACCEPTED, LibresignMessageResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, LibresignMessageResponse, array{}>
	 *
	 * 202: Certificate saved with success
	 * 400: No file provided or other problem with provided file
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[RequestFile('file', required: true)]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/account/pfx', requirements: ['apiVersion' => '(v1)'])]
	public function uploadPfx(): DataResponse {
		$file = $this->request->getUploadedFile('file');
		try {
			if (empty($file)) {
				// TRANSLATORS Error shown when uploading a certificate used to digitally sign documents and no file was sent.
				throw new LibresignException($this->l10n->t('No certificate file provided'));
			}
			$this->accountService->uploadPfx($file, $this->userSession->getUser());
		} catch (InvalidArgumentException|LibresignException $e) {
			return new DataResponse(
				[
					'message' => $e->getMessage()
				],
				Http::STATUS_BAD_REQUEST
			);
		}
		return new DataResponse(
			[
				// TRANSLATORS Feedback to user after upload the certificate file that is used to sign documents with success
				'message' => $this->l10n->t('Certificate file saved with success.')
			],
			Http::STATUS_ACCEPTED
		);
	}

	/**
	 * Update PFX file
	 *
	 * Used to change the password of PFX file
	 *
	 * @param string $current Current password
	 * @param string $new New password
	 *
	 * @return DataResponse<Http::STATUS_ACCEPTED, LibresignMessageResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, LibresignMessageResponse, array{}>
	 *
	 * 202: Certificate saved with success
	 * 400: No file provided or other problem with provided file
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'PATCH', url: '/api/{apiVersion}/account/pfx', requirements: ['apiVersion' => '(v1)'])]
	public function updatePfxPassword($current, $new): DataResponse {
		try {
			$this->accountService->updatePfxPassword($this->userSession->getUser(), $current, $new);
		} catch (LibresignException $e) {
			return new DataResponse(
				[
					'message' => $e->getMessage()
				],
				Http::STATUS_BAD_REQUEST
			);
		}
		return new DataResponse(
			[
				// TRANSLATORS Feedback to user after change the certificate file that is used to sign documents with success
				'message' => $this->l10n->t('New password to sign documents has been created')
			],
			Http::STATUS_ACCEPTED
		);
	}

	/**
	 * Read content of PFX file
	 *
	 * @param string $password password of PFX file to decrypt the file and return his content
	 *
	 * @return DataResponse<Http::STATUS_ACCEPTED, LibresignCertificatePfxData, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, LibresignMessageResponse, array{}>
	 *
	 * 202: Certificate saved with success
	 * 400: No file provided or other problem with provided file
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/account/pfx/read', requirements: ['apiVersion' => '(v1)'])]
	public function readPfxData(string $password): DataResponse {
		try {
			$data = $this->accountService->readPfxData($this->userSession->getUser(), $password);
		} catch (LibresignException $e) {
			return new DataResponse(
				[
					'message' => $e->getMessage()
				],
				Http::STATUS_BAD_REQUEST
			);
		}
		$data = $this->sendEmptyCertificateMapsAsObjects($data);
		if (isset($data['extracerts'])) {
			$data['extracerts'] = array_map($this->sendEmptyCertificateMapsAsObjects(...), $data['extracerts']);
		}
		return new DataResponse(
			$data,
			Http::STATUS_ACCEPTED
		);
	}

	/**
	 * An empty PHP array is written as a JSON list, but these fields are objects.
	 */
	private function sendEmptyCertificateMapsAsObjects(array $certificate): array {
		foreach (['subject', 'issuer', 'extensions'] as $field) {
			if ($certificate[$field] === []) {
				$certificate[$field] = new \stdClass();
			}
		}
		return $certificate;
	}

	/**
	 * Set user config value
	 *
	 * @param string $key Config key
	 * @param LibresignUserConfigValue $value Config value as a JSON string, number, boolean, list or nested object. Null is not a storable setting.
	 * @return DataResponse<Http::STATUS_OK, LibresignConfigValueResponse, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, LibresignMessageResponse, array{}>
	 *
	 * 200: Config updated
	 * 400: Error updating config
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(tags: ['identity'])]
	#[ApiRoute(verb: 'PUT', url: '/api/{apiVersion}/account/config/{key}', requirements: ['apiVersion' => '(v1)'])]
	public function setConfig(string $key, mixed $value): DataResponse {
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				throw new \Exception('User not authenticated');
			}
			if (UserInterfaceSetting::tryFrom($key) === null) {
				throw new \InvalidArgumentException('Unknown setting.');
			}
			if ($value === null) {
				throw new \InvalidArgumentException('A non-null config value is required.');
			}

			if (is_bool($value)) {
				$value = $value ? '1' : '0';
			} elseif (is_array($value)) {
				$value = json_encode($value, JSON_THROW_ON_ERROR);
			} elseif (is_int($value) || is_float($value)) {
				$value = (string)$value;
			} elseif (!is_string($value)) {
				throw new \InvalidArgumentException('Unsupported configuration value.');
			}

			$this->userConfig->setValueString($user->getUID(), Application::APP_ID, $key, $value);

			return new DataResponse([
				'key' => $key,
				'value' => $value,
			], Http::STATUS_OK);
		} catch (\Throwable $e) {
			return new DataResponse([
				'message' => $e->getMessage(),
			], Http::STATUS_BAD_REQUEST);
		}
	}
}
