<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\OrganizationSeal;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\Policy\FrozenFilePolicySnapshotResolver;
use OCA\Libresign\Service\Policy\Provider\OrganizationSeals\OrganizationSealsPolicy;
use OCA\Libresign\Service\Policy\Provider\OrganizationSeals\OrganizationSealsPolicyValue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use Psr\Log\LoggerInterface;

/**
 * Applies the organization seals chosen for a request to the fully signed
 * document: one signature per seal, without visible field, made with
 * LibreSign's own signing engine. The document is already signed, so the
 * engine adds an approval signature and never certifies it.
 */
class OrganizationSealService {
	public const RESULT_METADATA_KEY = 'organization_seals';
	public const STATUS_SEALED = 'sealed';
	public const STATUS_FAILED = 'failed';
	public const STATUS_APPLYING = 'applying';
	public const ERROR_NOT_FOUND = 'seal_not_found';
	public const ERROR_DOCMDP = 'docmdp_no_changes_allowed';
	public const ERROR_SIGN = 'sign_failed';
	public const ERROR_NOT_ALLOWED = 'seal_not_allowed';
	public const ERROR_INTERRUPTED = 'interrupted';

	/** @var FrozenFilePolicySnapshotResolver<array{seals: list<string>}> */
	private FrozenFilePolicySnapshotResolver $snapshotResolver;

	public function __construct(
		private FileMapper $fileMapper,
		private OrganizationSealStore $sealStore,
		private Pkcs12Handler $pkcs12Handler,
		private DocMdpHandler $docMdpHandler,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
		$this->snapshotResolver = new FrozenFilePolicySnapshotResolver(
			$fileMapper,
			OrganizationSealsPolicy::KEY,
			static fn (mixed $value): array => ['seals' => OrganizationSealsPolicyValue::decode($value)],
		);
	}

	/**
	 * The seal ids stored on the request when it was sent, in order.
	 *
	 * @return list<string>
	 */
	public function getRequestedSeals(FileEntity $file): array {
		return $this->snapshotResolver->findSnapshot($file)['seals'] ?? [];
	}

	/**
	 * Seal the signed file with every seal chosen for the request.
	 *
	 * Never throws: the signatures are already in the file, so a seal that
	 * cannot be applied is recorded in the file metadata and the file stays
	 * as it is. The result of every seal is stored under
	 * metadata.organization_seals.
	 *
	 * A seal that already has a result in the metadata is never applied
	 * again, so a retry of the last signature cannot add the same seal
	 * twice. The seal is marked as applying and stored before the file is
	 * changed, so a run that stops half way is not repeated either.
	 *
	 * @return bool whether the content of the signed file changed
	 */
	public function apply(FileEntity $libreSignFile, File $signedFile): bool {
		$changed = false;
		foreach ($this->getRequestedSeals($libreSignFile) as $id) {
			$results = $this->getResults($libreSignFile);
			if (isset($results[$id])) {
				if (($results[$id]['status'] ?? null) === self::STATUS_APPLYING) {
					$this->recordResult($libreSignFile, $id, [
						'status' => self::STATUS_FAILED,
						'error' => self::ERROR_INTERRUPTED,
					]);
				}
				continue;
			}

			$fingerprint = $this->sealStore->get($id)['fingerprint'] ?? '';
			$this->recordResult($libreSignFile, $id, ['status' => self::STATUS_APPLYING], $fingerprint);
			$error = $this->applySeal($id, $signedFile, $libreSignFile);
			$this->recordResult(
				$libreSignFile,
				$id,
				$error === null
					? ['status' => self::STATUS_SEALED]
					: ['status' => self::STATUS_FAILED, 'error' => $error],
				$fingerprint,
			);
			$changed = $changed || $error === null;
		}

		return $changed;
	}

