<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;

/**
 * Lists photography prompt profiles.
 */
final class PromptProfileListBuilder extends ConfigEntityListBuilder {

  public function buildHeader(): array {
    return [
      'label' => $this->t('Category'),
      'enabled' => $this->t('Enabled'),
      'default' => $this->t('Default'),
    ] + parent::buildHeader();
  }

  public function buildRow(EntityInterface $entity): array {
    $defaultId = (string) \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id');
    return [
      'label' => $entity->label(),
      'enabled' => $entity->isEnabled() ? $this->t('Yes') : $this->t('No'),
      'default' => (string) $entity->id() === $defaultId ? $this->t('Yes') : $this->t('No'),
    ] + parent::buildRow($entity);
  }

  public function render(): array {
    $build = parent::render();
    $build['#attached']['library'][] = 'product_photo_studio/studio';

    $build['explanation'] = [
      '#type' => 'item',
      '#title' => $this->t('Default profile'),
      '#markup' => $this->t('Used in the future when no category can be confidently recognized. A disabled or deleted default returns to “No default”.'),
      '#weight' => -10,
    ];

    $profiles = $this->storage->loadMultiple();
    if ($profiles === []) {
      $build['empty_message'] = [
        '#markup' => $this->t('Add a product category to save its studio photography prompt.'),
        '#weight' => -20,
      ];
    }

    $build['default_link'] = [
      '#type' => 'link',
      '#title' => $this->t('Change the default category'),
      '#url' => Url::fromRoute('product_photo_studio.prompt_default'),
      '#weight' => -8,
    ];

    return $build;
  }

}
