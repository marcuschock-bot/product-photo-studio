<?php

/**
 * @file
 * Railway demo settings. Values come from Railway environment variables.
 */

declare(strict_types=1);

$databases['default']['default'] = [
  'driver' => 'mysql',
  'host' => getenv('MYSQL_HOST') ?: '127.0.0.1',
  'port' => getenv('MYSQL_PORT') ?: '3306',
  'database' => getenv('MYSQL_DATABASE') ?: 'drupal',
  'username' => getenv('MYSQL_USER') ?: 'drupal',
  'password' => getenv('MYSQL_PASSWORD') ?: '',
  'prefix' => '',
];

$settings['hash_salt'] = getenv('DRUPAL_HASH_SALT') ?: '';
$settings['config_sync_directory'] = '/app/config/sync';

// HTTPS and trusted host for the actual Railway domain.
$settings['reverse_proxy'] = TRUE;
$settings['reverse_proxy_header'] = 'HTTP_X_FORWARDED_PROTO';
$settings['https'] = TRUE;

$railway_domain = getenv('RAILWAY_PUBLIC_DOMAIN') ?: '';
if ($railway_domain !== '') {
  $settings['trusted_host_patterns'] = [
    '^' . preg_quote($railway_domain, '/') . '$',
    '^www\.' . preg_quote($railway_domain, '/') . '$',
  ];
}

// Private and public file paths on the persistent volume.
$settings['file_public_path'] = 'sites/default/files';
$settings['file_private_path'] = '/app/private';

// Error reporting: hide details from visitors.
$config['system.logging']['error_level'] = 'hide';
