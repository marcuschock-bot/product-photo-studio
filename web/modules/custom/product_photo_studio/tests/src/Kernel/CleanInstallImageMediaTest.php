<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Kernel;

use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;

/**
 * Verifies the module creates the Image media type on a clean Commerce site.
 *
 * Starts with Commerce Product enabled and NO Image media type, then installs
 * Product Photo Studio and asserts the installer provisioned the bundle with
 * its configured source field.
 *
 * @group product_photo_studio
 */
final class CleanInstallImageMediaTest extends CommerceKernelTestBase {

  protected static $modules = [
    'file',
    'media',
    'image',
    'media_library',
    'commerce_product',
  ];

  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');

    // Deliberately NO createMediaType() here: this test proves the module's
    // own installer creates the bundle on a clean site.
    \Drupal::service('module_installer')->install(['product_photo_studio']);
  }

  public function testInstallerCreatesImageMediaTypeWithSourceField(): void {
    // Reload from storage; do not trust the in-memory object.
    $storage = \Drupal::entityTypeManager()->getStorage('media_type');
    $storage->resetCache(['image']);
    $mediaType = $storage->load('image');

    $this->assertNotNull($mediaType, 'The Image media type must be created by the installer.');
    $this->assertSame('image', (string) $mediaType->id());
    $this->assertSame('Image', (string) $mediaType->label());

    // The saved source plugin configuration must point at field_media_image.
    $sourceConfiguration = $mediaType->getSource()->getConfiguration();
    $this->assertSame(
      'field_media_image',
      (string) ($sourceConfiguration['source_field'] ?? ''),
      'The Image media source must be configured to use field_media_image.'
    );

    // The source field must actually exist on the bundle.
    $field = \Drupal\field\Entity\FieldConfig::loadByName('media', 'image', 'field_media_image');
    $this->assertNotNull($field);
  }

}
