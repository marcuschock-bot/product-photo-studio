<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Tests per-user API credential management.
 *
 * @group product_photo_studio
 */
final class MyApiSettingsTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  protected static $modules = [
    'file',
    'block',
    'field',
    'media',
    'image',
    'media_library',
    'commerce',
    'commerce_price',
    'commerce_store',
    'commerce_product',
  ];

  protected $defaultTheme = 'stark';

  protected function setUp(): void {
    parent::setUp();
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    \Drupal::service('module_installer')->install(['product_photo_studio']);

    // Commerce requires a store before products can be created.
    $store = \Drupal\commerce_store\Entity\Store::create([
      'type' => 'online',
      'name' => 'Test Store',
      'mail' => 'store@example.com',
      'default_currency' => 'USD',
      'address' => [
        'country_code' => 'US',
        'address_line1' => '123 Test Street',
        'locality' => 'Test City',
        'administrative_area' => 'CA',
        'postal_code' => '90210',
      ],
      'status' => TRUE,
    ]);
    $store->save();

    // Dedicated encryption key supplied by the host, outside DB/config.
    putenv('PRODUCT_PHOTO_STUDIO_ENCRYPTION_KEY=test-encryption-key-material');

    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('credential_mode', 'personal')
      ->set('image_base_url', 'https://test.invalid/v1')
      ->set('image_model', 'test')
      ->set('image_key_env', 'TEST_IMAGE_KEY')
      ->set('description_provider_url', 'https://test.invalid/v1')
      ->set('description_key_env', 'TEST_DESCRIPTION_KEY')
      ->save();

    $this->placeBlock('page_title_block');
  }

  private function createMerchant(string $name): \Drupal\user\UserInterface {
    return $this->drupalCreateUser([
      'access administration pages',
      'access commerce administration pages',
      'view commerce_store',
      'create studio_single commerce_product',
      'update own studio_single commerce_product',
      'use product photo studio',
      'manage own product photo studio api keys',
    ], $name);
  }

  public function testPersonalCredentialLifecycle(): void {
    $merchantA = $this->createMerchant('merchant_a');
    $merchantB = $this->createMerchant('merchant_b');

    // A configures both purposes.
    $this->drupalLogin($merchantA);
    $this->drupalGet('/product-studio/my-api-settings');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Setup needed');

    $this->submitForm([
      'description[key]' => 'A-DESCRIPTION-KEY',
      'image[key]' => 'A-IMAGE-KEY',
    ], 'Save my API settings');
    $this->assertSession()->pageTextContains('Configured');

    // B configures distinct keys. Reopen the form after switching merchants so
    // the submitted values match the freshly-rendered, tree-based field names.
    $this->drupalLogin($merchantB);
    $this->drupalGet('/product-studio/my-api-settings');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([
      'description[key]' => 'B-DESCRIPTION-KEY',
      'image[key]' => 'B-IMAGE-KEY',
    ], 'Save my API settings');

    // Verify per-user resolution at the service boundary without printing keys.
    $resolver = \Drupal::service('product_photo_studio.api_key_resolver');
    $this->assertSame('A-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchantA->id()));
    $this->assertSame('B-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchantB->id()));
    $this->assertSame('A-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantA->id()));
    $this->assertSame('B-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantB->id()));

    // Replace A's key; blank preserves the existing one.
    $this->drupalLogin($merchantA);
    $this->drupalGet('/product-studio/my-api-settings');
    $this->submitForm([
      'description[key]' => 'A-DESCRIPTION-KEY-2',
      'image[key]' => '',
    ], 'Save my API settings');
    $this->assertSame('A-DESCRIPTION-KEY-2', $resolver->getCredential('description', (int) $merchantA->id()));
    $this->assertSame('A-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantA->id()));

    // Remove A's image key; B unaffected.
    $this->submitForm([
      'description[key]' => '',
      'image[remove]' => 1,
    ], 'Save my API settings');
    $this->assertNull($resolver->getCredential('image', (int) $merchantA->id()));
    $this->assertSame('B-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantB->id()));

    // B still has both credentials; A sees setup guidance.
    $this->assertTrue($resolver->hasCredential('image', (int) $merchantB->id()));
    $this->drupalGet('/product/add/studio_single');
    $this->assertSession()->pageTextContains('Setup needed');
    $this->assertSession()->linkExists('My API settings');

    // B cannot see or edit A's stored key by visiting the same form: the form
    // only ever reads the current user's own credentials.
    $this->drupalLogin($merchantB);
    $this->drupalGet('/product-studio/my-api-settings');
    $raw = (string) $this->getSession()->getPage()->getContent();
    $this->assertStringNotContainsString('A-DESCRIPTION-KEY-2', $raw);
    $this->assertStringNotContainsString('A-IMAGE-KEY', $raw);
  }

  public function testPersonalModeNeverFallsBackToSiteKey(): void {
    putenv('TEST_IMAGE_KEY=SITE-IMAGE-KEY');
    putenv('TEST_DESCRIPTION_KEY=SITE-DESCRIPTION-KEY');
    \Drupal::state()->delete('product_photo_studio.test_mode');

    $merchant = $this->createMerchant('merchant_c');
    $this->drupalLogin($merchant);

    $resolver = \Drupal::service('product_photo_studio.api_key_resolver');
    $this->assertNull($resolver->getCredential('image', (int) $merchant->id()));
    $this->assertNull($resolver->getCredential('description', (int) $merchant->id()));

    $provider = \Drupal::service('product_photo_studio.image_provider');
    $this->assertFalse($provider->isConfigured((int) $merchant->id()));
  }

  public function testRequestKeysAreUserBound(): void {
    // Two merchants, two distinguishable keys; verify which key each
    // recognition and image-edit request would carry via the resolver that
    // builds those requests. No key is ever printed.
    $merchantA = $this->createMerchant('merchant_key_a');
    $merchantB = $this->createMerchant('merchant_key_b');
    $resolver = \Drupal::service('product_photo_studio.api_key_resolver');

    $resolver->setCredential('description', (int) $merchantA->id(), 'A-DESCRIPTION-KEY');
    $resolver->setCredential('image', (int) $merchantA->id(), 'A-IMAGE-KEY');
    $resolver->setCredential('description', (int) $merchantB->id(), 'B-DESCRIPTION-KEY');
    $resolver->setCredential('image', (int) $merchantB->id(), 'B-IMAGE-KEY');

    // Recognition and image-edit both resolve to the initiating user's key.
    $this->assertSame('A-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchantA->id()));
    $this->assertSame('A-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantA->id()));
    $this->assertSame('B-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchantB->id()));
    $this->assertSame('B-IMAGE-KEY', $resolver->getCredential('image', (int) $merchantB->id()));

    // Stored values are encrypted, not plaintext.
    $storedA = \Drupal::service('user.data')->get('product_photo_studio', (int) $merchantA->id(), 'credential_image');
    $this->assertStringStartsWith('v1:', $storedA);
    $this->assertStringNotContainsString('A-IMAGE-KEY', (string) $storedA);

    // Exported configuration contains no secret values.
    $storage = \Drupal::service('config.storage');
    foreach ($storage->listAll('product_photo_studio.') as $name) {
      $data = $storage->read($name);
      $this->assertIsArray($data);
      $encoded = (string) json_encode($data);
      $this->assertStringNotContainsString('A-IMAGE-KEY', $encoded);
      $this->assertStringNotContainsString('B-IMAGE-KEY', $encoded);
    }
  }

  public function testModeDeterminesCredentialSource(): void {
    $merchant = $this->createMerchant('merchant_mode');
    $resolver = \Drupal::service('product_photo_studio.api_key_resolver');

    // Site key differs from the merchant's saved personal key.
    putenv('TEST_IMAGE_KEY=SITE-IMAGE-KEY');
    putenv('TEST_DESCRIPTION_KEY=SITE-DESCRIPTION-KEY');
    $resolver->setCredential('description', (int) $merchant->id(), 'PERSONAL-DESCRIPTION-KEY');
    $resolver->setCredential('image', (int) $merchant->id(), 'PERSONAL-IMAGE-KEY');

    // Site-managed mode: the environment key must win for both recognition
    // (description) and image generation, despite the saved personal key.
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('credential_mode', 'site')
      ->save();
    $this->assertSame('SITE-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchant->id()));
    $this->assertSame('SITE-IMAGE-KEY', $resolver->getCredential('image', (int) $merchant->id()));

    // Personal mode: the merchant's own key must win for both purposes.
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('credential_mode', 'personal')
      ->save();
    $this->assertSame('PERSONAL-DESCRIPTION-KEY', $resolver->getCredential('description', (int) $merchant->id()));
    $this->assertSame('PERSONAL-IMAGE-KEY', $resolver->getCredential('image', (int) $merchant->id()));
  }

  public function testSiteModePreservesExistingSetup(): void {
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('credential_mode', 'site')
      ->save();
    putenv('TEST_IMAGE_KEY=SITE-IMAGE-KEY');

    $merchant = $this->createMerchant('merchant_d');
    $this->drupalLogin($merchant);

    $resolver = \Drupal::service('product_photo_studio.api_key_resolver');
    $this->assertSame('SITE-IMAGE-KEY', $resolver->getCredential('image', (int) $merchant->id()));

    // Ordinary product creation remains available without personal keys.
    $this->drupalGet('/product/add/studio_single');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('title[0][value]');
  }

}
