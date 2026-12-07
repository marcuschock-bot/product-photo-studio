<?php

declare(strict_types=1);

// Load Drupal's core test bootstrap first; it defines the test framework
// traits (including MediaTypeCreationTrait) and the test environment.
require DRUPAL_ROOT . '/core/tests/bootstrap.php';

/**
 * Test bootstrap for Product Photo Studio.
 *
 * Sets the placeholder image key for the isolated test web server process.
 * Browser functional tests spawn that process before any test class runs,
 * so a putenv() inside setUp() is too late for isConfigured().
 */

putenv('TEST_IMAGE_KEY=test-placeholder-not-a-real-key');
