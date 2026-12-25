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
	->withPhpSets(php83: true)
	->withAttributesSets(phpunit: true)
	->withSets([
		NextcloudSets::NEXTCLOUD_30,
	])
	->withTypeCoverageLevel(0)
	->withPreparedSets(deadCode: true, privatization: true)
	// CodeQuality
	->withRules([
		\Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector::class,
		\Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector::class,
		\Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector::class,
	])
	->withRules([
		\Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector::class,
	])
	// CodingStyle
	->withRules([
		\Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector::class,
		\Rector\CodingStyle\Rector\FuncCall\StrictInArrayRector::class,
		\Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector::class,
	])
	// PHPUnit
	->withRules([
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\ChangeMockObjectReturnUnionToIntersectionRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\NoSetupWithParentCallOverrideRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Class_\AddParamTypeFromDependsRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Class_\NarrowUnusedSetUpDefinedPropertyRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Class_\RemoveNeverUsedMockPropertyRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Class_\TypeWillReturnCallableArrowFunctionRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Expression\DecorateWillReturnMapWithExpectsMockRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\FuncCall\AssertFuncCallToPHPUnitAssertRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertFalseStrposToContainsRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertSameTrueFalseToAssertTrueFalseRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertTrueFalseToSpecificMethodRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\FlipAssertRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\MergeWithCallableAndWillReturnRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\NarrowIdenticalWithConsecutiveRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\RemoveExpectAnyFromMockRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\UseSpecificWillMethodRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\UseSpecificWithMethodRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\WithCallbackIdenticalToStandaloneAssertsRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\ClassMethod\ExpressionCreateMockToCreateStubRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\Class_\PropertyCreateMockToCreateStubRector::class,
		\Rector\PHPUnit\PHPUnit60\Rector\MethodCall\GetMockBuilderGetMockToCreateMockRector::class,
	])
	// TypeDeclaration
	->withRules([
		\Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector::class,
		\Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeBasedOnPHPUnitDataProviderRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanStrictReturnsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNativeCallRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNewArrayRector::class,
		\Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector::class,
		\Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector::class,
		\Rector\TypeDeclaration\Rector\FuncCall\AddArrayAnyAllClosureParamTypeRector::class,
		\Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector::class,
		\Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector::class,
		\Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector::class,
		\Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector::class,
		\Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector::class,
	])
	->withSkip([
		ReadOnlyPropertyRector::class,
		__DIR__ . '/lib/Vendor',
		// the test covers a duplicated key on purpose
		\Rector\DeadCode\Rector\Array_\RemoveDuplicatedArrayKeyRector::class => [
			__DIR__ . '/tests/php/Unit/Handler/CertificateEngine/CertificateHelperTest.php',
		],
		// @return is read by the OpenAPI extractor
		\Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector::class => [
			__DIR__ . '/lib/Controller/PageController.php',
		],
		// keeps the match arms aligned
		\Rector\DeadCode\Rector\Ternary\TernaryToBooleanOrFalseToBooleanAndRector::class => [
			__DIR__ . '/tests/php/Unit/Controller/PolicyControllerTest.php',
		],
		// entity properties are read and written by the magic accessors of Entity
		\Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector::class => [
			__DIR__ . '/lib/Db',
		],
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
		// numeric array keys are integers, the cast is needed
		\Rector\DeadCode\Rector\Cast\RecastingRemovalRector::class => [
			__DIR__ . '/lib/Service/IdentifyMethodService.php',
		],
		// Integration\TestCase reads @depends from the docblock, and PHPUnit ignores annotations of a method with attributes
		\Rector\Php80\Rector\Class_\AnnotationToAttributeRector::class => [
			__DIR__ . '/tests/php/Api/Controller/FileElementControllerTest.php',
		],
		\Rector\PHPUnit\AnnotationsToAttributes\Rector\ClassMethod\DependsAnnotationWithValueToAttributeRector::class => [
			__DIR__ . '/tests/php/Api/Controller/FileElementControllerTest.php',
		],
		\Rector\PHPUnit\AnnotationsToAttributes\Rector\Class_\AnnotationWithValueToAttributeRector::class => [
			__DIR__ . '/tests/php/Api/Controller/FileElementControllerTest.php',
		],
	]);
