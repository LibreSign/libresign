<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Validation\FileInputValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCP\IL10N;
use OCP\IUser;

final class RequestSignatureWorkflowService {
	public function __construct(
		private IL10N $l10n,
		private RequestSignatureService $requestSignatureService,
		private SigningRequestValidator $signingRequestValidator,
		private SignerValidator $signerValidator,
		private VisibleElementValidator $visibleElementValidator,
		private FileMapper $fileMapper,
		private FileInputValidator $fileInputValidator,
	) {
	}

	/** @param list<int> $records */
	public function importCsvParticipants(IUser $user, string $uuid, string $csv, array $records): FileEntity {
		$rows = (new CsvParticipantParser())->parse($csv);
		if ($records === [] || count(array_unique($records, SORT_REGULAR)) !== count($records)) {
			throw new LibresignException('Select distinct CSV record numbers');
		}
		$signers = [];
		foreach ($records as $record) {
			if (!is_int($record) || $record < 1 || !isset($rows[$record - 1])) {
				throw new LibresignException('Invalid CSV record selection');
			}
			if ($rows[$record - 1]['errors'] !== []) {
				throw new LibresignException('Selected CSV record has errors');
			}
			$signers[] = $rows[$record - 1]['signer'];
		}
		return $this->requestSignatureService->appendDraftParticipants($user, $uuid, $signers);
	}

	/**
	 * Read-only preview. Record numbers refer to CSV data records, not physical lines.
	 * @return array{rows: list<array{record: int, signer: array{identifyMethods: list<array{method: string, value: string}>, displayName: string, participantRole: string}, errors: list<string>}>}
	 */
	public function previewCsvParticipants(IUser $user, string $uuid, string $csv): array {
		$this->signingRequestValidator->canRequestSign($user);
		$this->signingRequestValidator->validateExistingFile(['uuid' => $uuid, 'userManager' => $user]);
		$file = $this->fileMapper->getByUuid($uuid);
		$this->fileMapper->invalidateCachedEntity($file);
		$file = $this->fileMapper->getByUuid($uuid);
		if ($file->getUserId() !== $user->getUID()) {
			throw new LibresignException($this->l10n->t('You do not have permission for this action.'));
		}
		if ($file->getStatus() !== 0 || $file->isEnvelope() || $file->getParentFileId() !== null) {
			throw new LibresignException('CSV import requires a single draft document');
		}
		$rows = (new CsvParticipantParser())->parse($csv);
		$currentEmails = $this->requestSignatureService->getParticipantEmails($file->getId());
		foreach ($rows as &$row) {
			if (in_array(strtolower($row['signer']['identifyMethods'][0]['value']), $currentEmails, true)) {
				$row['errors'][] = 'Duplicate participant email';
			}
			try {
				$this->signerValidator->validateIdentifySigners(['uuid' => $uuid, 'status' => 0, 'signers' => [$row['signer']]]);
			} catch (LibresignException $e) {
				$row['errors'][] = $e->getMessage();
			}
		}
		unset($row);
		return ['rows' => $rows];
	}

	/**
	 * @param array<string, mixed>|null $policy
	 * @return array{policyOverrides: array<string, mixed>, policyActiveContext: array<string, mixed>|null}
	 */
	public function resolvePolicyPayload(?array $policy): array {
		return [
			'policyOverrides' => $this->extractPolicyOverrides($policy),
			'policyActiveContext' => $this->extractPolicyActiveContext($policy),
		];
	}

