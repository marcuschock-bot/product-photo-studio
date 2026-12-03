<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\product_photo_studio\EnvKey;
use Drupal\file\FileInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Calls image-editing and description APIs and saves results as media.
 */
final class ImageProvider {

  private const PROMPTS = [
    'white' => 'TASK: PERSPECTIVE-CORRECTED PRODUCT CATALOG PHOTO. The reference photo is a distorted phone photo taken too close to the product, so the near side appears oversized and the far side appears shrunken. You must RECONSTRUCT the true geometry of the product as it would appear from a far, level camera. GEOMETRY RULES: (1) Simulate a camera positioned 5-6 meters away from the product, at mattress/seat height, with the sensor perfectly level. (2) Use the geometry of a 50mm tilt-shift lens with lens shift — NO wide-angle convergence. (3) The product near-side and far-side must be rendered at NEARLY EQUAL scale — if the front of the product looks bigger than the back in the reference, correct it so both ends read the same size, only minimally foreshortened. (4) All vertical edges perfectly upright and parallel. (5) Preserve the true length-to-width and length-to-height ratios of the product. (6) Compose as a landscape 16:9 side view with the whole product in frame with breathing room. PRODUCT FIDELITY: keep the exact product from the reference — same frame color, wood tone, upholstery fabric, sheet pattern, pillows, stitching, proportions, and every visible detail. Do not restyle, re-dress, or replace anything on the product. BACKGROUND: pure clean white (#ffffff) seamless studio background only. LIGHTING: large even diffused softbox light, gentle contact shadow under the product, neutral white balance, natural colors, f/8 catalog sharpness across the entire product. Render believable fabric weave and wood grain texture. No captions, logos, watermarks, borders, added props, or room decor — product on white only. This is a geometry correction and background replacement task, NOT a creative restyling task.',
  ];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileSystemInterface $fileSystem,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public function getPresets(): array {
    return [
      'white' => 'Pure white — perspective-corrected side view',
    ];
  }

  public function isConfigured(): bool {
    $config = $this->configFactory->get('product_photo_studio.settings');
    return (bool) $config->get('image_base_url') && EnvKey::get((string) $config->get('image_key_env')) !== NULL;
  }

