<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Tests the merchant prompt profile management workflow.
 *
 * @group product_photo_studio
 */
final class PromptSettingsTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  protected static $modules = [
    'system',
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

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Create the image media bundle and its source field BEFORE installing
    // product_photo_studio, whose install hook depends on the bundle.
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);

    // Install the module only now that the media bundle exists.
    \Drupal::service('module_installer')->install(['product_photo_studio']);

    // Place the page blocks the assertions rely on.
    $this->placeBlock('page_title_block');
    $this->placeBlock('local_actions_block');
    $this->placeBlock('local_tasks_block');

    $admin = $this->drupalCreateUser([
      'access administration pages',
      'access commerce administration pages',
      'manage product photo studio prompt settings',
    ]);
    $this->drupalLogin($admin);
  }

  public function testPromptSettingsWorkflow(): void {
    // 1. Open from Commerce configuration and verify the empty state.
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Prompt Settings');
    $this->assertSession()->pageTextContains('Add a product category to save its studio photography prompt.');
    $this->assertSession()->linkExists('Add category');

    // 2. Create Sofas and Mattresses with different multiline prompts.
    $sofaPrompt = "Use a warm gray studio background.\nPreserve the sofa's upholstery color, seams, legs, and the camera angle of the reference photo.";
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/add');
    $this->submitForm([
      'label' => 'Sofas',
      'recognition_description' => 'Upholstered seating with a backrest and arms.',
      'prompt' => $sofaPrompt,
      'enabled' => TRUE,
    ], 'Save');

    $mattressPrompt = "Use a pure white studio background.\nPreserve the mattress quilting and side stitching.\nKeep the mattress depth unchanged.";
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/add');
    $this->submitForm([
      'label' => 'Mattresses',
      'recognition_description' => 'Rectangular padded sleeping surface without a frame.',
      'prompt' => $mattressPrompt,
      'enabled' => TRUE,
    ], 'Save');

    // Reload each and verify its own text and line breaks.
    $sofa = \Drupal::entityTypeManager()
      ->getStorage('product_studio_prompt_profile')
      ->load('sofas');
    $this->assertNotNull($sofa);
    $this->assertSame($sofaPrompt, $sofa->getPrompt());

    $mattresses = \Drupal::entityTypeManager()
      ->getStorage('product_studio_prompt_profile')
      ->load('mattresses');
    $this->assertNotNull($mattresses);
    $this->assertSame($mattressPrompt, $mattresses->getPrompt());

    $this->drupalGet($sofa->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('prompt', $sofaPrompt);

    $this->drupalGet($mattresses->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('prompt', $mattressPrompt);

    // 3. Independent edit: change only Sofas' prompt, then verify both forms.
    $newSofaPrompt = "Use a soft black studio background.\nPreserve the sofa's arm shape and leg finish.";
    $this->drupalGet($sofa->toUrl('edit-form'));
    $this->submitForm([
      'label' => 'Sofas',
      'prompt' => $newSofaPrompt,
      'enabled' => TRUE,
    ], 'Save');

    $storage = \Drupal::entityTypeManager()->getStorage('product_studio_prompt_profile');
    $storage->resetCache(['sofas', 'mattresses']);
    $sofa = $storage->load('sofas');
    $mattresses = $storage->load('mattresses');
    $this->assertSame($newSofaPrompt, $sofa->getPrompt());
    $this->assertSame($mattressPrompt, $mattresses->getPrompt());

    $this->drupalGet($mattresses->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('prompt', $mattressPrompt);

    // Rename Sofas; machine ID must stay the same.
    $sofaId = (string) $sofa->id();
    $this->drupalGet($sofa->toUrl('edit-form'));
    $this->submitForm([
      'label' => 'Living Room Sofas',
      'prompt' => $newSofaPrompt,
      'enabled' => TRUE,
    ], 'Save');
    $storage->resetCache(['sofas']);
    $sofa = $storage->load('sofas');
    $this->assertNotNull($sofa);
    $this->assertSame('Living Room Sofas', $sofa->label());
    $this->assertSame($sofaId, (string) $sofa->id());

    // 4. Duplicate name and blank prompt must explain and preserve input.
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/add');
    $this->submitForm([
      'label' => ' mattresses ',
      'prompt' => 'anything',
    ], 'Save');
    $this->assertSession()->pageTextContains('A category named mattresses already exists.');
    $this->assertSession()->fieldValueEquals('label', ' mattresses ');
    $this->assertSession()->fieldValueEquals('prompt', 'anything');

    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/add');
    $this->submitForm([
      'label' => 'Dining Tables',
      'prompt' => '   ',
    ], 'Save');
    $this->assertSession()->pageTextContains('Photography prompt field is required.');
    $this->assertSession()->fieldValueEquals('label', 'Dining Tables');
    $this->assertSession()->fieldValueEquals('prompt', '   ');

    // 5. Default: set, disable (clears), re-enable, set again, delete.
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/default');
    $this->submitForm(['default_profile_id' => 'mattresses'], 'Save default');
    $this->assertSame('mattresses', \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id'));

    $this->drupalGet($mattresses->toUrl('edit-form'));
    $this->submitForm([
      'label' => 'Mattresses',
      'prompt' => $mattressPrompt,
      'enabled' => FALSE,
    ], 'Save');
    $this->assertSame('', \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id'));

    $this->drupalGet($mattresses->toUrl('edit-form'));
    $this->submitForm([
      'label' => 'Mattresses',
      'prompt' => $mattressPrompt,
      'enabled' => TRUE,
    ], 'Save');
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/default');
    $this->submitForm(['default_profile_id' => 'mattresses'], 'Save default');

    // Delete through the confirmation.
    $this->drupalGet($mattresses->toUrl('delete-form'));
    $this->assertSession()->pageTextContains('Delete the Mattresses category?');
    $this->submitForm([], 'Delete');
    $storage->resetCache();
    $this->assertNull($storage->load('mattresses'));
    $this->assertSame('', \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id'));

    // The other category survives.
    $surviving = $storage->load('sofas');
    $this->assertNotNull($surviving);
    $this->assertSame($newSofaPrompt, $surviving->getPrompt());
    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings');
    $this->assertSession()->pageTextContains('Living Room Sofas');
  }

  public function testProductCreatorCannotManagePrompts(): void {
    $merchant = $this->drupalCreateUser([
      'access administration pages',
      'access commerce administration pages',
      'view commerce_store',
      'create studio_single commerce_product',
      'update own studio_single commerce_product',
    ]);
    $this->drupalLogin($merchant);

    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/add');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/commerce/config/product-studio/prompt-settings/default');
    $this->assertSession()->statusCodeEquals(403);
  }

}
