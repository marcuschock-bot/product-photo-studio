<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Entity\EntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Delete confirmation for a prompt profile.
 */
final class PromptProfileDeleteForm extends EntityConfirmFormBase {

  public function getQuestion(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('Delete the %label category?', ['%label' => $this->entity->label()]);
  }

  public function getCancelUrl(): \Drupal\Core\Url {
    return $this->entity->toUrl('collection');
  }

  public function getConfirmText(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('Delete');
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $label = $this->entity->label();
    $profileId = (string) $this->entity->id();

    // Clear the default if it pointed at this profile, before deletion.
    $settings = \Drupal::configFactory()->getEditable('product_photo_studio.prompt_settings');
    if ((string) $settings->get('default_profile_id') === $profileId) {
      $settings->set('default_profile_id', '')->save();
    }

    $this->entity->delete();

    $this->messenger()->addStatus($this->t('Deleted the %label category.', ['%label' => $label]));
    $form_state->setRedirect('entity.product_studio_prompt_profile.collection');
  }

}
