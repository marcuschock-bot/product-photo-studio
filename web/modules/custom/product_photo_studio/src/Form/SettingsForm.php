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

    $form['credential_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Credential mode'),
      '#options' => [
        'site' => $this->t('Site-managed keys (environment variables; existing installs)'),
        'personal' => $this->t('Personal keys (each merchant manages their own)'),
      ],
      '#default_value' => $config->get('credential_mode') ?? 'site',
      '#description' => $this->t('Site mode preserves the existing environment-variable setup. Personal mode requires each user to configure their own keys; no site key is used as a fallback.'),
    ];

    $form['image_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Image API base URL'),
      '#description' => $this->t('For Pollinations use https://gen.pollinations.ai/v1. For OpenAI use https://api.openai.com/v1. The request format switches automatically based on the URL. Never store an API key here; the module always reads it from an environment variable named in the key field below.'),
      '#default_value' => $config->get('image_base_url') ?? 'https://gen.pollinations.ai/v1',
      '#required' => TRUE,
    ];
    $form['image_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Image model'),
      '#options' => [
        'gpt-image-2.5-sunburst' => 'GPT Image 2.5 Sunburst (OpenAI, highest edit precision)',
        'gpt-image-2.5-flare' => 'GPT Image 2.5 Flare (OpenAI, fast generation)',
        'nanobanana' => 'Nano Banana (Pollinations, paid balance)',
        'seedream' => 'Seedream 4 (Pollinations, paid balance)',
        'klein' => 'FLUX.2 Klein 4B (Pollinations, free tier)',
      ],
      '#description' => $this->t('OpenAI models (gpt-image-2.5-*) use api.openai.com and the JSON contract. Pollinations models use gen.pollinations.ai and multipart form. Select the provider by matching the base URL below to the model family.'),
      '#default_value' => $config->get('image_model') ?? 'gpt-image-2.5-sunburst',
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
      '#description' => $this->t('Use a vision-capable model from this provider. For api.ilmu.ai, use ilmu-vision-v1.3.'),
      '#default_value' => $config->get('description_model') ?? (parse_url($config->get('description_provider_url') ?? 'https://api.ilmu.ai/v1', PHP_URL_HOST) === 'api.ilmu.ai' ? 'ilmu-vision-v1.3' : 'gpt-4.1-mini'),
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
      ->set('credential_mode', $form_state->getValue('credential_mode'))
      ->set('image_base_url', rtrim((string) $form_state->getValue('image_base_url'), '/'))
      ->set('image_model', $form_state->getValue('image_model'))
      ->set('image_key_env', $form_state->getValue('image_key_env'))
      ->set('description_model', trim((string) $form_state->getValue('description_model')))
      ->set('description_provider_url', rtrim((string) $form_state->getValue('description_provider_url'), '/'))
      ->set('description_key_env', $form_state->getValue('description_key_env'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
