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
	->withRules([
		\Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector::class,
	])
	->withAttributesSets(phpunit: true)
	->withSets([
		NextcloudSets::NEXTCLOUD_30,
	])
	->withPreparedSets(deadCode: true, privatization: true, typeDeclarations: true, phpunitCodeQuality: true)
	// CodeQuality
	->withRules([
		\Rector\CodeQuality\Rector\Class_\ConvertStaticToSelfRector::class,
		\Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector::class,
		\Rector\CodeQuality\Rector\FuncCall\SingleInArrayToCompareRector::class,
		\Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector::class,
		\Rector\CodeQuality\Rector\Identical\StrlenZeroToIdenticalEmptyStringRector::class,
		\Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector::class,
		\Rector\CodeQuality\Rector\If_\ConsecutiveNullCompareReturnsToNullCoalesceQueueRector::class,
		\Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector::class,
		\Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector::class,
	])
	// CodingStyle
	->withRules([
		\Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector::class,
		\Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector::class,
		\Rector\CodingStyle\Rector\FuncCall\StrictInArrayRector::class,
		\Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector::class,
	])
	// EarlyReturn
	->withRules([
		\Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector::class,
	])
	// Instanceof
	->withRules([
		\Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector::class,
	])
	// TypeDeclaration
	->withRules([
		\Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector::class,
	])
	// PHPUnit
	->withRules([
		\Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\ClassMethod\ExpressionCreateMockToCreateStubRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\Class_\PropertyCreateMockToCreateStubRector::class,
		\Rector\PHPUnit\PHPUnit60\Rector\MethodCall\GetMockBuilderGetMockToCreateMockRector::class,
		\Rector\PHPUnit\PHPUnit90\Rector\MethodCall\AssertRegExpRector::class,
	])
	// Nextcloud
	->withRules([
		\Nextcloud\Rector\Rector\OrderBySortDirectionRector::class,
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
		// openssl_x509_parse() returns false on failure
		\Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector::class => [
			__DIR__ . '/lib/Handler/CertificateEngine/AEngineHandler.php',
			// the callback gets a string for the uuid and an array for the signers
			__DIR__ . '/tests/php/Unit/Service/FooterServiceTest.php',
		],
		// the unit tests call run() directly
		\Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector::class => [
			__DIR__ . '/lib/BackgroundJob',
		],
		// coding style choices, kept as they are
		\Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\DataProviderArrayItemsNewLinedRector::class,
		// mocks kept in named variables
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\BareCreateMockAssignToDirectUseRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector::class,
		// mock types kept as they are
		\Rector\TypeDeclaration\Rector\Class_\TypedPropertyFromCreateMockAssignRector::class,
		\Rector\TypeDeclaration\Rector\Class_\ReturnTypeFromMockObjectRector::class,
		// nullable mocks, the check would name MockObject
		\Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector::class => [
			__DIR__ . '/tests/php/Unit/Controller/IdDocsRejectionControllerTest.php',
			__DIR__ . '/tests/php/Unit/Service/File/AccountSettingsProviderTest.php',
		],
	]);
