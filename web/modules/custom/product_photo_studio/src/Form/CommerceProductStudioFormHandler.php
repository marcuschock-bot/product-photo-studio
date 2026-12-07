<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\product_photo_studio\Entity\PromptProfile;
use Drupal\product_photo_studio\Service\CategoryRecognition;
use Drupal\product_photo_studio\Service\ImageProvider;

/**
 * Adds Product Photo Studio controls to Commerce product forms.
 */
final class CommerceProductStudioFormHandler {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
    private readonly ImageProvider $provider,
    private readonly CategoryRecognition $recognition,
  ) {}

  public function access(): bool {
    // The section remains visible to authorized merchants even when their
    // personal keys are incomplete, so they can see what is missing.
    return $this->currentUser->hasPermission('use product photo studio');
  }

  /**
   * Returns which credentials the current workflow still needs.
   */
  private function credentialGuidance(): array {
    $uid = (int) $this->currentUser->id();
    $missing = [];
    if (!$this->provider->isConfigured($uid)) {
      $missing[] = $this->t('Studio image generation');
    }
    $recognitionConfigured = \Drupal::service('product_photo_studio.api_key_resolver')->hasCredential('description', $uid);
    if (!$recognitionConfigured) {
      $missing[] = $this->t('Photo recognition and review');
    }
    return $missing;
  }

  /**
   * Adds the studio section to the product form without touching Commerce.
   */
  public function formAlter(array &$form, FormStateInterface $form_state): void {
    $entity = $form_state->getFormObject()?->getEntity();
    if (!$entity instanceof ProductInterface) {
      return;
    }
    if (!$this->access()) {
      return;
    }

    $isStudioAdd = $entity->isNew() && $entity->bundle() === 'studio_single';
    if ($isStudioAdd) {
      // Keep Commerce's original widget structure and submit value paths.
      foreach (['title' => -40, 'variations' => -10, 'field_studio_images' => 80] as $key => $weight) {
        if (isset($form[$key])) {
          $form[$key]['#weight'] = $weight;
        }
      }
    }

    $form['product_photo_studio'] = [
      '#type' => 'details',
      '#title' => $this->t('Product Studio Photo'),
      '#weight' => $isStudioAdd ? -30 : ($form['field_studio_images']['#weight'] ?? 15) - 1,
      '#open' => TRUE,
      '#tree' => TRUE,
      '#attributes' => ['class' => ['product-photo-studio-commerce']],
      '#attached' => ['library' => ['product_photo_studio/studio']],
    ];

    $hasDescription = isset($form['field_studio_description']) && ($form['field_studio_description']['#access'] ?? TRUE);
    $form['product_photo_studio']['instruction'] = [
      '#type' => 'item',
      '#markup' => $hasDescription ? $this->t('Upload photos of one product. Generate creates studio photos and drafts a description you can edit below.') : $this->t('Upload photos of one product. Generate studio photos, then choose which images to use on the listing.'),
      '#weight' => -30,
      '#attributes' => ['class' => ['product-photo-studio-instruction']],
    ];

    $form['product_photo_studio']['settings'] = [
      '#type' => 'container',
      '#weight' => -25,
      '#attributes' => ['class' => ['studio-secondary-settings']],
    ];
    $promptSettings = \Drupal\Core\Url::fromRoute('entity.product_studio_prompt_profile.collection');
    if ($promptSettings->access($this->currentUser)) {
      $form['product_photo_studio']['settings']['prompt_settings'] = [
        '#type' => 'link',
        '#title' => $this->t('Prompt Settings'),
        '#url' => $promptSettings,
        '#attributes' => ['target' => '_blank', 'rel' => 'noopener'],
        '#weight' => -25,
      ];
    }

    $form['product_photo_studio']['photos'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Reference photos'),
      '#multiple' => TRUE,
      '#upload_location' => 'temporary://product-photo-studio/' . $this->currentUser->id() . '-' . bin2hex(random_bytes(4)),
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg webp'],
      ],
      '#description' => $this->t('Accepted file types: PNG, JPG, JPEG, WebP. One result is created per photo.'),
      '#attributes' => ['class' => ['product-photo-studio-upload']],
      '#weight' => -20,
      '#after_build' => [[static::class, 'addUploadedPreviews']],
    ];

    // Status row: missing credentials and settings link sit beside Generate.
    $statusWeight = -5;
    $missing = $this->credentialGuidance();
    if ($missing !== []) {
      $form['product_photo_studio']['credential_status'] = [
        '#type' => 'item',
        '#title' => $this->t('Setup needed'),
        '#markup' => implode(', ', $missing),
        '#weight' => $statusWeight++,
        '#attributes' => ['class' => ['product-photo-studio-status', 'product-photo-studio-status--warning']],
      ];
    }
    else {
      $form['product_photo_studio']['credential_status'] = [
        '#type' => 'item',
        '#title' => $this->t('Ready'),
        '#markup' => $this->t('API settings are configured.'),
        '#weight' => $statusWeight++,
        '#attributes' => ['class' => ['product-photo-studio-status', 'product-photo-studio-status--ok']],
      ];
    }

    if ($this->currentUser->hasPermission('manage own product photo studio api keys')) {
      $form['product_photo_studio']['settings']['my_api_settings'] = [
        '#type' => 'link',
        '#title' => $this->t('My API settings'),
        '#url' => \Drupal\Core\Url::fromRoute('product_photo_studio.my_api_settings'),
        '#weight' => $statusWeight++,
        '#attributes' => ['target' => '_blank', 'rel' => 'noopener'],
      ];
    }

    // Category choice state, carried through rebuilds.
    $recognized = $form_state->get('product_photo_studio_recognized');
    if (is_array($recognized)) {
      $form['product_photo_studio']['recognized'] = [
        '#type' => 'value',
        '#value' => $recognized,
      ];
      if (isset($recognized['status'])) {
        $this->addCategoryStatusMessage($form['product_photo_studio'], $recognized);
      }
    }

    $profiles = $this->recognition->loadEnabledProfiles();
    if ($profiles === []) {
      $form['product_photo_studio']['no_profiles'] = [
        '#markup' => $this->t('No prompt categories are configured yet. Add categories in Prompt Settings to enable automatic category recognition.'),
      ];
      if ($this->currentUser->hasPermission('manage product photo studio prompt settings')) {
        $form['product_photo_studio']['prompt_settings_link'] = [
          '#type' => 'link',
          '#title' => $this->t('Prompt Settings'),
          '#url' => \Drupal\Core\Url::fromRoute('entity.product_studio_prompt_profile.collection'),
        ];
      }
    }
    elseif (isset($recognized['status']) && in_array($recognized['status'], ['no_clear_match', 'error', 'no_profiles'], TRUE)
      && ($recognized['manual_profile_id'] ?? '') === '') {
      $options = [];
      foreach ($profiles as $profile) {
        $options[(string) $profile->id()] = $profile->label();
      }
      $form['product_photo_studio']['manual_profile_id'] = [
        '#type' => 'select',
        '#title' => $this->t('Choose a category'),
        '#options' => $options,
        '#empty_option' => $this->t('- Select -'),
        '#description' => $this->t('Select the category that matches these photos, then generate again.'),
      ];
    }

    $this->buildResultTable($form['product_photo_studio'], $form_state->get('product_photo_studio_results') ?? []);

    if ($hasDescription) {
      $form['field_studio_description']['#attributes']['id'] = 'studio-listing-description';
      $form['field_studio_description']['#weight'] = $isStudioAdd ? -20 : $form['product_photo_studio']['#weight'] + 0.5;
      if ($form_state->get('product_photo_studio_results')) {
        $form['product_photo_studio']['edit_description'] = [
          '#type' => 'link',
          '#title' => $this->t('Edit product description'),
          '#url' => \Drupal\Core\Url::fromRoute('<none>', [], ['fragment' => 'studio-listing-description']),
        ];
      }
    }
    if ($hasDescription && $form_state->get('studio_description_failed')) {
      $form['product_photo_studio']['describe'] = [
        '#type' => 'submit',
        '#value' => $this->t('Retry description'),
        '#name' => 'studio_write_description',
        '#limit_validation_errors' => [['product_photo_studio', 'photos']],
        '#submit' => [[static::class, 'submitDescription']],
      ];
    }

    $form['product_photo_studio']['generate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate studio photos'),
      '#weight' => -1,
      '#limit_validation_errors' => [['product_photo_studio', 'photos']],
      '#submit' => [[static::class, 'submitGenerate']],
      // Deliberately no #button_type: Commerce's shouldExecuteElementSubmit()
      // only runs inline-form saves for primary/secondary buttons. Leaving
      // Generate untyped keeps the inline variation unsaved until Save.
      '#attributes' => [
        'class' => ['product-photo-studio-generate'],
        'data-drupal-selector' => 'product-photo-studio-generate',
      ],
    ];
  }

  public static function submitDescription(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild(TRUE);
    $input = $form_state->getUserInput();
    if (trim((string) ($input['field_studio_description'][0]['value'] ?? '')) !== '') {
      $form_state->set('studio_description_failed', FALSE);
      return;
    }
    $ids = self::uploadedFids($form_state);
    $file = $ids ? \Drupal::entityTypeManager()->getStorage('file')->load(reset($ids)) : NULL;
    if (!$file instanceof FileInterface) {
      \Drupal::messenger()->addWarning(t('Upload a reference photo first.'));
      return;
    }
    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $draft = \Drupal::state()->get('product_photo_studio.test_mode') === TRUE
      ? 'A sample product description.'
      : $handler->provider->describe($file);
    $form_state->set('studio_description_failed', trim($draft) === '');
    if (trim($draft) === '') {
      \Drupal::messenger()->addError(t('Could not draft a description. Check the recognition API settings or enter a description below.'));
      return;
    }
    $input['field_studio_description'][0]['value'] = $draft;
    $form_state->setUserInput($input);
    \Drupal::messenger()->addStatus(t('Review the draft in Product description before saving.'));
  }

  /**
   * After-build: shows a visible thumbnail for each uploaded reference.
   */
  public static function addUploadedPreviews(array $element, FormStateInterface $form_state): array {
    $fids = array_values(array_filter((array) ($element['fids']['#value'] ?? [])));
    if ($fids === []) {
      return $element;
    }

    $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
    foreach ($fids as $delta => $fid) {
      $file = $fileStorage->load($fid);
      if (!$file instanceof FileInterface) {
        continue;
      }
      $element['preview_' . $delta] = [
        // Same source-rendering approach as the working comparison cards:
        // '#theme' => 'image' with the raw file URI. image_style derivatives
        // can 404 during the upload rebuild, yielding naturalWidth 0.
        '#theme' => 'image',
        '#uri' => $file->getFileUri(),
        '#alt' => t('Uploaded reference: @filename', ['@filename' => $file->getFilename()]),
        '#attributes' => [
          'class' => ['product-photo-studio-uploaded-preview'],
          'loading' => 'eager',
        ],
        '#weight' => -10 + $delta,
      ];
    }
    return $element;
  }

  /**
   * Shows each uploaded original beside its generated result.
   */
  private function buildResultTable(array &$section, array $results): void {
    if ($results === []) {
      return;
    }

    $section['results'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['product-photo-studio-results']],
    ];

    $mediaStorage = $this->entityTypeManager->getStorage('media');
    $fileStorage = $this->entityTypeManager->getStorage('file');
    foreach ($results as $mediaId => $pair) {
      $sourceFile = $fileStorage->load($pair['source_fid'] ?? 0);
      $media = $mediaStorage->load($mediaId);
      if (!$sourceFile instanceof FileInterface || !$media instanceof MediaInterface) {
        continue;
      }

      $section['results'][$mediaId] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['product-photo-studio-comparison']],
        'original' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['product-photo-studio-image', 'product-photo-studio-image--original']],
          'label' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => $this->t('Original'),
            '#attributes' => ['class' => ['product-photo-studio-image-label']],
          ],
          'image' => [
            // Core serves temporary uploads directly to their owner.
            '#theme' => 'image',
            '#uri' => $sourceFile->getFileUri(),
            '#alt' => $this->t('Original photo'),
            '#attributes' => ['class' => ['product-photo-studio-img']],
          ],
          'filename' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => $sourceFile->getFilename(),
            '#attributes' => ['class' => ['product-photo-studio-filename']],
          ],
        ],
        'result' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['product-photo-studio-image', 'product-photo-studio-image--result']],
          'label' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#value' => $this->t('Studio result'),
            '#attributes' => ['class' => ['product-photo-studio-image-label']],
          ],
          'image' => [
            '#theme' => 'image',
            '#uri' => $media->get('field_media_image')->entity?->getFileUri(),
            '#alt' => $this->t('Studio result'),
            '#attributes' => ['class' => ['product-photo-studio-img']],
          ],
        ],
        'use' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Use on listing'),
          '#default_value' => TRUE,
          '#return_value' => (int) $media->id(),
          '#attributes' => ['class' => ['product-photo-studio-use']],
        ],
      ];
    }
  }

  private function addCategoryStatusMessage(array &$section, array $recognized): void {
    $profileId = (string) ($recognized['profile_id'] ?? '');
    $label = '';
    if ($profileId !== '') {
      $profile = $this->entityTypeManager->getStorage('product_studio_prompt_profile')->load($profileId);
      if ($profile instanceof PromptProfile) {
        $label = (string) $profile->label();
      }
    }
    $section['category_status'] = [
      '#type' => 'item',
      '#title' => $this->t('Category used'),
      '#markup' => match ($recognized['status']) {
        'match' => $label,
        'default' => $label . ' (default)',
        'manual' => $label . ' (manually selected)',
        'conflict' => (string) $this->t('The photos appear to show different items. Remove the mismatched photo or create separate products.'),
        'no_profiles' => (string) $this->t('No prompt categories are configured yet.'),
        'error' => (string) $this->t('@reason Try again after correcting the problem.', ['@reason' => (string) ($recognized['reason'] ?? 'Recognition failed.')]),
        default => (string) $this->t('No clear category match. Choose a category and generate again.'),
      },
      '#weight' => -20,
    ];
  }

  /**
   * Finds uploaded reference FIDs across both possible element paths.
   */
  private static function uploadedFids(FormStateInterface $form_state): array {
    $direct = array_values(array_filter((array) $form_state->getValue(['product_photo_studio', 'photos'], [])));
    if ($direct !== []) {
      return $direct;
    }
    $managed = (array) $form_state->getValue(['product_photo_studio_photos'], []);
    return array_values(array_filter($managed));
  }

  /**
   * Generates studio photos without saving or publishing the Commerce product.
   */
  public static function submitGenerate(array &$form, FormStateInterface $form_state): void {
    // Rebuild the form with results while preserving unsaved Commerce values.
    $form_state->setRebuild(TRUE);

    $files = self::uploadedFids($form_state);
    if ($files === []) {
      \Drupal::messenger()->addError(t('Upload at least one reference photo before generating.'));
      return;
    }

    $handler = \Drupal::service('product_photo_studio.commerce_product_form_handler');
    $before = count($form_state->get('product_photo_studio_results') ?? []);
    $handler->generateAndStore($form_state);
    if (count($form_state->get('product_photo_studio_results') ?? []) > $before
      && isset($form['field_studio_description']) && ($form['field_studio_description']['#access'] ?? TRUE)) {
      self::submitDescription($form, $form_state);
    }
  }

  /**
   * Runs the existing provider pipeline for each uploaded file.
   */
  private function generateAndStore(FormStateInterface $form_state): void {
    $fids = self::uploadedFids($form_state);
    $files = array_values(array_filter(
      $this->entityTypeManager->getStorage('file')->loadMultiple($fids),
      static fn($f) => $f instanceof FileInterface
    ));
    $results = $form_state->get('product_photo_studio_results') ?? [];
    $recognized = $form_state->get('product_photo_studio_recognized');

    $testMode = \Drupal::state()->get('product_photo_studio.test_mode') === TRUE;

    // Resolve the batch category exactly once, before any image editing.
    $decision = $this->resolveDecision($form_state, $recognized, $files, $testMode);
    $form_state->set('product_photo_studio_recognized', $decision);

    if (in_array($decision['status'], ['no_profiles', 'conflict', 'error', 'no_clear_match', 'missing_manual'], TRUE)) {
      // Zero image-edit requests for unresolved cases.
      return;
    }

    $profile = $this->entityTypeManager
      ->getStorage('product_studio_prompt_profile')
      ->load((string) $decision['profile_id']);
    if (!$profile instanceof PromptProfile || !$profile->isEnabled()) {
      $form_state->set('product_photo_studio_recognized', [
        'status' => 'error',
        'reason' => 'The selected prompt category is no longer enabled.',
      ]);
      return;
    }

    // Load the prompt at batch start so prompt edits apply immediately.
    $savedPrompt = (string) $profile->getPrompt();
    \Drupal::state()->set('product_photo_studio_test_last_requests', []);

    foreach ($files as $file) {
      try {
        $view = $testMode
          ? ['furniture_type' => $this->testFurnitureType($form_state), 'view' => 'three-quarter', 'elevation' => 'level', 'landmarks' => 'test', 'framing' => 'full product']
          : $this->provider->analyzeView($file);
        // Always route through the real request builder; in test mode it
        // captures the outbound prompt and returns a deterministic PNG.
        $generated = $this->provider->generateWithPrompt($file, $savedPrompt, [], $view);
        $media = $this->provider->saveToMedia($generated['data'], '', [], $file, $view);
        if ($media instanceof MediaInterface) {
          $results[$media->id()] = ['source_fid' => (int) $file->id()];
        }
        if ($generated['visual_review'] === 'manual') {
          \Drupal::messenger()->addWarning(t('Automated review was inconclusive for @filename. Compare the result with the original before saving the product.', ['@filename' => $file->getFilename()]));
        }
      }
      catch (\RuntimeException $e) {
        \Drupal::messenger()->addError(t('Could not generate a studio photo for @filename: @error', [
          '@filename' => $file->getFilename(),
          '@error' => $e->getMessage(),
        ]));
      }
    }

    $form_state->set('product_photo_studio_results', $results);
    if (!empty($results)) {
      $decision['label'] = (string) $profile->label();
      $form_state->set('product_photo_studio_recognized', $decision);
    }
    if (!empty($results)) {
      \Drupal::state()->set('product_photo_studio_test_last_results', array_keys($results));
    }
  }

  /**
   * Resolves one category decision for the whole batch.
   */
  private function resolveDecision(FormStateInterface $form_state, ?array $recognized, array $files, bool $testMode): array {
    // A manual selection always takes precedence when unresolved.
    $manual = trim((string) $form_state->getValue(['product_photo_studio', 'manual_profile_id'], ''));
    if ($manual !== '' && isset($recognized['status']) && in_array($recognized['status'], ['no_clear_match', 'error'], TRUE)) {
      $profile = $this->entityTypeManager->getStorage('product_studio_prompt_profile')->load($manual);
      if ($profile instanceof PromptProfile && $profile->isEnabled()) {
        return ['status' => 'manual', 'profile_id' => $manual];
      }
    }

    if ($testMode) {
      $forced = \Drupal::state()->get('product_photo_studio.test_recognition');
      if (is_array($forced)) {
        $forced += ['status' => 'no_clear_match'];
        // Server-side validation still applies in test mode.
        if ($forced['status'] === 'match') {
          $profiles = $this->recognition->loadEnabledProfiles();
          if (!isset($profiles[(string) ($forced['profile_id'] ?? '')])) {
            $forced = ['status' => 'no_clear_match'];
          }
        }
        // Simulated decisions flow through the same default-selection logic
        // as real recognition results.
        return $this->applyDefaultFallback($forced);
      }
    }

    return $this->applyDefaultFallback($this->recognition->recognize($files));
  }

  /**
   * Applies the enabled-default fallback to a no-clear-match decision.
   */
  private function applyDefaultFallback(array $decision): array {
    if ($decision['status'] === 'no_clear_match') {
      $default = $this->recognition->loadDefaultProfile();
      if ($default instanceof PromptProfile) {
        return ['status' => 'default', 'profile_id' => (string) $default->id()];
      }
    }
    return $decision;
  }

  /**
   * Test-only: keeps the simulated provider's furniture fidelity out of
   * unrelated-merchant assertions.
   */
  private function testFurnitureType(FormStateInterface $form_state): string {
    return (string) ($form_state->get('product_photo_studio_test_furniture_type') ?? 'other');
  }

  /**
   * Returns a deterministic PNG for test mode.
   *
   * Large enough to pass the media saver's 100-byte minimum check.
   */
  private function testPng(): string {
    $im = imagecreatetruecolor(64, 64);
    imagefill($im, 0, 0, imagecolorallocate($im, 240, 240, 240));
    imagerectangle($im, 8, 8, 55, 55, imagecolorallocate($im, 190, 190, 190));
    ob_start();
    imagepng($im, NULL, 6);
    $data = (string) ob_get_clean();
    imagedestroy($im);
    return $data;
  }

}
