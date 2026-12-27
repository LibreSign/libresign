<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use OCA\Libresign\Exception\FileProcessingValidationException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FolderService;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class FileContentProvider {
	public function __construct(
		private IClientService $client,
		private MimeService $mimeService,
		private FolderService $folderService,
		private LoggerInterface $logger,
		private IL10N $l10n,
	) {
	}

	/**
	 * Get file content from a URL
	 *
	 * @throws \Exception if URL is invalid or content cannot be retrieved
	 */
	public function getContentFromUrl(string $url): string {
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			// TRANSLATORS Error shown when a document URL provided for signing is invalid.
			throw new FileProcessingValidationException($this->l10n->t('Invalid URL file'), 422);
		}

		try {
			$response = $this->client->newClient()->get($url);
		} catch (\Throwable $e) {
			// The URL can carry access tokens, also in the message and the trace of the exception.
			$this->logger->warning('Failed to download a document from {host}: {error} (code {code})', [
				'host' => parse_url($url, PHP_URL_HOST),
				'error' => $e::class,
				'code' => $e->getCode(),
			]);
			// TRANSLATORS Error shown when the server could not download the document from a well-formed URL, for example because the remote site is unavailable or the file does not exist.
			throw new FileProcessingValidationException($this->l10n->t('Could not download the file from this URL. Check the address or try again later.'), 422);
		}

		$content = (string)$response->getBody();

		if (!$content) {
			// TRANSLATORS Error shown when the downloaded or provided document content is empty.
			throw new FileProcessingValidationException($this->l10n->t('Empty file'), 422);
		}

		$mimetypeFromHeader = $response->getHeader('Content-Type');
		// Strip parameters like "; charset=utf-8"
		if (str_contains($mimetypeFromHeader, ';')) {
			$mimetypeFromHeader = trim(explode(';', $mimetypeFromHeader)[0]);
		}

		$mimeTypeFromContent = $this->mimeService->getMimeType($content);

		// application/octet-stream is a generic fallback — trust content detection
		if ($mimetypeFromHeader !== 'application/octet-stream' && $mimetypeFromHeader !== $mimeTypeFromContent) {
			// TRANSLATORS Error shown when a document URL provided for signing is invalid.
			throw new FileProcessingValidationException($this->l10n->t('Invalid URL file'), 422);
		}

		return $content;
	}

	/**
	 * Decode base64 content and validate MIME type
	 *
	 * @throws \Exception if MIME types don't match
	 */
	public function getContentFromBase64(string $base64): string {
		$withMime = explode(',', $base64);

		if (count($withMime) === 2) {
			$withMime[0] = explode(';', $withMime[0]);
			$withMime[0][0] = explode(':', $withMime[0][0]);
			$mimeTypeFromType = $withMime[0][0][1];

			$base64 = $withMime[1];

			$content = base64_decode($base64);
			$mimeTypeFromContent = $this->mimeService->getMimeType($content);

			if ($mimeTypeFromType !== $mimeTypeFromContent) {
				// TRANSLATORS Error shown when a document URL provided for signing is invalid.
				throw new FileProcessingValidationException($this->l10n->t('Invalid URL file'), 422);
			}

			$this->mimeService->setMimeType($mimeTypeFromContent);
		} else {
			$content = base64_decode($base64);
			$this->mimeService->getMimeType($content);
		}

		return $content;
	}

	/**
	 * Get raw file content from URL or base64 data array
	 *
	 * @param array<string, mixed> $data Data array containing 'file' with 'url' or 'base64'
	 * @return string File content
	 * @throws \Exception if data is invalid
	 */
	public function getContentFromData(array $data): string {
		if (!empty($data['file']['url'])) {
			return $this->getContentFromUrl($data['file']['url']);
		}

		if (!empty($data['file']['base64'])) {
			return $this->getContentFromBase64($data['file']['base64']);
		}

		// TRANSLATORS Error shown when creating a signature request without any document source (upload, path, URL, or file id).
		throw new FileProcessingValidationException($this->l10n->t('No file source provided'), 422);
	}

	/**
	 * Get file content from a LibreSign File entity
	 *
	 * @throws LibresignException
	 */
	public function getContentFromLibresignFile(\OCA\Libresign\Db\File $file): string {
		try {
			$nodeId = $file->getSignedNodeId();
			if (!$nodeId) {
				$nodeId = $file->getNodeId();
			}

			$fileNode = $this->folderService->getReadableNodeById($file->getUserId(), $nodeId);

			if (!$fileNode instanceof \OCP\Files\File) {
				// TRANSLATORS Error shown when the requested document cannot be found.
				throw new LibresignException($this->l10n->t('File not found'), 404);
			}

			return $fileNode->getContent();
		} catch (LibresignException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->error('Failed to get file content: ' . $e->getMessage(), [
				'fileId' => $file->getId(),
				'exception' => $e,
			]);
			// TRANSLATORS Error shown when LibreSign cannot validate the uploaded or referenced document for signing.
			throw new LibresignException($this->l10n->t('Invalid data to validate file'), 404, $e);
		}
	}
}
