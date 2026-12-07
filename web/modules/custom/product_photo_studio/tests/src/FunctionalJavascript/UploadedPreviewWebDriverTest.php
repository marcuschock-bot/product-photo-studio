<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\FunctionalJavascript;

use Drupal\commerce_store\Entity\Store;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Verifies uploaded reference previews actually load in a real browser.
 *
 * @group product_photo_studio
 */
final class UploadedPreviewWebDriverTest extends WebDriverTestBase {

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

  private const TWO_LOADED_PREVIEWS_JS = <<<JS
    (() => {
      const previews = document.querySelectorAll('img.product-photo-studio-uploaded-preview');
      if (previews.length !== 2) {
        return false;
      }
      for (const img of previews) {
        if (!img.complete || img.naturalWidth <= 0) {
          return false;
        }
      }
      return true;
    })()
JS;

  protected function setUp(): void {
    parent::setUp();

    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    \Drupal::service('module_installer')->install(['product_photo_studio']);

    $store = Store::create([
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

    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('credential_mode', 'site')
      ->set('image_base_url', 'https://test.invalid/v1')
      ->set('image_key_env', 'TEST_IMAGE_KEY')
      ->set('description_key_env', 'TEST_DESCRIPTION_KEY')
      ->set('description_provider_url', 'https://test.invalid/v1')
      ->save();
    putenv('TEST_IMAGE_KEY=test-placeholder');
    \Drupal::state()->set('product_photo_studio.test_mode', TRUE);

    $account = $this->drupalCreateUser([
      'access administration pages',
      'access commerce administration pages',
      'view commerce_store',
      'create studio_single commerce_product',
      'update own studio_single commerce_product',
      'access content',
      'use product photo studio',
    ]);
    $this->drupalLogin($account);
  }

  public function testUploadedPreviewsLoad(): void {
    $this->drupalGet('/product/add/studio_single');
    // Selenium does not expose HTTP status codes. Confirm arrival on the
    // Add Product form by the visible heading and its file input.
    $this->assertSession()->pageTextContains('Product Studio Photo');
    $this->assertSession()->elementExists('css', 'input[type="file"][name="files[product_photo_studio_photos][]"]');

    $page = $this->getSession()->getPage();
    $photoOne = DRUPAL_ROOT . '/core/tests/fixtures/files/image-1.png';
    $photoTwo = DRUPAL_ROOT . '/core/tests/fixtures/files/image-test.png';
    $this->assertFileExists($photoOne);
    $this->assertFileExists($photoTwo);

    $page->findField('files[product_photo_studio_photos][]')->attachFile($photoOne);

    // Wait for the first upload to finish (its preview appears) before
    // attaching the second file. managed_file's AJAX auto-submit handles the
    // upload; no manual Upload click is needed in the JS driver.
    $this->assertSession()->waitForElementVisible(
      'css',
      'img.product-photo-studio-uploaded-preview'
    );
    $page = $this->getSession()->getPage();
    $page->findField('files[product_photo_studio_photos][]')->attachFile($photoTwo);

    // Wait for both preview elements to render after the second upload.
    $this->assertNotEmpty(
      $this->getSession()->wait(10000, self::TWO_LOADED_PREVIEWS_JS)
    );
    $page = $this->getSession()->getPage();
    $previews = $page->findAll('css', 'img.product-photo-studio-uploaded-preview');
    $this->assertCount(2, $previews);

    // The wait condition is pure JavaScript: exactly two previews, both
    // complete, both naturalWidth > 0. A broken or 0x0 preview fails.
    $this->assertNotEmpty(
      $this->getSession()->wait(10000, self::TWO_LOADED_PREVIEWS_JS)
    );

    // Final assertions after waiting: both complete, both naturalWidth > 0.
    $statuses = $this->getSession()->evaluateScript(
      'Array.from(document.querySelectorAll("img.product-photo-studio-uploaded-preview")).map(img => ({complete: img.complete, naturalWidth: img.naturalWidth}))'
    );
    $this->assertCount(2, $statuses);
    foreach ($statuses as $status) {
      $this->assertTrue((bool) $status['complete']);
      $this->assertGreaterThan(0, (int) $status['naturalWidth']);
    }
  }

}
