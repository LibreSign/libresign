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
	// CodeQuality
	->withRules([
		\Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector::class,
		\Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector::class,
		\Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector::class,
	])
	// CodingStyle
	->withRules([
		\Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector::class,
		\Rector\CodingStyle\Rector\FuncCall\StrictInArrayRector::class,
		\Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector::class,
	])
	// DeadCode
	->withRules([
		\Rector\DeadCode\Rector\Assign\RemoveDoubleAssignRector::class,
		\Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUselessAssignFromPropertyPromotionRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector::class,
		\Rector\DeadCode\Rector\Closure\RemoveUnusedClosureVariableUseRector::class,
		\Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector::class,
		\Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector::class,
		\Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector::class,
		\Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector::class,
		\Rector\DeadCode\Rector\Stmt\RemoveNextSameValueConditionRector::class,
		\Rector\DeadCode\Rector\Stmt\RemoveUnreachableStatementRector::class,
		\Rector\DeadCode\Rector\Switch_\RemoveDuplicatedCaseInSwitchRector::class,
		\Rector\DeadCode\Rector\Ternary\RemoveUselessTernaryRector::class,
		\Rector\DeadCode\Rector\TryCatch\RemoveDeadCatchRector::class,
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
		// used by tests via reflection
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector::class => [
			__DIR__ . '/lib/Handler/CertificateEngine/CfsslHandler.php',
			__DIR__ . '/lib/Service/SignatureBackgroundService.php',
			__DIR__ . '/lib/Service/SignRequest/ProgressService.php',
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
