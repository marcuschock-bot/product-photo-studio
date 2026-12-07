<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Functional;

use Drupal\commerce_store\Entity\Store;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Tests the Product Studio workflow on the single-variation product form.
 *
 * Provider simulation is enabled only on this isolated test site. No API keys
 * are read and no external service is contacted.
 *
 * @group product_photo_studio
 */
final class CommerceProductStudioWorkflowTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  protected static $modules = [
    'system',
    'block',
    'field',
    'media',
    'image',
    'commerce',
    'commerce_price',
    'commerce_store',
    'commerce_product',
  ];

  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Create the image media bundle and its real source field BEFORE
    // product_photo_studio is installed; its install hook depends on both.
    $this->createMediaType('image', [
      'id' => 'image',
      'label' => 'Image',
    ]);

    // Install the module only after the media bundle exists, so the installer
    // itself provisions studio_single and field_studio_images. Creating the
    // type inside the test would mask a broken installer.
    \Drupal::service('module_installer')->install(['product_photo_studio']);

    // The store is required before Commerce allows product creation.
    $this->container->get('commerce_price.currency_importer')->import('MYR');
    $store = Store::create([
      'type' => 'online',
      'name' => 'Test Store',
      'mail' => 'store@example.com',
      'default_currency' => 'MYR',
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

    // Provider settings point nowhere real; test mode bypasses all calls.
    // TEST_IMAGE_KEY is set for the isolated test web server process by the
    // test bootstrap (putenv in classBeforeTests / phpunit.xml); here it only
    // needs the config to name it.
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('image_base_url', 'https://test.invalid/v1')
      ->set('image_model', 'test')
      ->set('image_key_env', 'TEST_IMAGE_KEY')
      ->save();

    // Isolated-test-site only: deterministic provider output.
    \Drupal::state()->set('product_photo_studio.test_mode', TRUE);

    // Configure one enabled category and simulate a confident match so the
    // Commerce regression exercises the real saved-prompt routing path.
    \Drupal::entityTypeManager()->getStorage('product_studio_prompt_profile')->create([
      'id' => 'studio_test',
      'label' => 'Studio Test Category',
      'recognitionDescription' => 'Any product photographed for this test.',
      'prompt' => "Use a neutral studio background.\nPreserve the product's shape, colors, and details.",
      'enabled' => TRUE,
    ])->save();
    \Drupal::state()->set('product_photo_studio.test_recognition', [
      'status' => 'match',
      'profile_id' => 'studio_test',
    ]);

    $account = $this->drupalCreateUser([
      'access administration pages',
      'access commerce administration pages',
      'view commerce_store',
      'create studio_single commerce_product',
      'update own studio_single commerce_product',
      'access content',
      'use product photo studio',
      'review product photo studio results',
    ]);
    $this->drupalLogin($account);
  }

  /**
   * Tests the full Add Product workflow with two distinct uploads.
   */
  public function testCreateProductWithStudioPhotos(): void {
    // Assert the installer created the single-variation product type and its
    // widget/fields, rather than creating them here.
    $productType = \Drupal::entityTypeManager()
      ->getStorage('commerce_product_type')
      ->load('studio_single');
    $this->assertNotNull($productType);
    $this->assertFalse($productType->allowsMultipleVariations());

    $formDisplay = \Drupal::service('entity_display.repository')
      ->getFormDisplay('commerce_product', 'studio_single', 'default');
    $variationComponent = $formDisplay->getComponent('variations');
    $this->assertSame('commerce_product_single_variation', $variationComponent['type']);

    $this->assertNotNull(\Drupal\field\Entity\FieldConfig::loadByName(
      'commerce_product', 'studio_single', 'field_studio_images'
    ));

    // 1. Load the real single-variation Commerce add-product form.
    $this->drupalGet('/product/add/studio_single');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Product Studio Photo');

    $page = $this->getSession()->getPage();
    $page->fillField('title[0][value]', 'Studio Test Product');
    $page->fillField('variations[entity][sku][0][value]', 'STUDIO-TEST-001');
    $page->fillField('variations[entity][price][0][number]', '123.45');
    if ($currency = $page->find('css', 'select[name="variations[entity][price][0][currency_code]"]')) {
      $currency->selectOption('MYR');
    }

    // Upload two distinct, explicitly-known reference photos.
    $photoOne = DRUPAL_ROOT . '/core/tests/fixtures/files/image-1.png';
    $photoTwo = DRUPAL_ROOT . '/core/tests/fixtures/files/image-test.png';
    $this->assertFileExists($photoOne);
    $this->assertFileExists($photoTwo);
    $this->assertNotSame($photoOne, $photoTwo);

    $page->findField('files[product_photo_studio_photos][]')->attachFile($photoOne);
    $page->pressButton('Upload');
    $page = $this->getSession()->getPage();
    $page->findField('files[product_photo_studio_photos][]')->attachFile($photoTwo);
    $page->pressButton('Upload');

    // BrowserKit-compatible preview assertions: both preview <img> elements
    // exist, are distinct, and are paired with the correct upload in order.
    // Compare each src against the URL Drupal generates for the actual file
    // entity (relative vs absolute, query string preserved).
    $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
    $previews = $page->findAll('css', 'img.product-photo-studio-uploaded-preview');
    $this->assertCount(2, $previews);

    // Load the file entities by the fixture order the merchant submitted.
    $uploadUrls = [];
    foreach ([$photoOne, $photoTwo] as $fixturePath) {
      // The widget stored real FIDs; recover them by matching the fixture
      // filename against the file storage of this isolated test site.
      $basename = basename($fixturePath);
      $files = $fileStorage->loadByProperties(['filename' => $basename]);
      $this->assertNotEmpty($files, "No file entity found for uploaded fixture {$basename}.");
      $file = reset($files);
      $uploadUrls[] = $file->createFileUrl(FALSE);
    }

    $sources = [];
    foreach ($previews as $index => $preview) {
      $src = (string) $preview->getAttribute('src');
      $this->assertNotSame('', $src);
      $sources[] = $src;

      $expected = $uploadUrls[$index];
      // Drupal may render the URL relative or absolute; normalize both to
      // paths for comparison while keeping the query string.
      $actualPath = self::urlToComparablePath($src);
      $expectedPath = self::urlToComparablePath($expected);
      $this->assertSame(
        $expectedPath,
        $actualPath,
        sprintf('Preview %d must reference the uploaded file entity URL.', $index)
      );
    }
    $this->assertCount(2, array_unique($sources));

    // 2. Generate: rebuild must preserve unsaved values.
    $page->pressButton('Generate studio photos');
    $this->assertSession()->fieldValueEquals('field_studio_description[0][value]', 'A sample product description.');
    $page->fillField('field_studio_description[0][value]', 'Edited listing description.');
    $this->assertSession()->pageTextContains('Original');
    $this->assertSession()->pageTextContains('Studio result');
    $this->assertSession()->pageTextContains('Use on listing');

    // The product AND the inline variation must both remain unsaved before
    // Commerce's Save. Generate must not persist the variation out from
    // under the product, which would later cause a duplicate-SKU error.
    $productStorage = \Drupal::entityTypeManager()->getStorage('commerce_product');
    $productStorage->resetCache();
    $this->assertSame(0, (int) $productStorage->getQuery()->accessCheck(FALSE)->count()->execute());
    $variationStorage = \Drupal::entityTypeManager()->getStorage('commerce_product_variation');
    $variationStorage->resetCache();
    $this->assertSame(0, (int) $variationStorage->getQuery()->accessCheck(FALSE)->count()->execute());

    // All three entered values must survive the rebuild.
    $this->assertSession()->fieldValueEquals('title[0][value]', 'Studio Test Product');
    $this->assertSession()->fieldValueEquals('variations[entity][sku][0][value]', 'STUDIO-TEST-001');
    $this->assertSession()->fieldValueEquals('variations[entity][price][0][number]', '123.45');

    // Exactly two result comparisons must appear, each with its own pair.
    $this->assertSame(2, $this->countStudioResultRows());
    $this->assertCount(2, $page->findAll('css', '.product-photo-studio-comparison .product-photo-studio-image--original .product-photo-studio-img'));
    $this->assertCount(2, $page->findAll('css', '.product-photo-studio-comparison .product-photo-studio-image--result .product-photo-studio-img'));

    // 3. Both checkboxes default checked; uncheck the FIRST card only.
    $comparisons = $page->findAll('css', '.product-photo-studio-comparison');
    $this->assertCount(2, $comparisons);
    $firstCheckbox = $comparisons[0]->find('css', 'input.product-photo-studio-use[type="checkbox"]');
    $this->assertNotNull($firstCheckbox);
    $firstCheckbox->uncheck();

    // Save as unpublished.
    $page->uncheckField('status[value]');
    $page->pressButton('Save');

    // 4. Reload the actual saved product and verify everything.
    $productStorage->resetCache();
    $variationStorage->resetCache();
    $productIds = $productStorage->getQuery()->accessCheck(FALSE)->execute();
    $this->assertCount(1, $productIds);
    $this->assertSame(1, (int) $variationStorage->getQuery()->accessCheck(FALSE)->count()->execute());
    /** @var \Drupal\commerce_product\Entity\ProductInterface $product */
    $product = $productStorage->load(reset($productIds));

    $this->assertSame('Edited listing description.', $product->get('field_studio_description')->value);
    $this->assertSame('Studio Test Product', $product->getTitle());
    $this->assertFalse((bool) $product->isPublished());

    $variation = $product->getVariations()[0];
    $this->assertSame('STUDIO-TEST-001', $variation->getSku());
    $this->assertTrue(
      $variation->getPrice()->equals(new \Drupal\commerce_price\Price('123.45', 'MYR'))
    );

    $fieldValues = $product->get('field_studio_images')->getValue();
    $this->assertCount(1, $fieldValues);

    // The selected media must be the SECOND result row.
    $resultIds = \Drupal::state()->get('product_photo_studio_test_last_results', []);
    $this->assertCount(2, $resultIds);
    $secondResultMediaId = (int) end($resultIds);
    $firstMediaId = (int) reset($resultIds);
    $this->assertSame($secondResultMediaId, (int) $fieldValues[0]['target_id']);

    // 5. Selected media published; unchecked media stays an unpublished draft.
    $mediaStorage = \Drupal::entityTypeManager()->getStorage('media');
    $selectedMedia = $mediaStorage->load($secondResultMediaId);
    $this->assertTrue($selectedMedia->isPublished());
    $uncheckedMedia = $mediaStorage->load($firstMediaId);
    $this->assertFalse($uncheckedMedia->isPublished());

    // The unchecked draft must appear in the review queue. The verified HTML
    // renders a flat checkbox named "approve" whose value is the media ID.
    $this->drupalGet('/admin/content/product-studio/reviews');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists(
      'css',
      '.studio-review-item input[name="approve"][value="' . $firstMediaId . '"]'
    );
  }

  /**
   * Counts studio result comparison cards.
   */
  private function countStudioResultRows(): int {
    return count($this->getSession()->getPage()->findAll('css', '.product-photo-studio-comparison'));
  }

  /**
   * Normalizes a file URL for comparison, preserving the query string.
   */
  private static function urlToComparablePath(string $url): string {
    $parsed = parse_url($url);
    $path = $parsed['path'] ?? '';
    $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
    // Strip a leading base path (e.g. DDEV docroot subpath) so relative and
    // absolute URLs compare equal.
    $path = preg_replace('#^/(?:[^/]+/)?(?:system/files|sites/default/files|sites/default/files/temporary)#', '/sites/default/files', $path) ?? $path;
    return $path . $query;
  }

}
