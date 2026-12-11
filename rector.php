<?php

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use Nextcloud\Rector\Set\NextcloudSets;
use Rector\Config\RectorConfig;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;

return RectorConfig::configure()
	->withPaths([
		__DIR__ . '/appinfo',
		__DIR__ . '/composer',
		__DIR__ . '/lib',
		__DIR__ . '/templates',
		__DIR__ . '/tests/php',
	])
	->withPhpSets(php83: true)
	->withRules([
		\Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector::class,
	])
	->withSets([
		NextcloudSets::NEXTCLOUD_30,
	])
	->withTypeCoverageLevel(0)
	->withRules([
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUselessAssignFromPropertyPromotionRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector::class,
		\Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector::class,
		\Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector::class,
		\Rector\DeadCode\Rector\Stmt\RemoveUnreachableStatementRector::class,
		\Rector\DeadCode\Rector\Closure\RemoveUnusedClosureVariableUseRector::class,
		\Rector\DeadCode\Rector\TryCatch\RemoveDeadCatchRector::class,
		\Rector\DeadCode\Rector\Assign\RemoveDoubleAssignRector::class,
		\Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector::class,
		\Rector\DeadCode\Rector\Switch_\RemoveDuplicatedCaseInSwitchRector::class,
		\Rector\DeadCode\Rector\Stmt\RemoveNextSameValueConditionRector::class,
		\Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector::class,
	])
	->withSkip([
		ReadOnlyPropertyRector::class,
		__DIR__ . '/lib/Vendor',
	]);
;
