<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;

final class ProductPhotoStudioController extends ControllerBase {

  public function overview(): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['studio-overview']],
      '#cache' => ['contexts' => ['user.permissions'], 'max-age' => 0],
      'intro' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => $this->t('Create a listing from product photos, or open the photo studio for a single image.')],
    ];
    $actions = [
      'product' => [$this->t('Add Studio Product'), Url::fromRoute('entity.commerce_product.add_form', ['commerce_product_type' => 'studio_single'])],
      'photo' => [$this->t('Start a new photo'), Url::fromRoute('product_photo_studio.generate')],
    ];
    foreach ($actions as $key => [$title, $url]) {
      if ($url->access()) {
        $build[$key] = [
          '#type' => 'link',
          '#title' => $title,
          '#url' => $url,
          '#attributes' => ['class' => $key === 'product' ? ['button', 'button--primary'] : ['button']],
        ];
      }
    }
    return $build;
  }

}
