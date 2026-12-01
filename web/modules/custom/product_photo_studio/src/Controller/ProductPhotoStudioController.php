<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\product_photo_studio\Service\ImageProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ProductPhotoStudioController extends ControllerBase {

  public function __construct(private readonly ImageProvider $provider) {}

  public static function create(ContainerInterface $container): static {
    return new self($container->get('product_photo_studio.image_provider'));
  }

  public function overview(): array {
    $configured = $this->provider->isConfigured();
    $status = $configured
      ? '<p class="product-photo-studio__status">✅ Image provider is configured.</p>'
      : '<p class="product-photo-studio__status">⚠️ Set your image API key environment variable first (see Admin → Configuration → Media → Product Photo Studio).</p>';

    return [
      '#markup' => '<h1>Product Photo Studio</h1><p>Upload product photos, choose a studio style, and generate shop-ready images with AI-written descriptions.</p>' . $status . '<p><a class="button button--primary" href="/product-studio/generate">Start a new photo</a></p>',
      '#cache' => ['max-age' => 0],
    ];
  }

}
