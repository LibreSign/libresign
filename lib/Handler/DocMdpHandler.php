<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler;

use OCA\Libresign\Db\File;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Model\ActiveSignature;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Model\DocMdpPermission;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Model\PdfSignatureHistory;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureHistoryReader;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Validation\DocMdp\DocMdpModificationInspector;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Validation\DocMdp\DocMdpValidationDataInspector;
use OCP\IL10N;

class DocMdpHandler {
	public function __construct(
		private IL10N $l10n,
	) {
	}

	/**
	 * @param resource $resource
	 */
	public function allowsAdditionalSignatures($resource): bool {
		if (!is_resource($resource)) {
			return false;
		}
		rewind($resource);
		$content = (string)stream_get_contents($resource);
		$history = $this->readHistory($content);
		if (!$history->isConclusive || $history->permission?->value === DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value) {
			return false;
		}
		$certification = $history->certification;
		if (!$history->permission instanceof DocMdpPermission) {
			return true;
		}
		return $certification instanceof ActiveSignature && ($certification->signedRevisionEnd === strlen($content)
			|| (new DocMdpModificationInspector())->allows($content, $certification->signedRevisionEnd, $history->permission));
	}

	/**
	 * @param resource $resource
	 */
	public function extractDocMdpData($resource): array {
		if (!is_resource($resource)) {
			return [];
		}

		rewind($resource);
		$content = (string)stream_get_contents($resource);
		$history = $this->readHistory($content);
		$docmdpLevel = $history->permission instanceof DocMdpPermission
			? DocMdpLevel::from($history->permission->value)
			: DocMdpLevel::NOT_CERTIFIED;

		// The historical permission, even if removed from the final object
		// graph, is never superseded by an inconclusive textual interpretation.
		$result = [
			'docmdp' => [
				'level' => $docmdpLevel->value,
				'label' => $docmdpLevel->getLabel($this->l10n),
				'description' => $docmdpLevel->getDescription($this->l10n),
				'isCertifying' => $docmdpLevel->isCertifying(),
			],
			'modifications' => $this->detectModifications($history, strlen($content)),
		];

		if (!$history->isConclusive) {
			// TRANSLATORS Validation error when the PDF revision history cannot be verified. Do not interpret this as proof that a document has no certification.
			$message = $this->l10n->t('The PDF signature history could not be verified. DocMDP compliance cannot be established.');
			$result['docmdp_validation'] = ['valid' => false, 'message' => $message];
			$result['modification_validation'] = $this->buildValidationResult(false, File::MODIFICATION_VIOLATION, $message);
			if (!$history->permission instanceof DocMdpPermission) {
				$result['docmdp']['label'] = $message;
				$result['docmdp']['description'] = $message;
			}
			return $result;
		}

		if ($result['modifications']['modified'] || $docmdpLevel->isCertifying()) {
			$result['modification_validation'] = $this->validateModifications($docmdpLevel, $history, $result['modifications']['modified'], $content);
		}

		return $result;
	}

	/**
	 * The revisions of some ordinary PDFs can't be followed, such as the ones
	 * optimized for the web or saved by Microsoft Word. They are only accepted
	 * when every signature of the file is active: a signed file always has the
	 * /ByteRange of each signature as plain text, so a signature that was taken
	 * out of the document is still counted.
	 */
	private function readHistory(string $content): PdfSignatureHistory {
		$history = (new PdfSignatureHistoryReader())->readFromString($content);
		if ($history->isConclusive) {
			return $history;
		}

		$signatures = $history->current->activeSignatures;
		if (substr_count($content, '/ByteRange') !== count($signatures)) {
			return $history;
		}

		$certifications = array_filter($signatures, static fn (ActiveSignature $signature): bool => $signature->isCertifying);
		if ($certifications === []) {
			return new PdfSignatureHistory(true, $history->current);
		}

		$permission = $history->current->docMdpPermission;
		$first = $signatures[0];
		$isUnchanged = $first->signedRevisionEnd === strlen($content);
		if ($first->isCertifying && $permission instanceof DocMdpPermission
			&& ($isUnchanged || (new DocMdpModificationInspector())->allows($content, $first->signedRevisionEnd, $permission))) {
			return new PdfSignatureHistory(true, $history->current, $first, $permission);
		}
		return $history;
	}

	private function detectModifications(PdfSignatureHistory $history, int $fileSize): array {
		$coveredEnds = [];
		if ($history->current->isConclusive) {
			foreach ($history->current->activeSignatures as $signature) {
				$coveredEnds[] = $signature->signedRevisionEnd;
			}
		}

		$modifications = [];
		foreach ($coveredEnds as $index => $coveredEnd) {
			$hasModifications = $coveredEnd < $fileSize;
			$modifications[] = [
				'signatureIndex' => $index,
				'modified' => $hasModifications,
				'coveredBytes' => $coveredEnd,
				'totalBytes' => $fileSize,
				'extraBytes' => $hasModifications ? ($fileSize - $coveredEnd) : 0,
			];
		}

		return [
			'modified' => ($history->certification instanceof ActiveSignature && $history->certification->signedRevisionEnd < $fileSize)
				|| array_reduce($modifications, fn ($carry, array $item): bool => $carry || $item['modified'], false),
			'revisionCount' => count($coveredEnds),
			'details' => $modifications,
		];
	}

