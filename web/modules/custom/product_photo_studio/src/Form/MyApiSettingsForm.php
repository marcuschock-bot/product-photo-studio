<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\product_photo_studio\Service\ApiKeyResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Per-user API credential settings.
 */
final class MyApiSettingsForm extends FormBase {

  public function getFormId(): string {
    return 'product_photo_studio_my_api_settings';
  }

  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('product_photo_studio.api_key_resolver'),
      $container->get('current_user'),
    );
  }

  public function __construct(
    private readonly ApiKeyResolver $resolver,
    private readonly \Drupal\Core\Session\AccountProxyInterface $currentUser,
  ) {}

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'product_photo_studio/studio';
    $uid = (int) $this->currentUser->id();
    $mode = $this->resolver->mode();

    $form['mode'] = [
      '#type' => 'item',
      '#title' => $this->t('Credential mode'),
      '#markup' => $mode === 'site' ? $this->t('Site-managed (administrator keys)') : $this->t('Personal (each merchant manages their own)'),
    ];

    if ($mode === 'site') {
      $form['guidance'] = [
        '#markup' => $this->t('The site owner supplies these keys. To let each merchant enter their own, an administrator can switch the credential mode to Personal.'),
      ];
      $settings = \Drupal\Core\Url::fromRoute('product_photo_studio.settings');
      if ($settings->access($this->currentUser)) {
        $form['configure_mode'] = [
          '#type' => 'link',
          '#title' => $this->t('Configure credential mode'),
          '#url' => $settings,
        ];
      }
      foreach (['description' => $this->t('Recognition and description writing'), 'image' => $this->t('Studio image generation')] as $purpose => $label) {
        $form[$purpose] = [
          '#type' => 'item',
          '#title' => $label,
          '#markup' => $this->resolver->hasCredential($purpose, $uid) ? $this->t('Configured') : $this->t('Setup needed'),
        ];
      }
      return $form;
    }

    $form['storage_note'] = [
      '#type' => 'item',
      '#title' => $this->t('Storage'),
      '#markup' => $this->t('Personal keys are encrypted with AES-256-GCM and stored per user. The encryption key is supplied by the site owner through an environment variable or a protected file outside the database and configuration export. Keys are write-only and never shown again after saving.'),
    ];

    $purposes = [
      'description' => [
        'title' => $this->t('Photo recognition and review'),
        'description' => $this->t('Used to recognize the product category and visually review generated photos.'),
      ],
      'image' => [
        'title' => $this->t('Studio image generation'),
        'description' => $this->t('Used to create the studio product image.'),
      ],
    ];

    if (!$this->resolver->storageAvailable()) {
      $form['storage_unavailable'] = [
        '#type' => 'item',
        '#title' => $this->t('Storage unavailable'),
        '#markup' => $this->t('This server cannot encrypt credentials: either AES-256-GCM is unavailable or the site owner has not provisioned the encryption key. Keys cannot be saved here until that is fixed.'),
      ];
      $form['actions']['#access'] = FALSE;
      return $form;
    }

    foreach ($purposes as $purpose => $info) {
      $status = $this->resolver->status($purpose, $uid);
      $form[$purpose] = [
        '#type' => 'details',
        '#title' => $info['title'] . ' — ' . ($status === 'configured' ? $this->t('Configured') : $this->t('Setup needed')),
        '#open' => TRUE,
        '#tree' => TRUE,
      ];
      $form[$purpose]['key'] = [
        '#type' => 'password',
        '#title' => $this->t('API key'),
        '#description' => $info['description'] . ' ' . $this->t('Leave blank to keep the existing key.'),
        '#attributes' => ['autocomplete' => 'new-password'],
      ];
      $form[$purpose]['remove'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Remove this key'),
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save my API settings'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    foreach (['description', 'image'] as $purpose) {
      if (!empty($form_state->getValue([$purpose, 'remove']))) {
        continue;
      }
      $value = trim((string) $form_state->getValue([$purpose, 'key'], ''));
      if ($value === '' && !$this->resolver->hasCredential($purpose, (int) $this->currentUser->id())) {
        // Blank is allowed only when it means "keep existing".
        $form_state->setValue([$purpose, 'key'], '');
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser->id();
    foreach (['description', 'image'] as $purpose) {
      if (!empty($form_state->getValue([$purpose, 'remove']))) {
        $this->resolver->deleteCredential($purpose, $uid);
        $this->messenger()->addStatus($this->t('Removed your @purpose credential.', ['@purpose' => $purpose]));
        continue;
      }
      $value = trim((string) $form_state->getValue([$purpose, 'key'], ''));
      if ($value !== '') {
        $this->resolver->setCredential($purpose, $uid, $value);
        $this->messenger()->addStatus($this->t('Saved your @purpose credential.', ['@purpose' => $purpose]));
      }
    }
  }

}
