<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Files;

use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;

trait TSimpleFile {
	/**
	 * @todo check a best solution to don't use reflection
	 */
	public function getInternalPathOfFile(ISimpleFile $node): string {
		$reflection = new \ReflectionClass($node);
		if ($reflection->hasProperty('parentFolder')) {
			$reflectionProperty = $reflection->getProperty('parentFolder');
			$folder = $reflectionProperty->getValue($node);
			return $folder->getInternalPath() . '/' . $node->getName();
		}
		if ($reflection->hasProperty('file')) {
			$reflectionProperty = $reflection->getProperty('file');
			$file = $reflectionProperty->getValue($node);
			return $file->getPath();
		}
		throw new \LogicException(sprintf('Could not get the internal path of file "%s".', $node->getName()));
	}

	/**
	 * @todo check a best solution to don't use reflection
	 */
	private function getInternalPathOfFolder(ISimpleFolder $node): string {
		$reflection = new \ReflectionClass($node);
		$reflectionProperty = $reflection->getProperty('folder');
		$folder = $reflectionProperty->getValue($node);
		return $folder->getInternalPath();
	}
}
