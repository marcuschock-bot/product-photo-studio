<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Url;

/**
 * Lists the merchant's photography categories and recognition hints.
 */
final class PromptProfileListBuilder extends ConfigEntityListBuilder {

  public function render(): array {
    $settings = \Drupal::config('product_photo_studio.prompt_settings');
    $default = $this->storage->load($settings->get('default_profile_id') ?: '');
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['studio-prompt-settings']],
      '#attached' => ['library' => ['product_photo_studio/studio']],
      '#cache' => [
        'tags' => array_merge($this->entityType->getListCacheTags(), $settings->getCacheTags()),
        'contexts' => $this->entityType->getListCacheContexts(),
      ],
    ];
    $build['default'] = [
      '#type' => 'inline_template',
      '#template' => '<section class="studio-prompt-default"><div><h2>{{ heading }}</h2><p>{{ explanation }}</p></div>{{ link }}</section>',
      '#context' => [
        'heading' => $this->t('Default category: @name', ['@name' => $default ? $default->label() : $this->t('None')]),
        'explanation' => $this->t('Choose which prompt to use when a photo has no clear category match.'),
        'link' => ['#type' => 'link', '#title' => $this->t('Change default'), '#url' => Url::fromRoute('product_photo_studio.prompt_default')],
      ],
    ];
    $build['add'] = [
      '#type' => 'link',
      '#title' => $this->t('Add category'),
      '#url' => Url::fromRoute('entity.product_studio_prompt_profile.add_form'),
      '#attributes' => ['class' => ['studio-prompt-add']],
    ];
    $build['cards'] = ['#type' => 'container', '#attributes' => ['class' => ['studio-prompt-grid']]];
    $profiles = $this->load();
    foreach ($profiles as $profile) {
      $build['cards']['profile_' . $profile->id()] = [
        '#type' => 'inline_template',
        '#template' => '<article class="studio-prompt-card"><span class="studio-prompt-state {{ enabled ? "is-enabled" : "" }}">{{ status }}</span><h2>{{ title }}</h2><p>{{ hint }}</p><footer>{{ edit }} {{ delete }}</footer></article>',
        '#context' => [
          'title' => $profile->label(),
          'hint' => $profile->getRecognitionDescription(),
          'enabled' => $profile->isEnabled(),
          'status' => $profile->isEnabled() ? $this->t('Enabled') : $this->t('Disabled'),
          'edit' => $profile->toLink($this->t('Edit prompt'), 'edit-form')->toRenderable(),
          'delete' => $profile->toLink($this->t('Delete'), 'delete-form')->toRenderable(),
        ],
      ];
    }
    if ($profiles === []) {
      $build['empty'] = ['#markup' => $this->t('Add a product category to save its studio photography prompt.')];
    }
    if ($this->limit) {
      $build['pager'] = ['#type' => 'pager'];
    }
    return $build;
  }

}
