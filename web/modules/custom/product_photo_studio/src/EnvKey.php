<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio;

/**
 * Reads API keys from PHP env, web container env, or settings.php.
 */
final class EnvKey {

  /**
   * Resolves an environment variable value across DDEV/PHP boundaries.
   */
  public static function get(string $name): ?string {
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
      return $value;
    }
    // DDEV web_environment values reach the container but not always PHP-FPM.
    if (is_readable('/proc/1/environ')) {
      $env = file_get_contents('/proc/1/environ') ?: '';
      foreach (explode("\0", $env) as $entry) {
        if ($entry !== '' && str_starts_with($entry, $name . '=')) {
          $value = substr($entry, strlen($name) + 1);
          return $value === '' ? NULL : $value;
        }
      }
    }
    return NULL;
  }

}
