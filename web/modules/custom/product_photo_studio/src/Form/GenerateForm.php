<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\product_photo_studio\Service\ImageProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Upload form for generating studio product photos.
 */
final class GenerateForm extends FormBase {

  public function getFormId(): string {
    return 'product_photo_studio_generate';
  }

  public static function create(ContainerInterface $container): static {
    return new self();
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['#attached']['library'][] = 'product_photo_studio/studio';

    $form['intro'] = [
      '#markup' => '<p class="studio-intro">Snap photos of your furniture on any phone. We generate the studio image, write a draft description, and hold everything unpublished until an admin approves it.</p>',
    ];

    $form['photos'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Product photos'),
      // Unique per-session upload directory so re-uploading the same
      // filename (e.g. WhatsApp Image...) is never rejected.
      '#upload_location' => 'temporary://product-photo-studio/' . bin2hex(random_bytes(8)),
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg webp'],
      ],
      '#multiple' => TRUE,
      '#description' => $this->t('One photo per output. Multiple angles can be uploaded together and each gets a studio version.'),
      '#required' => TRUE,
    ];

    $form['preset'] = [
      '#type' => 'value',
      '#value' => 'white',
    ];

    $form['product_details'] = [
      '#type' => 'details',
      '#title' => $this->t('Measurements (optional but recommended for furniture)'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $form['product_details']['length_cm'] = [
      '#type' => 'number',
      '#title' => $this->t('Length (cm)'),
      '#min' => 0,
      '#step' => 0.1,
    ];
    $form['product_details']['width_cm'] = [
      '#type' => 'number',
      '#title' => $this->t('Width (cm)'),
      '#min' => 0,
      '#step' => 0.1,
    ];
    $form['product_details']['height_cm'] = [
      '#type' => 'number',
      '#title' => $this->t('Height (cm)'),
      '#min' => 0,
      '#step' => 0.1,
    ];
    $form['product_details']['weight_kg'] = [
      '#type' => 'number',
      '#title' => $this->t('Weight (kg)'),
      '#min' => 0,
      '#step' => 0.1,
    ];
    $form['product_details']['material'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Material / finish'),
      '#description' => $this->t('e.g. "oak veneer, matte lacquer"'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate studio photo'),
      '#button_type' => 'primary',
      '#disabled' => !$this->provider()->isConfigured(),
    ];
    if (!$this->provider()->isConfigured()) {
      $form['configuration_warning'] = [
        '#markup' => '<p><strong>Image API key environment variable is not set.</strong> Set it and restart DDEV, then reload this form.</p>',
        '#weight' => -10,
      ];
    }

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $preset = (string) $form_state->getValue('preset');
    $fids = array_values(array_filter((array) $form_state->getValue('photos')));
    if ($fids === []) {
      $this->messenger()->addError($this->t('No product photo was uploaded.'));
      return;
    }

    $provider = $this->provider();
    // loadMultiple() returns entities keyed by ascending ID, losing the user's
    // input order. Re-order by the submitted FID sequence so output follows input.
    $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
    $loaded = $fileStorage->loadMultiple($fids);
    $files = array_map(fn($fid) => $loaded[$fid] ?? NULL, $fids);
    $files = array_values(array_filter($files, fn($f) => $f !== NULL));
    $results = 0;
    $details = (array) $form_state->getValue('product_details');

    foreach ($files as $file) {
      try {
        // Analyze each source independently so its own viewpoint drives its output.
        $view = $provider->analyzeView($file);
        $generated = $provider->generate($file, $preset, $details, $view);
        $description = $provider->describe($file, $details);
        if ($description === '') {
          $this->messenger()->addWarning($this->t('No description was returned for %filename. Check the description provider URL, vision model, API key and recent Drupal log messages.', ['%filename' => $file->getFilename()]));
        }
        $media = $provider->saveToMedia($generated['data'], $description, $details, $file, $view);
        if ($media !== NULL) {
          $results++;
          if ($generated['visual_review'] === 'manual') {
            $this->messenger()->addWarning($this->t('Compare the draft for %filename with its original before publishing. Automated visual review was inconclusive or unavailable.', ['%filename' => $file->getFilename()]));
          }
        }
      }
      catch (\RuntimeException $e) {
        $this->messenger()->addError($this->t('Could not generate a studio photo for %filename: @error', [
          '%filename' => $file->getFilename(),
          '@error' => $e->getMessage(),
        ]));
      }
    }

    if ($results > 0) {
      $this->messenger()->addStatus($this->t('Generated @count studio photo(s). They are saved as unpublished drafts for admin review.', ['@count' => $results]));
      $form_state->setRedirectUrl(Url::fromRoute('product_photo_studio.reviews'));
    }
  }

  private function provider(): ImageProvider {
    return \Drupal::service('product_photo_studio.image_provider');
  }

}
