<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Controller\Attribute;

use Attribute;

/**
 * Describes a file uploaded with a multipart/form-data request.
 *
 * This attribute has no runtime behavior. It exists only for the OpenAPI
 * extractor, which reads it by its short name `RequestFile` and uses it to
 * override what it detects from IRequest::getUploadedFile(). Keep the
 * arguments literal, because the extractor reads them from the source code.
 *
 * TODO: Remove this class when the attribute is available in OCP and use the
 * OCP one instead.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequestFile {
	/**
	 * @param string $requestKey Key used to read the file with IRequest::getUploadedFile()
	 * @param string|null $fieldName Multipart field name when it differs from the key. Defaults to `$requestKey[]` when `$multiple` is true.
	 * @param bool $multiple Whether the endpoint accepts several files in the field
	 * @param bool $required Whether the endpoint rejects requests without the file
	 * @param bool $indirect Whether the file is read outside of the controller method
	 */
	public function __construct(
		public readonly string $requestKey,
		public readonly ?string $fieldName = null,
		public readonly bool $multiple = false,
		public readonly bool $required = false,
		public readonly bool $indirect = false,
	) {
	}
}
