<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

final class SettingsForm extends ConfigFormBase {

  public function getFormId(): string {
    return 'product_photo_studio_settings';
  }

  protected function getEditableConfigNames(): array {
    return ['product_photo_studio.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('product_photo_studio.settings');

    $form['image_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Image API base URL'),
      '#description' => $this->t('For Pollinations use https://gen.pollinations.ai/v1. Never store an API key here; the module always reads it from an environment variable named in the key field below.'),
      '#default_value' => $config->get('image_base_url') ?? 'https://gen.pollinations.ai/v1',
      '#required' => TRUE,
    ];
    $form['image_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Image model'),
      '#options' => [
        'gptimage' => 'GPT Image 2.5 (paid balance, highest quality)',
        'nanobanana' => 'Nano Banana (paid balance, high quality)',
        'seedream' => 'Seedream 4 (paid balance)',
        'klein' => 'FLUX.2 Klein 4B (free tier, reference images)',
      ],
      '#description' => $this->t('GPT Image 2.5 is the highest-quality model and follows perspective instructions best, but requires a paid Pollinations balance. Klein is the free tier.'),
      '#default_value' => $config->get('image_model') ?? 'gptimage',
      '#required' => TRUE,
    ];
    $form['image_key_env'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API key environment variable'),
      '#description' => $this->t('Name only, for example POLLINATIONS_API_KEY. The value is never stored in the database.'),
      '#default_value' => $config->get('image_key_env') ?? 'POLLINATIONS_API_KEY',
      '#required' => TRUE,
    ];
    $form['description_model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Description model'),
      '#description' => $this->t('A vision-capable chat model from your description provider.'),
      '#default_value' => $config->get('description_model') ?? 'gpt-4.1-mini',
      '#required' => TRUE,
    ];
    $form['description_provider_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Description provider base URL'),
      '#default_value' => $config->get('description_provider_url') ?? 'https://api.ilmu.ai/v1',
      '#required' => TRUE,
    ];
    $form['description_key_env'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Description API key environment variable'),
      '#default_value' => $config->get('description_key_env') ?? 'ILMU_API_KEY',
      '#required' => TRUE,
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('product_photo_studio.settings')
      ->set('image_base_url', rtrim((string) $form_state->getValue('image_base_url'), '/'))
      ->set('image_model', $form_state->getValue('image_model'))
      ->set('image_key_env', $form_state->getValue('image_key_env'))
      ->set('description_model', $form_state->getValue('description_model'))
      ->set('description_provider_url', rtrim((string) $form_state->getValue('description_provider_url'), '/'))
      ->set('description_key_env', $form_state->getValue('description_key_env'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
