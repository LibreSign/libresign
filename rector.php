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
	// Load the real PHPUnit from its vendor-bin; Rector's own TestCase stub has no setUp() or tearDown()
	->withBootstrapFiles([
		__DIR__ . '/vendor-bin/phpunit/vendor/autoload.php',
	])
	// Nextcloud
	->withRules([
		\Nextcloud\Rector\Rector\ReplaceFetchAllMethodCallRector::class,
	])
	->withPhpSets(php83: true)
	->withAttributesSets(phpunit: true)
	->withSets([
		NextcloudSets::NEXTCLOUD_30,
	])
	->withPreparedSets(deadCode: true, codeQuality: true, privatization: true, typeDeclarations: true, phpunitCodeQuality: true)
	// CodingStyle
	->withRules([
		\Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector::class,
		\Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector::class,
		\Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector::class,
	])
	// PHPUnit
	->withRules([
		\Rector\PHPUnit\PHPUnit90\Rector\MethodCall\AssertRegExpRector::class,
	])
	// Nextcloud
	->withRules([
		\Nextcloud\Rector\Rector\OrderBySortDirectionRector::class,
	])
	// Symfony
	->withRules([
		\Rector\Symfony\Symfony51\Rector\ClassMethod\CommandConstantReturnCodeRector::class,
		\Rector\Symfony\Symfony61\Rector\Class_\CommandConfigureToAttributeRector::class,
	])
	->withSkip([
		ReadOnlyPropertyRector::class,
		// the previous exception can carry secrets, added case by case
		\Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector::class,
		__DIR__ . '/lib/Vendor',
		// entity properties are read and written by the magic accessors of Entity
		\Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector::class => [
			__DIR__ . '/lib/Db',
		],
		// test doubles, their methods are called by name or read by reflection
		\Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector::class => [
			__DIR__ . '/tests/php/Unit/Middleware/InjectionMiddlewareTest.php',
			__DIR__ . '/tests/php/Unit/Service/File/FileListServiceTest.php',
			__DIR__ . '/tests/php/Unit/Service/IdentifyMethod/SignatureMethod/TokenServiceTest.php',
			__DIR__ . '/tests/php/Unit/Service/TwofactorGatewayServiceTest.php',
		],
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector::class => [
			__DIR__ . '/tests/php/Unit/Service/IdentifyMethod/SignatureMethod/TokenServiceTest.php',
			__DIR__ . '/tests/php/Unit/Service/TwofactorGatewayServiceTest.php',
		],
		// guards the next edit of the checksum constants
		\Rector\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector::class => [
			__DIR__ . '/lib/Service/Install/DependencyReleaseChecksums.php',
		],
		// the unit tests call run() directly
		\Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector::class => [
			__DIR__ . '/lib/BackgroundJob',
		],
		// coding style choices, kept as they are
		\Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\DataProviderArrayItemsNewLinedRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector::class,
		// mock types kept as they are
		\Rector\TypeDeclaration\Rector\Class_\TypedPropertyFromCreateMockAssignRector::class,
	]);