  public function generate(FileInterface $source, string $preset): array {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $apiKey = EnvKey::get((string) $config->get('image_key_env')) ?? '';
    if ($apiKey === '') {
      throw new \RuntimeException('Image API key environment variable is not set.');
    }
    $uri = $source->getFileUri();
    $path = $this->fileSystem->realpath($uri);
    if ($path === FALSE) {
      throw new \RuntimeException('Cannot read the uploaded file.');
    }
    try {
      $endpoint = $config->get('image_base_url') . '/images/edits';
      if (!str_contains($endpoint, '/v1/')) {
        // Older configs used the legacy Pollinations path; normalize it.
        $endpoint = preg_replace('#^(https://[^/]+).*$#', '$1/v1/images/edits', $endpoint);
      }
      $response = $this->httpClient->request('POST', $endpoint, [
        'headers' => ['Authorization' => 'Bearer ' . $apiKey],
        'multipart' => [
          ['name' => 'model', 'contents' => (string) $config->get('image_model')],
          ['name' => 'prompt', 'contents' => self::PROMPTS[$preset] ?? self::PROMPTS['white']],
          ['name' => 'image', 'contents' => fopen($path, 'r'), 'filename' => basename($path), 'headers' => ['Content-Type' => 'image/jpeg']],
        ],
        'timeout' => 300,
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException('Image provider error: ' . $e->getMessage());
    }
    return $this->parseResponse($response);
  }

  public function describe(FileInterface $image, array $details = []): string {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $apiKey = EnvKey::get((string) $config->get('description_key_env')) ?? '';
    $uri = $image->getFileUri();
    $path = $this->fileSystem->realpath($uri);
    if ($apiKey === '' || $path === FALSE) {
      return '';
    }
    $mime = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path) ?: 'image/png';
    $data = base64_encode((string) file_get_contents($path));
    try {
      $response = $this->httpClient->request('POST', $config->get('description_provider_url') . '/chat/completions', [
        'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'],
        'json' => [
          'model' => (string) ($config->get('description_model') ?: 'gpt-4.1-mini'),
          'messages' => [
            ['role' => 'system', 'content' => 'You write concise e-commerce product descriptions for WordPress/WooCommerce product pages. Reply with plain text only.'],
            ['role' => 'user', 'content' => [
              ['type' => 'text', 'text' => sprintf('Write a 60-80 word furniture product description for this product photo. Mention likely use cases. Use ONLY the measurements provided here, do not invent any: %s', $this->formatDetails($details))],
              ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $data]],
            ]],
          ],
        ],
        'timeout' => 60,
      ]);
      $body = (string) $response->getBody();
      $json = json_decode($body, TRUE);
      $text = $json['choices'][0]['message']['content'] ?? NULL;
      return is_string($text) ? trim($text) : '';
    }
    catch (GuzzleException $e) {
      \Drupal::logger('product_photo_studio')->warning('Description API failed: @msg', ['@msg' => $e->getMessage()]);
      return '';
    }
  }

  private function formatDetails(array $details): string {
    $parts = [];
    if (!empty($details['length_cm'])) { $parts[] = 'length ' . $details['length_cm'] . 'cm'; }
    if (!empty($details['width_cm'])) { $parts[] = 'width ' . $details['width_cm'] . 'cm'; }
    if (!empty($details['height_cm'])) { $parts[] = 'height ' . $details['height_cm'] . 'cm'; }
    if (!empty($details['weight_kg'])) { $parts[] = 'weight ' . $details['weight_kg'] . 'kg'; }
    if (!empty($details['material'])) { $parts[] = 'material: ' . $details['material']; }
    return $parts === [] ? 'none provided' : implode('; ', $parts);
  }

  private function parseResponse(ResponseInterface $response): array {
    $contentType = $response->getHeaderLine('Content-Type');
    $body = (string) $response->getBody();
    if (str_starts_with($contentType, 'application/json')) {
      $json = json_decode($body, TRUE);
      $url = $json['data'][0]['url'] ?? NULL;
      $b64 = $json['data'][0]['b64_json'] ?? NULL;
      if (is_string($b64) && $b64 !== '') {
        return ['data' => base64_decode($b64) ?: ''];
      }
      if (is_string($url) && $url !== '') {
        $image = $this->httpClient->request('GET', $url, ['timeout' => 120]);
        return ['data' => (string) $image->getBody()];
      }
      throw new \RuntimeException('Image provider returned no image.');
    }
    return ['data' => $body];
  }

  public function saveToMedia(string $imageData, string $description, array $details = []): ?\Drupal\media\MediaInterface {
    if (strlen($imageData) < 100) {
      throw new \RuntimeException('Image provider returned an invalid image.');
    }
    $directory = 'public://product-photo-studio';
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $filename = 'studio-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.png';
    $destination = $directory . '/' . $filename;
    file_put_contents($destination, $imageData);
    $fileStorage = $this->entityTypeManager->getStorage('file');
    /** @var \Drupal\file\FileInterface $file */
    $file = $fileStorage->create(['uri' => $destination, 'status' => 1, 'uid' => \Drupal::currentUser()->id()]);
    $file->save();
    $mediaStorage = $this->entityTypeManager->getStorage('media');
    /** @var \Drupal\media\MediaInterface $media */
    $media = $mediaStorage->create([
      'bundle' => 'image',
      'uid' => \Drupal::currentUser()->id(),
      'status' => 0,
      'field_studio_generated' => 1,
      'name' => mb_substr(preg_split('/[.\n]/', $description, 2)[0] ?: 'Studio product photo', 0, 255),
      'field_media_image' => [
        'target_id' => $file->id(),
        'alt' => mb_substr($description !== '' ? $description : 'Studio product photo', 0, 512),
        'title' => 'Product Photo Studio',
      ],
    ]);
    $media->save();
    return $media;
  }

}
