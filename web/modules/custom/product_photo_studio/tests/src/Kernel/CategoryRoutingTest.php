<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Kernel;

use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\product_photo_studio\Entity\PromptProfile;
use Drupal\product_photo_studio\Form\CommerceProductStudioFormHandler;
use Drupal\product_photo_studio\Service\ImageProvider;
use Drupal\Core\Form\FormStateInterface;

/**
 * Tests category recognition routing and saved-prompt dispatch.
 *
 * @group product_photo_studio
 */
final class CategoryRoutingTest extends CommerceKernelTestBase {

  use MediaTypeCreationTrait;

  protected static $modules = ['file', 'media', 'image', 'commerce_product', 'product_photo_studio'];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');
    // CommerceKernelTestBase already installs the commerce_store schema.

    // The image media bundle and its real source field are required by the
    // module's media-saving pipeline.
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);

    \Drupal::service('module_installer')->install(['product_photo_studio']);
    \Drupal::state()->set('product_photo_studio.test_mode', TRUE);
    putenv('TEST_IMAGE_KEY=test-placeholder');
    \Drupal::configFactory()->getEditable('product_photo_studio.settings')
      ->set('image_key_env', 'TEST_IMAGE_KEY')
      ->save();
  }

  private function createProfile(string $id, string $label, string $prompt, bool $enabled = TRUE): PromptProfile {
    $profile = PromptProfile::create([
      'id' => $id,
      'label' => $label,
      'recognitionDescription' => 'Test description for ' . $label,
      'prompt' => $prompt,
      'enabled' => $enabled,
    ]);
    $profile->save();
    return $profile;
  }

  public function testFurnitureStoreRouting(): void {
    $sofaPrompt = "Use a warm gray studio background.\nPreserve the sofa's upholstery color, seams, legs, and camera angle.";
    $mattressPrompt = "Use a pure white studio background.\nPreserve the mattress quilting and side stitching.\nKeep the mattress depth unchanged.";

    $this->createProfile('sofas', 'Sofas', $sofaPrompt);
    $this->createProfile('mattresses', 'Mattresses', $mattressPrompt);

    // Simulate a sofa match.
    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'match', 'profile_id' => 'sofas']);

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      'product_photo_studio_test_furniture_type' => 'sofa',
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturn('');

    $files = [$this->createFile(240), $this->createFile(80)];
    $this->invokeGenerate($handler, $formState, $files);

    $requests = \Drupal::state()->get('product_photo_studio_test_last_requests', []);
    $this->assertCount(2, $requests);
    foreach ($requests as $index => $request) {
      $this->assertStringContainsString($sofaPrompt, $request['prompt']);
      $this->assertStringNotContainsString($mattressPrompt, $request['prompt']);
      // Each request must carry its own fixture's exact bytes, in order.
      $fixtureBytes = (string) file_get_contents($files[$index]->getFileUri());
      $this->assertSame($fixtureBytes, $request['source_bytes']);
    }
    // The two fixtures must be visibly different, so a swap is detectable.
    $this->assertNotSame(
      (string) file_get_contents($files[0]->getFileUri()),
      (string) file_get_contents($files[1]->getFileUri())
    );

    // Edit only Sofas' prompt; next batch uses the revision immediately.
    $revised = "Use a soft black studio background.\nPreserve the sofa's arm shape and leg finish.";
    $sofa = PromptProfile::load('sofas');
    $sofa->setPrompt($revised);
    $sofa->save();

    \Drupal::state()->set('product_photo_studio_test_last_requests', []);
    $this->invokeGenerate($handler, $formState, [$this->createFile()]);

    $prompts = array_column(\Drupal::state()->get('product_photo_studio_test_last_requests', []), 'prompt');
    $this->assertCount(1, $prompts);
    $this->assertStringContainsString($revised, $prompts[0]);
    $this->assertStringNotContainsString($sofaPrompt, $prompts[0]);

    // Mattresses retains its own prompt.
    $this->assertSame($mattressPrompt, PromptProfile::load('mattresses')->getPrompt());
  }

  public function testSeparateMerchantRouting(): void {
    $bootPrompt = "Use a warm brown studio backdrop.\nPreserve the leather grain, stitching, and sole shape.";

    $this->createProfile('running_shoes', 'Running Shoes', "Use a pure white studio background.\nPreserve the mesh upper and sole tread.");
    $this->createProfile('leather_boots', 'Leather Boots', $bootPrompt);

    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'match', 'profile_id' => 'leather_boots']);

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      'product_photo_studio_test_furniture_type' => 'other',
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturn('');

    $bootFile = $this->createFile();
    $this->invokeGenerate($handler, $formState, [$bootFile]);

    $requests = \Drupal::state()->get('product_photo_studio_test_last_requests', []);
    $this->assertCount(1, $requests);
    $this->assertStringContainsString($bootPrompt, $requests[0]['prompt']);

    // The captured request must carry exactly this fixture's bytes.
    $bootBytes = (string) file_get_contents($bootFile->getFileUri());
    $this->assertSame($bootBytes, $requests[0]['source_bytes']);

    // No furniture-specific requirements may leak into an unrelated product.
    $this->assertStringNotContainsStringIgnoringCase('upholster', $requests[0]['prompt']);
    $this->assertStringNotContainsStringIgnoringCase('mattress', $requests[0]['prompt']);
    $this->assertStringNotContainsStringIgnoringCase('200mm', $requests[0]['prompt']);
  }

  public function testUncertaintyCasesMakeZeroEditRequests(): void {
    $this->createProfile('sofas', 'Sofas', 'Sofa prompt');

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');

    $cases = [
      ['status' => 'conflict'],
      ['status' => 'error', 'reason' => 'Recognition API failed.'],
      ['status' => 'no_clear_match'],
    ];
    foreach ($cases as $decision) {
      \Drupal::state()->set('product_photo_studio.test_recognition', $decision);
      \Drupal::state()->set('product_photo_studio_test_last_requests', []);

      $formState = $this->createMock(FormStateInterface::class);
      $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
        'product_photo_studio_recognized' => NULL,
        'product_photo_studio_results' => [],
        default => NULL,
      });
      $formState->method('set')->willReturnCallback(function ($key, $value): void {});
      $formState->method('getValue')->willReturn('');

      $this->invokeGenerate($handler, $formState, [$this->createFile()]);
      $this->assertSame([], \Drupal::state()->get('product_photo_studio_test_last_requests', []));
    }
  }

  public function testUnknownAndDisabledIdsFallBack(): void {
    $this->createProfile('valid', 'Valid', 'Valid prompt');

    // Unknown ID: server-side validation rejects it.
    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'match', 'profile_id' => 'does_not_exist']);
    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturn('');

    \Drupal::state()->set('product_photo_studio_test_last_requests', []);
    $this->invokeGenerate($handler, $formState, [$this->createFile()]);
    $this->assertSame([], \Drupal::state()->get('product_photo_studio_test_last_requests', []));

    // Disabled profile cannot be used even if the classifier returns it.
    $disabled = $this->createProfile('disabled', 'Disabled', 'Disabled prompt', FALSE);
    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'match', 'profile_id' => 'disabled']);
    \Drupal::state()->set('product_photo_studio_test_last_requests', []);
    $this->invokeGenerate($handler, $formState, [$this->createFile()]);
    $this->assertSame([], \Drupal::state()->get('product_photo_studio_test_last_requests', []));
  }

  public function testDefaultFallback(): void {
    $defaultPrompt = "Use a neutral studio background.\nDefault treatment.";
    $this->createProfile('default_profile', 'Default Profile', $defaultPrompt);
    \Drupal::configFactory()->getEditable('product_photo_studio.prompt_settings')
      ->set('default_profile_id', 'default_profile')
      ->save();

    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'no_clear_match']);
    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturn('');

    $this->invokeGenerate($handler, $formState, [$this->createFile()]);

    $requests = \Drupal::state()->get('product_photo_studio_test_last_requests', []);
    $this->assertCount(1, $requests);
    $this->assertStringContainsString($defaultPrompt, $requests[0]['prompt']);
  }

  private function createFile(int $shade = 240): \Drupal\file\FileInterface {
    // Write a real PNG fixture (>= 100 bytes) for the media saver. The shade
    // makes fixtures visibly different within one batch so a swapped photo
    // fails the byte-for-byte request comparison.
    $im = imagecreatetruecolor(64, 64);
    imagefill($im, 0, 0, imagecolorallocate($im, $shade, $shade, $shade));
    ob_start();
    imagepng($im, NULL, 6);
    $data = (string) ob_get_clean();
    imagedestroy($im);

    $uri = 'public://test-image-' . $this->randomMachineName() . '.png';
    file_put_contents($uri, $data);
    $file = \Drupal::entityTypeManager()->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Replaces the editor request in test mode and captures the real prompt.
   */
  public function testOutboundRequestCapture(): void {
    $prompt = "Test outbound capture.\nLine two.";
    $this->createProfile('capture', 'Capture', $prompt);
    \Drupal::state()->set('product_photo_studio.test_recognition', ['status' => 'match', 'profile_id' => 'capture']);

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $formState = $this->createMock(FormStateInterface::class);
    $formState->method('get')->willReturnCallback(fn($key) => match ($key) {
      'product_photo_studio_recognized' => NULL,
      'product_photo_studio_results' => [],
      default => NULL,
    });
    $formState->method('set')->willReturnCallback(function ($key, $value): void {});
    $formState->method('getValue')->willReturn('');

    $file = $this->createFile();
    $this->invokeGenerate($handler, $formState, [$file]);

    $requests = \Drupal::state()->get('product_photo_studio_test_last_requests', []);
    $this->assertCount(1, $requests);
    // The captured prompt must contain the merchant's saved text plus the
    // generic fidelity spec, proving the real request was built.
    $this->assertStringContainsString($prompt, $requests[0]['prompt']);
    $this->assertStringContainsString('PRODUCT FIDELITY', $requests[0]['prompt']);
    // The exact fixture bytes must reach the editor, proving no photo swap.
    $fixtureBytes = (string) file_get_contents($file->getFileUri());
    $this->assertSame($fixtureBytes, $requests[0]['source_bytes']);
  }

  private function invokeGenerate(CommerceProductStudioFormHandler $handler, FormStateInterface $formState, array $files): void {
    $fids = array_map(static fn($file) => (int) $file->id(), $files);
    $submitted = [
      'product_photo_studio' => [
        'photos' => $fids,
        'manual_profile_id' => '',
      ],
    ];
    $withValues = $this->createMock(FormStateInterface::class);
    $withValues->method('get')->willReturnCallback(fn($key) => $formState->get($key));
    $withValues->method('set')->willReturnCallback(function ($key, $value) use ($formState): void {
      $formState->set($key, $value);
    });
    $withValues->method('getValue')->willReturnCallback(
      fn($key, $default = NULL) => $key === ['product_photo_studio', 'photos']
        ? $submitted['product_photo_studio']['photos']
        : (is_array($key) ? ($submitted[$key[0]][$key[1]] ?? $default) : ($submitted[$key] ?? $default))
    );
    $withValues->method('getUserInput')->willReturn([]);

    $reflection = new \ReflectionMethod($handler, 'generateAndStore');
    $reflection->setAccessible(TRUE);
    $reflection->invoke($handler, $withValues);
  }


}
