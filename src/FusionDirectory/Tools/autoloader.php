<?php
/**
 * PSR4 compliant autoloader
 * Copyright (C) 2023  FusionDirectory
 *
 * @param string $class The fully-qualified class name.
 */

spl_autoload_register(function ($class) {
  $class = ltrim($class, '\\');

  $prefixes = [
    'FusionDirectory\\Tools\\'      => __DIR__,
  ];

  foreach ($prefixes as $prefix => $base_dir) {
    if (strpos($class, $prefix) !== 0) {
      continue;
    }

    $relative_class = substr($class, strlen($prefix));
    $file = rtrim($base_dir, DIRECTORY_SEPARATOR)
      . DIRECTORY_SEPARATOR
      . str_replace('\\', DIRECTORY_SEPARATOR, $relative_class)
      . '.php';

    if (is_file($file)) {
      require $file;
    }

    return;
  }
});
