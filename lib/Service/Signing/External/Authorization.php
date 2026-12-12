<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Signer authorization boundary for external signing.
 *
 * A guest's invitation UUID is NOT evidence of signer consent. Guests must
 * prove a specific bound identification method with their signing token;
 * authenticated account signers must match the bound Nextcloud UID. Both
 * paths use the existing LibreSign signing policy and identity validators.
 *
 * This authorizes an operation in LibreSign, NOT a private key at the CSC
 * provider. The CSC adapter must separately prove operation-bound SAD;
 * production personal signing remains disabled until consent is demonstrated.
 *
 * Call again immediately before sensitive discovery, submission, status
 * recovery or publication. API endpoints must not accept an actorId from
 * client input and should map denied access to a nondisclosing response.
 */
final class Authorization {
	public function __construct(
		private ExperimentalFeaturesService $experimentalFeatures,
		private SignRequestMapper $signRequests,
		private FileMapper $files,
		private SignerValidator $signerValidator,
		private SigningRequestValidator $signingRequestValidator,
		private IdentifyMethodService $identificationMethods,
		private IUserSession $userSession,
	) {
	}

	public function authorize(
		string $signRequestUuid,
		string $identificationMethod,
		string $identifyValue,
		#[\SensitiveParameter] string $signingToken = '',
		bool $statusOnly = false,
	): AuthorizedRequest {
		$this->assertValidContext($signRequestUuid, $identificationMethod, $identifyValue, $signingToken);
		$currentUser = $this->userSession->getUser();
		try {
			if ($statusOnly) {
				$this->signerValidator->validateSignerUuid($signRequestUuid);
			} else {
				$this->signerValidator->validateSigner($signRequestUuid, $currentUser);
			}
		} catch (LibresignException $e) {
			throw new ExternalSigningAccessDeniedException('External signing authorization denied', 0, $e);
		}
		$signRequest = $this->signRequests->getByUuid($signRequestUuid);
		$recoverCompleted = $statusOnly && $signRequest->hasCompletedSigning();
		if ($statusOnly && !$recoverCompleted) {
			try {
				$this->signerValidator->validateSigner($signRequestUuid, $currentUser);
			} catch (LibresignException $e) {
				throw new ExternalSigningAccessDeniedException('External signing authorization denied', 0, $e);
			}
		}
		if (!RequestedSigningMethod::forRequest($signRequest)->allowsExternalCertificate()) {
			throw new ExternalSigningAccessDeniedException('External signing is not permitted for this signer');
		}
		$signRequestId = $signRequest->getId();
		$fileId = $signRequest->getFileId();
		if ($signRequestId < 1 || $fileId === null || $fileId < 1 || ($signRequest->hasCompletedSigning() && !$recoverCompleted)
			|| !$signRequest->getParticipantRoleEnum()->canSign()) {
			throw new \DomainException('External signing request is unavailable');
		}
		$file = $this->files->getById($fileId);
		if (!$recoverCompleted) {
			$this->signingRequestValidator->fileCanBeSigned($file);
		}
		$identifyValue = $this->resolveBoundIdentity($signRequestId, $identificationMethod, $identifyValue);
		$this->assertVerifiedIdentity($currentUser, $identificationMethod, $identifyValue, $signingToken);
		try {
			if ($recoverCompleted) {
				$this->signerValidator->validateCompletedSignerCredentials(
					$signRequest, $identificationMethod, $identifyValue, $signingToken,
				);
			} else {
				$this->signerValidator->validateCredentials(
					$signRequest, $identificationMethod, $identifyValue, $signingToken,
				);
			}
		} catch (\DomainException|LibresignException $e) {
			throw new ExternalSigningAccessDeniedException('External signing authorization denied', 0, $e);
		}

		return new AuthorizedRequest($file, $signRequest, 'sign-request:' . $signRequestId);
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

	/** Return the exact persisted identifier for the existing credential validator. */
	private function resolveBoundIdentity(int $signRequestId, string $method, string $identity): string {
		$methods = $this->identificationMethods->getIdentifyMethodsFromSignRequestId($signRequestId);
		$emailMatches = [];
		foreach ($methods[$method] ?? [] as $candidate) {
			$bound = $candidate->getEntity()->getIdentifierValue();
			if (hash_equals($bound, $identity)) {
				return $bound;
			}
			if ($method === IdentifyMethodService::IDENTIFY_EMAIL && strcasecmp($bound, $identity) === 0) {
				$emailMatches[$bound] = $bound;
			}
		}
		if (count($emailMatches) === 1) {
			return reset($emailMatches);
		}
		throw new ExternalSigningAccessDeniedException('External signing identity is not authorized');
	}

	private function assertVerifiedIdentity(?IUser $user, string $method, string $identity, string $token): void {
		if ($method === IdentifyMethodService::IDENTIFY_ACCOUNT) {
			if (!$user instanceof IUser || !hash_equals($user->getUID(), $identity)) {
				throw new ExternalSigningAccessDeniedException('External signing account identity is not authorized');
			}
			return;
		}
		if ($method === IdentifyMethodService::IDENTIFY_CLICK_TO_SIGN || $token === '') {
			throw new ExternalSigningAccessDeniedException('External signing requires verified signer authorization');
		}
	}
}
