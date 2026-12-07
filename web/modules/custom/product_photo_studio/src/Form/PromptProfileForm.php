<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\product_photo_studio\Entity\PromptProfile;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Add/edit form for a prompt profile.
 */
final class PromptProfileForm extends EntityForm {

  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $form['#attached']['library'][] = 'product_photo_studio/studio';
    $form['#attributes']['class'][] = 'studio-prompt-editor';
    /** @var \Drupal\product_photo_studio\Entity\PromptProfile $profile */
    $profile = $this->entity;

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Category name'),
      '#required' => TRUE,
      '#default_value' => $profile->label(),
      '#description' => $this->t('Examples: Sofas, Mattresses, Dining Tables.'),
    ];

    $form['recognition_description'] = [
      '#type' => 'textfield',
      '#title' => $this->t('How to recognize this category'),
      '#default_value' => $profile->getRecognitionDescription(),
      '#description' => $this->t('For example: Upholstered seating with a backrest and arms.'),
      '#maxlength' => 255,
    ];

    $form['prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Photography prompt'),
      '#required' => TRUE,
      '#rows' => 12,
      '#default_value' => $profile->getPrompt(),
      '#description' => $this->t('Describe the background, lighting, and product details the studio photo should preserve.'),
    ];

    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $profile->isNew() ? TRUE : $profile->isEnabled(),
    ];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $name = trim((string) $form_state->getValue('label', ''));
    $prompt = trim((string) $form_state->getValue('prompt', ''));

    if ($name === '') {
      $form_state->setErrorByName('label', $this->t('Category name is required.'));
    }

    if ($prompt === '') {
      $form_state->setErrorByName('prompt', $this->t('Photography prompt is required.'));
    }

    $storage = $this->entityTypeManager->getStorage('product_studio_prompt_profile');
    $existing = $storage->loadByProperties(['label' => $name]);
    foreach ($existing as $other) {
      if (mb_strtolower(trim((string) $other->label())) === mb_strtolower($name)
        && (string) $other->id() !== (string) $this->entity->id()) {
        $form_state->setErrorByName('label', $this->t('A category named %name already exists.', ['%name' => $name]));
        break;
      }
    }
  }

  public function save(array $form, FormStateInterface $form_state): void {
    /** @var \Drupal\product_photo_studio\Entity\PromptProfile $profile */
    $profile = $this->entity;

    $profile->setLabel(trim((string) $form_state->getValue('label', '')));
    $profile->setRecognitionDescription(trim((string) $form_state->getValue('recognition_description', '')));
    $profile->setPrompt((string) $form_state->getValue('prompt', ''));
    $profile->setEnabled((bool) $form_state->getValue('enabled', FALSE));

    if ($profile->isNew()) {
      // Stable machine ID generated once from the original label.
      $machineName = mb_strtolower(trim($profile->label()));
      $machineName = preg_replace('/[^a-z0-9]+/', '_', $machineName) ?? 'profile';
      $machineName = trim($machineName, '_');
      if ($machineName === '' || !preg_match('/^[a-z0-9_]+$/', $machineName)) {
        $machineName = 'profile_' . substr(hash('sha256', $profile->label()), 0, 8);
      }
      $candidate = $machineName;
      $suffix = 1;
      $storage = $this->entityTypeManager->getStorage('product_studio_prompt_profile');
      while ($storage->load($candidate) !== NULL) {
        $candidate = $machineName . '_' . ++$suffix;
      }
      $profile->set('id', $candidate);
    }

    $status = $profile->save();

    // A disabled profile can no longer be the default.
    if (!$profile->isEnabled()) {
      $settings = \Drupal::configFactory()->getEditable('product_photo_studio.prompt_settings');
      if ((string) $settings->get('default_profile_id') === (string) $profile->id()) {
        $settings->set('default_profile_id', '')->save();
      }
    }

    $this->messenger()->addStatus($this->t('Saved the %label category.', ['%label' => $profile->label()]));
    $form_state->setRedirect('entity.product_studio_prompt_profile.collection');
  }

}
