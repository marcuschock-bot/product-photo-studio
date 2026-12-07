<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Kernel;

use Drupal\product_photo_studio\Form\CommerceProductStudioFormHandler;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Tests that generation follows the user's submitted upload order and keeps
 * each result bound to its own source file.
 *
 * @group product_photo_studio
 */
final class SourceAssociationTest extends CommerceKernelTestBase {

  use MediaTypeCreationTrait;

  protected static $modules = [
    'file',
    'media',
    'image',
    'commerce_product',
    'product_photo_studio',
  ];

  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');

    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    \Drupal::service('module_installer')->install(['product_photo_studio']);

    \Drupal::state()->set('product_photo_studio.test_mode', TRUE);
    putenv('TEST_IMAGE_KEY=test-placeholder');
    putenv('PRODUCT_PHOTO_STUDIO_ENCRYPTION_KEY=test-encryption-key-material');
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('image_key_env', 'TEST_IMAGE_KEY')
      ->set('credential_mode', 'site')
      ->save();
  }

  /**
   * Creates a real fixture file with distinct bytes.
   */
  private function createFixture(string $marker): \Drupal\file\FileInterface {
    $im = imagecreatetruecolor(64, 64);
    $shade = match ($marker) {
      'A' => 80,
      'B' => 160,
      default => 240,
    };
    imagefill($im, 0, 0, imagecolorallocate($im, $shade, $shade, $shade));
    ob_start();
    imagepng($im, NULL, 6);
    $data = (string) ob_get_clean();
    imagedestroy($im);

    $uri = 'public://source-order-' . strtolower($marker) . '-' . $this->randomMachineName() . '.png';
    file_put_contents($uri, $data);
    $file = \Drupal::entityTypeManager()->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Builds a form state whose submitted FID order differs from file ID order.
   */
  private function formStateForFids(array $fids): FormStateInterface {
    $submitted = [
      'product_photo_studio' => [
        'photos' => $fids,
        'manual_profile_id' => '',
      ],
    ];
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      'product_photo_studio_test_furniture_type' => 'other',
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturnCallback(
      fn($key, $default = NULL) => $key === ['product_photo_studio', 'photos']
        ? $submitted['product_photo_studio']['photos']
        : (is_array($key) ? ($submitted[$key[0]][$key[1]] ?? $default) : ($submitted[$key] ?? $default))
    );
    $formState->method('getUserInput')->willReturn([]);
    return $formState;
  }

  public function testFilesFollowSubmittedOrder(): void {
    // Create files in ID order A(1), B(2), C(3), then submit them as C, A, B.
    $fileA = $this->createFixture('A');
    $fileB = $this->createFixture('B');
    $fileC = $this->createFixture('C');
    $submittedOrder = [$fileC, $fileA, $fileB];

    $this->createSourceProfile();
    \Drupal::state()->set('product_photo_studio.test_recognition', [
      'status' => 'match',
      'profile_id' => 'source_order',
    ]);

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->formStateForFids(array_map(
      static fn($file) => (int) $file->id(),
      $submittedOrder
    ));

    $reflection = new \ReflectionMethod($handler, 'generateAndStore');
    $reflection->setAccessible(TRUE);
    $reflection->invoke($handler, $formState);

    // The real handler must emit one edit request per file, in submitted order,
    // each carrying its own fixture's exact bytes.
    $requests = \Drupal::state()->get('product_photo_studio_test_last_requests', []);
    $this->assertCount(3, $requests);
    foreach ($requests as $index => $request) {
      $fixtureBytes = (string) file_get_contents($submittedOrder[$index]->getFileUri());
      $this->assertSame($fixtureBytes, $request['source_bytes']);
    }

    // Distinct fixtures guard the guard: if they became identical, the order
    // test could pass despite a swap.
    $this->assertNotSame(
      (string) file_get_contents($fileA->getFileUri()),
      (string) file_get_contents($fileB->getFileUri())
    );
    $this->assertNotSame(
      (string) file_get_contents($fileB->getFileUri()),
      (string) file_get_contents($fileC->getFileUri())
    );
  }

  private function createSourceProfile(): void {
    \Drupal::entityTypeManager()->getStorage('product_studio_prompt_profile')->create([
      'id' => 'source_order',
      'label' => 'Source Order',
      'recognitionDescription' => 'Test category.',
      'prompt' => "Follow the submitted source order.\nPreserve each item exactly.",
      'enabled' => TRUE,
    ])->save();
  }

}
