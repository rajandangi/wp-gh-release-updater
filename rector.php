<?php

/**
 * Rector configuration for WP GitHub Release Updater
 */

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
  ->withPaths([
    __DIR__ . '/src',
  ])
  ->withSkip([
    __DIR__ . '/src/admin/views', // Skip template files
    // Closures cannot be unhooked with remove_action() / remove_filter()
    ArrayToFirstClassCallableRector::class,
    // Hook callbacks must tolerate unexpected values from other plugins
    StrictArrayParamDimFetchRector::class,
  ])
  // Set target PHP version
  ->withPhpVersion(PhpVersion::PHP_83)
  ->withPhpSets(php83: true)
  // Early return and instanceof rules are part of codeQuality since Rector 2
  ->withPreparedSets(
    deadCode: true,
    codeQuality: true,
    codingStyle: true,
    typeDeclarations: true,
    privatization: true,
  )
  ->withImportNames(removeUnusedImports: false)
  ->withIndent("\t", 1);