	/**
	 * Fingerprints (sha256) of the certificates of the seals applied to a
	 * file. They are not issued by LibreSign's own CA, so the validation
	 * must not show them as LibreSign certificates.
	 *
	 * @return list<string>
	 */
	public static function getSealFingerprints(FileEntity $libreSignFile): array {
		$fingerprints = [];
		foreach (($libreSignFile->getMetadata() ?? [])[self::RESULT_METADATA_KEY] ?? [] as $result) {
			if (is_array($result) && is_string($result['fingerprint'] ?? null) && $result['fingerprint'] !== '') {
				$fingerprints[] = $result['fingerprint'];
			}
		}
		return $fingerprints;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function getResults(FileEntity $libreSignFile): array {
		$results = ($libreSignFile->getMetadata() ?? [])[self::RESULT_METADATA_KEY] ?? [];
		return is_array($results) ? $results : [];
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function recordResult(FileEntity $libreSignFile, string $id, array $result, string $fingerprint = ''): void {
		$previous = $this->getResults($libreSignFile)[$id] ?? [];
		$result['at'] = $this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$fingerprint = $fingerprint !== '' ? $fingerprint : ($previous['fingerprint'] ?? '');
		if ($fingerprint !== '') {
			$result['fingerprint'] = $fingerprint;
		}

		$metadata = $libreSignFile->getMetadata() ?? [];
		$metadata[self::RESULT_METADATA_KEY][$id] = $result;
		$libreSignFile->setMetadata($metadata);
		try {
			$this->fileMapper->update($libreSignFile);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to store the result of organization seal {id} for file {uuid}', [
				'id' => $id,
				'uuid' => $libreSignFile->getUuid(),
				'exception' => $e,
			]);
		}
	}

	/**
	 * @return string|null the error code, null when the seal was applied
	 */
	private function applySeal(string $id, File $signedFile, FileEntity $libreSignFile): ?string {
		$credentials = $this->sealStore->getCredentials($id);
		if ($credentials === null) {
			$this->logger->warning('Organization seal {id} is not configured, file {uuid} was not sealed with it', [
				'id' => $id,
				'uuid' => $libreSignFile->getUuid(),
			]);
			return self::ERROR_NOT_FOUND;
		}

		// Checked again here: the access to the seal may have changed since the request was sent.
		if (!$this->sealStore->canUse($id, $libreSignFile->getUserId())) {
			$this->logger->warning('The owner of file {uuid} may not use organization seal {id}, the file was not sealed with it', [
				'id' => $id,
				'uuid' => $libreSignFile->getUuid(),
			]);
			return self::ERROR_NOT_ALLOWED;
		}

		try {
			if (!$this->allowsAdditionalSignatures($signedFile)) {
				$this->logger->warning('File {uuid} is certified with no changes allowed, organization seal {id} was not applied', [
					'id' => $id,
					'uuid' => $libreSignFile->getUuid(),
				]);
				return self::ERROR_DOCMDP;
			}

			$engine = $this->getEngine();
			$engine->setInputFile($signedFile);
			$engine->setCertificate($credentials['pfx']);
			$engine->setPassword($credentials['password']);
			$engine->setVisibleElements([]);
			$engine->setSignatureParams(['SignerCommonName' => $credentials['subject']]);
			$engine->sign();
		} catch (\Throwable $e) {
			$this->logger->error('Failed to apply organization seal {id} to file {uuid}', [
				'id' => $id,
				'uuid' => $libreSignFile->getUuid(),
				'exception' => $e,
			]);
			return self::ERROR_SIGN;
		}

		return null;
	}

	/**
	 * A copy of the signing engine, so the state of the engine used by the
	 * current signer is not changed by the seal.
	 */
	protected function getEngine(): Pkcs12Handler {
		return clone $this->pkcs12Handler;
	}

	private function allowsAdditionalSignatures(File $signedFile): bool {
		$resource = $signedFile->fopen('rb');
		if ($resource === false) {
			throw new \RuntimeException('Unable to open the signed file for reading.');
		}
		try {
			return $this->docMdpHandler->allowsAdditionalSignatures($resource);
		} finally {
			fclose($resource);
		}
	}
}
