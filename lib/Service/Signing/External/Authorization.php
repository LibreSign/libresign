<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Exception\ExternalSigningInvalidCodeException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\File\SettingsLoader;
use OCA\Libresign\Service\IdentifyMethod\AbstractIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\Account;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\ISignatureMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\IUserSession;

final class Authorization {
	public function __construct(
		private ExperimentalFeaturesService $experimentalFeatures,
		private SignRequestMapper $signRequests,
		private FileMapper $files,
		private SignerValidator $signerValidator,
		private SigningRequestValidator $signingRequestValidator,
		private IdentifyMethodService $identificationMethods,
		private IUserSession $userSession,
		private IdentityDocumentValidator $identityDocuments,
		private SettingsLoader $settings,
		private IdDocsMapper $identificationDocuments,
	) {
	}

	public function authorize(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken = '',
	): AuthorizedRequest {
		return $this->authorizeSigner($signRequestUuid, $signatureMethod, $identifyValue, $signingToken, false, false);
	}

	public function authorizeToInspect(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken = '',
		bool $allowCompleted = false,
	): AuthorizedRequest {
		return $this->authorizeSigner($signRequestUuid, $signatureMethod, $identifyValue, $signingToken, true, $allowCompleted);
	}

	private function authorizeSigner(
		string $signRequestUuid,
		string $signatureMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken,
		bool $inspecting,
		bool $allowCompleted,
	): AuthorizedRequest {
		$this->assertValidContext($signRequestUuid, $signatureMethod, $identifyValue, $signingToken);
		$currentUser = $this->userSession->getUser();
		try {
			$this->signerValidator->validateSignerUuid($signRequestUuid);
			$signRequest = $this->signRequests->getByUuid($signRequestUuid);
			$completed = $allowCompleted && $signRequest->hasCompletedSigning();
			if ($inspecting && !$completed) {
				$this->signerValidator->validateSignerToInspect($signRequestUuid);
			} elseif (!$completed) {
				$this->signerValidator->validateSigner($signRequestUuid, $currentUser);
			}
		} catch (LibresignException $e) {
			throw new ExternalSigningAccessDeniedException('External signing authorization denied', 0, $e);
		}
		$signRequestId = $signRequest->getId();
		$fileId = $signRequest->getFileId();
		if ($signRequestId < 1 || $fileId === null || $fileId < 1
			|| ($signRequest->hasCompletedSigning() && !$completed)
			|| $signRequest->getStatusEnum() === SignRequestStatus::REJECTED
			|| !$signRequest->getParticipantRoleEnum()->canSign()) {
			throw new ExternalSigningAccessDeniedException('External signing request is unavailable');
		}
		$file = $this->files->getById($fileId);
		if (!$inspecting && ($file->hasParent() || $file->isEnvelope())) {
			throw new ExternalSigningAccessDeniedException('External signing request is unavailable');
		}
		if (!$completed) {
			try {
				$this->signingRequestValidator->fileCanBeSigned($file);
			} catch (LibresignException $e) {
				throw new ExternalSigningAccessDeniedException('External signing request is unavailable', 0, $e);
			}
		}
		$this->assertIsNotARejectedIdentificationDocument($fileId);
		$factor = $this->resolveBoundFactor($signRequestId, $signatureMethod, $identifyValue);
		$this->assertVerifiedIdentity($currentUser, $signatureMethod, $factor, $signingToken);
		$boundIdentity = $factor->getEntity()->getIdentifierValue();
		try {
			if (!$completed) {
				$this->identityDocuments->canSignWithIdentificationDocumentStatus(
					$currentUser,
					$this->settings->getIdentificationDocumentsStatus($currentUser, $signRequest),
				);
			}
			if ($inspecting) {
				$this->signerValidator->validateCredentialsToInspect($signRequest, $signatureMethod, $boundIdentity, $signingToken);
			} else {
				$this->signerValidator->validateCredentials($signRequest, $signatureMethod, $boundIdentity, $signingToken);
			}
		} catch (\DomainException|LibresignException $e) {
			if ($e instanceof LibresignException && $e->getCode() === AbstractIdentifyMethod::CODE_INVALID_TOKEN) {
				throw new ExternalSigningInvalidCodeException('External signing verification code is invalid', 0, $e);
			}
			throw new ExternalSigningAccessDeniedException('External signing authorization denied', 0, $e);
		}

		return new AuthorizedRequest($file, $signRequest, AuthorizedRequest::actorOf($signRequestId));
	}

	private function assertValidContext(string $uuid, string $method, string $identity, string $token): void {
		if (!$this->experimentalFeatures->isEnabled()) {
			throw new \DomainException('External signing is not enabled');
		}
		if (strlen($uuid) > 64 || strlen($method) > 64 || strlen($identity) > 255
			|| strlen($token) > 16384 || $method === '' || $identity === '') {
			throw new \InvalidArgumentException('Invalid external signing authorization context');
		}
	}

	private function resolveBoundFactor(int $signRequestId, string $signatureMethod, string $identity): IIdentifyMethod {
		$exactMatches = [];
		$emailMatches = [];
		foreach ($this->identificationMethods->getIdentifyMethodsFromSignRequestId($signRequestId) as $factorName => $factors) {
			foreach ($factors as $factor) {
				if (!$this->hasEnabledSignatureMethod($factor, $signatureMethod)) {
					continue;
				}
				$bound = $factor->getEntity()->getIdentifierValue();
				if (hash_equals($bound, $identity)) {
					$exactMatches[] = $factor;
				} elseif ($factorName === IdentifyMethodService::IDENTIFY_EMAIL && strcasecmp($bound, $identity) === 0) {
					$emailMatches[] = $factor;
				}
			}
		}
		$matches = $exactMatches !== [] ? $exactMatches : $emailMatches;
		if (count($matches) !== 1) {
			throw new ExternalSigningAccessDeniedException('External signing identity is not authorized');
		}
		return $matches[0];
	}

	private function hasEnabledSignatureMethod(IIdentifyMethod $factor, string $signatureMethod): bool {
		$candidate = $factor->getSignatureMethods()[$signatureMethod] ?? null;
		return $candidate instanceof ISignatureMethod && $candidate->isEnabled();
	}

	private function assertVerifiedIdentity(?IUser $user, string $signatureMethod, IIdentifyMethod $factor, string $token): void {
		if ($signatureMethod === ISignatureMethod::SIGNATURE_METHOD_PASSWORD) {
			throw new ExternalSigningAccessDeniedException('External signing requires verified signer authorization');
		}
		if ($factor->getEntity()->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT) {
			if (!$user instanceof IUser || !$factor instanceof Account || !$factor->belongsTo($user)) {
				throw new ExternalSigningAccessDeniedException('External signing account identity is not authorized');
			}
			if ($signatureMethod === ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN) {
				return;
			}
		}
		if ($signatureMethod === ISignatureMethod::SIGNATURE_METHOD_CLICK_TO_SIGN || $token === '') {
			throw new ExternalSigningAccessDeniedException('External signing requires verified signer authorization');
		}
	}

	private function assertIsNotARejectedIdentificationDocument(int $fileId): void {
		try {
			$identificationDocument = $this->identificationDocuments->getByFileId($fileId);
		} catch (DoesNotExistException) {
			return;
		}
		if ($identificationDocument->getRejectedAt() !== null) {
			throw new ExternalSigningAccessDeniedException('External signing request is unavailable');
		}
	}
}
