<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Chooses the default prompt profile.
 */
final class PromptDefaultForm extends FormBase {

  public function getFormId(): string {
    return 'product_photo_studio_prompt_default';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['class'][] = 'studio-prompt-editor';
    $form['#attached']['library'][] = 'product_photo_studio/studio';
    $storage = \Drupal::entityTypeManager()->getStorage('product_studio_prompt_profile');
    $profiles = $storage->loadMultiple();

    $options = ['' => $this->t('No default')];
    foreach ($profiles as $profile) {
      if ($profile->isEnabled()) {
        $options[(string) $profile->id()] = $profile->label();
      }
    }

    $current = (string) \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id');
    $currentProfile = $current !== '' ? $storage->load($current) : NULL;
    if ($currentProfile === NULL || !$currentProfile->isEnabled()) {
      $current = '';
    }

    $form['default_profile_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Default category'),
      '#options' => $options,
      '#default_value' => $current,
      '#description' => $this->t('Used when a photo has no clear category match. Only enabled categories can be selected.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save default'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $value = (string) $form_state->getValue('default_profile_id', '');

    // Only an existing, enabled profile may be the default.
    if ($value !== '') {
      $profile = \Drupal::entityTypeManager()
        ->getStorage('product_studio_prompt_profile')
        ->load($value);
      if ($profile === NULL || !$profile->isEnabled()) {
        $value = '';
      }
    }

    \Drupal::configFactory()->getEditable('product_photo_studio.prompt_settings')
      ->set('default_profile_id', $value)
      ->save();
    $this->messenger()->addStatus($value === ''
      ? $this->t('No default prompt category is selected.')
      : $this->t('Saved the default prompt category.'));
    $form_state->setRedirect('entity.product_studio_prompt_profile.collection');
  }

}