	/**
	 * @param array<string, mixed> $file
	 * @param list<array<string, mixed>> $files
	 * @param list<array<string, mixed>> $signers
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed>|null $policy
	 * @param list<array<string, mixed>>|null $visibleElements
	 * @return array{file: FileEntity, children: list<FileEntity>}
	 * @throws LibresignException
	 */
	public function createRequest(
		?IUser $user,
		array $file,
		array $files,
		string $name,
		array $settings,
		array $signers,
		?int $status,
		?array $policy = null,
		?array $visibleElements = null,
	): array {
		if ($file === [] && $files === []) {
			// TRANSLATORS Error shown when starting a signature request without providing any documents.
			throw new LibresignException($this->l10n->t('File or files parameter is required'));
		}

		$file = $this->fileInputValidator->normalizeNodeId($file);
		$files = $this->normalizeNodeIds($files);
		$resolvedPolicy = $this->resolvePolicyPayload($policy);
		$data = [
			'file' => $file,
			'name' => $name,
			'signers' => $signers,
			'userManager' => $user,
			'policyOverrides' => $resolvedPolicy['policyOverrides'],
			'policyActiveContext' => $resolvedPolicy['policyActiveContext'],
			'settings' => $settings !== [] ? $settings : ($file['settings'] ?? []),
		];

		if ($status !== null) {
			$data['status'] = $status;
		}

		if ($files !== []) {
			$data['files'] = $files;
		}

		if ($visibleElements !== null) {
			$data['visibleElements'] = $visibleElements;
		}

		$this->requestSignatureService->validateNewRequestToFile($data);

		if ($files !== []) {
			$result = $this->requestSignatureService->saveFiles($data);
			return [
				'file' => $result['file'],
				'children' => $result['children'] ?? [],
			];
		}

		$fileEntity = $this->requestSignatureService->save($data);

		return [
			'file' => $fileEntity,
			'children' => $this->loadChildFilesIfEnvelope($fileEntity),
		];
	}

	/**
	 * @param list<array<string, mixed>> $signers
	 * @param array<string, mixed> $file
	 * @param array<string, mixed>|null $policy
	 * @param list<array<string, mixed>>|null $visibleElements
	 * @param array<string, mixed> $settings
	 * @return array{file: FileEntity, children: list<FileEntity>}
	 */
	public function updateExistingRequest(
		?IUser $user,
		array $signers,
		string $uuid,
		?array $visibleElements,
		array $file,
		?int $status,
		?array $policy = null,
		?string $name = null,
		array $settings = [],
	): array {
		$file = $this->fileInputValidator->normalizeNodeId($file);
		$resolvedPolicy = $this->resolvePolicyPayload($policy);
		$data = [
			'uuid' => $uuid,
			'file' => $file,
			'signers' => $signers,
			'userManager' => $user,
			'visibleElements' => $visibleElements,
			'policyOverrides' => $resolvedPolicy['policyOverrides'],
			'policyActiveContext' => $resolvedPolicy['policyActiveContext'],
			'name' => $name,
			'settings' => $settings,
		];
		if ($status !== null) {
			$data['status'] = $status;
		}

		$this->signingRequestValidator->validateExistingFile($data);
		$this->signingRequestValidator->validateWorkflowIsNotClosedByUuid($uuid);
		$this->signingRequestValidator->validateFileStatus($data);
		$this->signerValidator->validateIdentifySigners($data);
		if (!empty($visibleElements)) {
			$this->visibleElementValidator->validateVisibleElements($visibleElements, FileInputValidator::TYPE_VISIBLE_ELEMENT_PDF);
		}
		$fileEntity = $this->requestSignatureService->save($data);

		return [
			'file' => $fileEntity,
			'children' => $this->loadChildFilesIfEnvelope($fileEntity),
		];
	}

	/**
	 * @param list<array<string, mixed>> $files
	 * @return list<array<string, mixed>>
	 */
	private function normalizeNodeIds(array $files): array {
		return array_map(
			fn (mixed $file): mixed => is_array($file) ? $this->fileInputValidator->normalizeNodeId($file) : $file,
			$files,
		);
	}

	/** @return list<FileEntity> */
	private function loadChildFilesIfEnvelope(FileEntity $fileEntity): array {
		return $fileEntity->getParentFileId() === null || $fileEntity->isEnvelope()
			? $this->fileMapper->getChildrenFiles($fileEntity->getId())
			: [];
	}

	/** @param array<string, mixed>|null $policy
	 * @return array<string, mixed>
	 */
	private function extractPolicyOverrides(?array $policy): array {
		$overrides = $policy['overrides'] ?? null;

		return is_array($overrides) ? $overrides : [];
	}

	/** @param array<string, mixed>|null $policy
	 * @return array<string, mixed>|null
	 */
	private function extractPolicyActiveContext(?array $policy): ?array {
		$activeContext = $policy['activeContext'] ?? null;

		return is_array($activeContext) ? $activeContext : null;
	}
}