	/**
	 * Validate if modifications are allowed by DocMDP level
	 * ISO 32000-1 Table 254: P=1 (no changes), P=2 (form fill), P=3 (form fill + annotations)
	 *
	 * @return array Validation result with keys: valid, status, message
	 */
	private function validateModifications(DocMdpLevel $docmdpLevel, PdfSignatureHistory $history, bool $modified, string $content): array {
		if (!$modified) {
			// TRANSLATORS Validation result for a signed PDF that was not changed after the signature was applied.
			return $this->buildValidationResult(
				true,
				File::MODIFICATION_UNMODIFIED,
				$this->l10n->t('Document has not been modified after signing')
			);
		}

		if ($docmdpLevel === DocMdpLevel::NOT_CERTIFIED) {
			// TRANSLATORS Validation result for a signed PDF that was modified, but the document has no DocMDP certification restrictions.
			return $this->buildValidationResult(
				true,
				File::MODIFICATION_ALLOWED,
				$this->l10n->t('Document was modified after signing')
			);
		}

		$certification = $history->certification;
		if (!$certification instanceof ActiveSignature || !$history->permission instanceof DocMdpPermission
			|| !(new DocMdpModificationInspector())->allows($content, $certification->signedRevisionEnd, $history->permission)) {
			return $this->buildValidationResult(false, File::MODIFICATION_VIOLATION, $this->getViolationMessage($docmdpLevel));
		}

		if ((new DocMdpValidationDataInspector())->hasOnlyValidationDataUpdates($content, $certification->signedRevisionEnd)) {
			// TRANSLATORS Validation result for a certified PDF where, after signing, only long-term validation data (DSS: certificates, CRLs, OCSP responses) or document timestamps were added. DocMDP (document modification policy) permits this at every level.
			return $this->buildValidationResult(
				true,
				File::MODIFICATION_ALLOWED,
				$this->l10n->t('Only validation data or document timestamps were added after signing (allowed by DocMDP)')
			);
		}

		return $this->buildValidationResult(
			true,
			File::MODIFICATION_ALLOWED,
			$this->getAllowedModificationMessage($docmdpLevel)
		);
	}

	/**
	 * Build validation result array
	 *
	 * @param bool $valid Whether modification is valid
	 * @param int $status Status constant from File class
	 * @param string $message Translated message
	 * @return array Validation result
	 */
	private function buildValidationResult(bool $valid, int $status, string $message): array {
		return [
			'valid' => $valid,
			'status' => $status,
			'message' => $message,
		];
	}

	/**
	 * Get success message for allowed modification
	 *
	 * @param DocMdpLevel $level DocMDP permission level
	 * @return string Translated message
	 */
	private function getAllowedModificationMessage(DocMdpLevel $level): string {
		return match ($level) {
			// TRANSLATORS Validation error for a certified PDF with DocMDP level P=1, which does not allow any change after signing.
			DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED => $this->l10n->t('Invalid: Document was modified after signing (DocMDP violation - no changes allowed)'),
			// TRANSLATORS Validation result for a certified PDF with DocMDP level P=2. Only form field completion is allowed after signing.
			DocMdpLevel::CERTIFIED_FORM_FILLING => $this->l10n->t('Document form fields were modified (allowed by DocMDP P=2)'),
			// TRANSLATORS Validation result for a certified PDF with DocMDP level P=3. Form field completion and annotations are allowed after signing.
			DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS => $this->l10n->t('Document form fields or annotations were modified (allowed by DocMDP P=3)'),
			// TRANSLATORS Generic validation result for a signed PDF that was modified after signing.
			default => $this->l10n->t('Document was modified after signing'),
		};
	}

	/**
	 * Get error message for modification violation
	 *
	 * @param DocMdpLevel $level DocMDP permission level
	 * @return string Translated message
	 */
	private function getViolationMessage(DocMdpLevel $level): string {
		return match ($level) {
			// TRANSLATORS Validation error for a certified PDF with DocMDP level P=1, which does not allow any change after signing.
			DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED => $this->l10n->t('Invalid: Document was modified after signing (DocMDP violation - no changes allowed)'),
			// TRANSLATORS Validation error for a certified PDF with DocMDP level P=2. Only form field completion is allowed after signing.
			DocMdpLevel::CERTIFIED_FORM_FILLING => $this->l10n->t('Invalid: Document was modified after signing (DocMDP P=2 only allows form field changes)'),
			// TRANSLATORS Validation error for a certified PDF with DocMDP level P=3. Only form field completion and annotations are allowed after signing.
			DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS => $this->l10n->t('Invalid: Document was modified after signing (DocMDP P=3 only allows form fields and annotations)'),
			// TRANSLATORS Generic validation error for a signed PDF modified in a way that violates DocMDP (document modification policy) certification rules.
			default => $this->l10n->t('Invalid: Document was modified after signing (DocMDP violation)'),
		};
	}

}
