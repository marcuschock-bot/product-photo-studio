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
    'white' => <<<'PROMPT'
Edit the primary photo into one premium furniture catalog photograph that replicates the optical character of a 200mm telephoto lens on a full-frame camera, shot from approximately 6-10 meters away and framed tight. Apply the compression of a 200mm lens: strongly reduced near-to-far size differences, minimal converging verticals, edges of equal physical length rendered at nearly equal scale, and very shallow natural perspective distortion. Keep the same visible faces, elevation and framing intent as the source. Create a high-resolution 4K catalog photograph. Level accidental roll and straighten bowed edges only where the underlying parts are straight. Preserve deliberate curves, tapers, padding, proportions and component thickness. The result should read as a flat, honest, catalog-grade elevation of the product with only subtle depth cues — the unmistakable look of furniture photographed by a long lens from far away.

Preserve material grain, stitching, hardware, colors, bedding and on-product items. Use neutral soft studio light, a classic seamless pure white (#FFFFFF) background and a subtle contact shadow directly beneath the product. Remove the room, tiles and clutter. Give a full-product view breathing room and preserve an intentional detail crop. Compare the result with the source for the same visible side, elevation and silhouette.
PROMPT,
  ];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileSystemInterface $fileSystem,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public function getPresets(): array {
    return [
      'white' => 'Pure white — perspective-corrected original angle',
    ];
  }

  public function isConfigured(): bool {
    $config = $this->configFactory->get('product_photo_studio.settings');
    return (bool) $config->get('image_base_url') && EnvKey::get((string) $config->get('image_key_env')) !== NULL;
  }

  public function generate(FileInterface $source, string $preset, array $details = [], ?array $view = NULL): array {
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
    $prompt = $this->buildPrompt($preset, $view);
    $dimensions = array_intersect_key($details, array_flip(['length_cm', 'width_cm', 'height_cm']));
    $measurements = $this->formatDetails($dimensions);
    if ($measurements !== 'none provided') {
      $prompt .= "\nUse these physical dimensions for the product proportions: " . $measurements . ". Keep measurements off the image.";
    }
    $feedback = '';
    for ($attempt = 0; $attempt < 2; $attempt++) {
      $result = $this->editImage($path, $prompt . $feedback, $apiKey);
      $review = $this->reviewEdit($path, $result['data']);
      if ($review['verdict'] !== 'retry') {
        $result['visual_review'] = $review['verdict'];
        return $result;
      }
      $feedback = "\nCorrect this observed defect in the previous attempt: " . $review['reason'];
    }
    throw new \RuntimeException('Visual review rejected the second edit: ' . $review['reason']);
  }

  private function editImage(string $path, string $prompt, string $apiKey): array {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $baseUrl = rtrim((string) $config->get('image_base_url'), '/');
    $model = (string) $config->get('image_model');
    $endpoint = $baseUrl . '/images/edits';
    if (!str_contains($endpoint, '/v1/')) {
      // Older configs used the legacy Pollinations path; normalize it.
      $endpoint = preg_replace('#^(https://[^/]+).*$', '$1/v1/images/edits', $endpoint);
    }
    try {
      $mimeType = mime_content_type($path) ?: 'application/octet-stream';
      $sourceBytes = (string) file_get_contents($path);
      $isOpenAi = str_contains($baseUrl, 'api.openai.com');
      if ($isOpenAi) {
        // Current OpenAI contract: JSON body with image references.
        $response = $this->httpClient->request('POST', $endpoint, [
          'headers' => [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
          ],
          'json' => [
            'model' => $model,
            'prompt' => $prompt,
            'images' => [
              ['image_url' => 'data:' . $mimeType . ';base64,' . base64_encode($sourceBytes)],
            ],
            'size' => '3840x2160',
            'quality' => 'high',
          ],
          'timeout' => 300,
        ]);
      }
      else {
        // Pollinations and other OpenAI-compatible providers: multipart form.
        $response = $this->httpClient->request('POST', $endpoint, [
          'headers' => ['Authorization' => 'Bearer ' . $apiKey],
          'multipart' => [
            ['name' => 'model', 'contents' => $model],
            ['name' => 'prompt', 'contents' => $prompt],
            ['name' => 'image', 'contents' => fopen($path, 'r'), 'filename' => basename($path), 'headers' => ['Content-Type' => $mimeType]],
          ],
          'timeout' => 300,
        ]);
      }
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException('Image provider error: ' . $e->getMessage());
    }
    return $this->parseResponse($response);
  }


  /**
   * Compares the rendered pixels against the original before saving a draft.
   */
  private function reviewEdit(string $path, string $candidate): array {
    $image = @getimagesizefromstring($candidate);
    if ($image === FALSE) {
      throw new \RuntimeException('Image provider returned unreadable image data.');
    }
    $config = $this->configFactory->get('product_photo_studio.settings');
    $key = EnvKey::get((string) $config->get('description_key_env'));
    $manual = ['verdict' => 'manual'];
    if (!$key) {
      return $manual;
    }

    $instruction = <<<'REVIEW'
Image 1 is the original furniture photo. Image 2 is the candidate catalog edit. Compare their actual pixels. First compare visible faces, the near corner, image-left/right rail, camera elevation and crop. A centered bed from the foot should still have the headboard directly behind the footboard. Opposite corner shots must retain their own rail. Then inspect the candidate for exaggerated foreground size relative to corresponding equal-width parts farther away, warped straight seams, lost product length, altered hardware or bedding, floating feet and remaining room or tiles. Allow natural depth, designed taper and contact shadows. If a clear defect is visible, return {"verdict":"retry","reason":"specific visible defect and its correction"}. If the evidence is ambiguous use {"verdict":"manual"}. Otherwise use {"verdict":"pass"}. Return only JSON.
REVIEW;
    $content = [['type' => 'text', 'text' => $instruction]];
    $source = file_get_contents($path);
    if ($source === FALSE) {
      return $manual;
    }
    foreach ([[mime_content_type($path), $source], [$image['mime'], $candidate]] as [$mime, $bytes]) {
      $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes)]];
    }
    try {
      $response = $this->httpClient->request('POST', $config->get('description_provider_url') . '/chat/completions', [
        'headers' => ['Authorization' => 'Bearer ' . $key],
        'json' => [
          'model' => $config->get('description_model') ?: 'gpt-4.1-mini',
          'messages' => [['role' => 'user', 'content' => $content]],
        ],
        'timeout' => 60,
      ]);
      $body = json_decode((string) $response->getBody(), TRUE);
      $text = $body['choices'][0]['message']['content'] ?? NULL;
      $review = is_string($text) ? json_decode(trim($text), TRUE) : NULL;
      if (($review['verdict'] ?? NULL) === 'pass') {
        return ['verdict' => 'pass'];
      }
      if (($review['verdict'] ?? NULL) === 'retry' && is_string($review['reason'] ?? NULL) && trim($review['reason']) !== '') {
        return ['verdict' => 'retry', 'reason' => mb_substr(trim($review['reason']), 0, 600)];
      }
    }
    catch (GuzzleException $e) {
      \Drupal::logger('product_photo_studio')->warning('Visual comparison unavailable. The draft requires manual review.');
    }
    return $manual;
  }

  /**
   * Assembles the per-source prompt. The source view analysis, when available,
   * is embedded so the output preserves that source's own viewpoint.
   */
  private function buildPrompt(string $preset, ?array $view): string {
    $base = self::PROMPTS[$preset] ?? self::PROMPTS['white'];
    if ($view === NULL) {
      // Uncertain view: instruct preservation of whatever the source shows.
      return $base . "\nVIEW AUTHORITY: preserve the exact viewpoint, camera side, visible faces, and elevation of the supplied source image. Do not rotate the product into a different view and do not default to a three-quarter angle.";
    }
    $viewText = match ($view['view']) {
      'front' => 'Straight-on front view of the product, centered.',
      'rear' => 'Straight-on rear view of the product, centered.',
      'side' => 'Broadside side view showing the long side.',
      'overhead' => 'Overhead view looking down at the product.',
      'detail' => 'Close-up detail crop of the visible feature.',
      'three-quarter' => 'Three-quarter view from the same corner, with the same visible rail or side.',
      default => 'Follow the visible faces and their positions in the source.',
    };
    $elevation = match ($view['elevation']) {
      'low' => 'Low camera, near product-base height.',
      'high' => 'Elevated camera looking down at the product.',
      'level' => 'Level camera at product height.',
      default => 'Match the source elevation.',
    };
    $framing = str_contains(strtolower($view['framing'] ?? ''), 'detail')
      ? 'Detail crop framing matching the source.'
      : 'Full-product catalog framing with breathing room.';
    $correction = trim((string) ($view['correction'] ?? ''));
    $landmarks = trim((string) ($view['landmarks'] ?? ''));
    $fidelity = match ($view['furniture_type'] ?? 'other') {
      'bed' => 'Furniture type: BED. Preserve the real length relative to width, mattress thickness, headboard height and silhouette, rail height, leg count and placement, and the relationship between footboard, rails, and headboard. Preserve visible bedding, pillows, and on-bed items exactly as supplied.',
      'sofa' => 'Furniture type: SOFA. Preserve the actual seat count, arm shape, cushion arrangement and count, upholstery texture, base geometry, and leg placement.',
      'cabinet' => 'Furniture type: CABINET. Preserve drawer and door counts, panel alignment, handle positions, and carcass proportions.',
      'mattress' => 'Furniture type: MATTRESS. Preserve quilting pattern, side panel stitching, piping, corner construction, and the label position and text.',
      'chair' => 'Furniture type: CHAIR. Preserve back height, seat depth, leg angle and count, and upholstery seams.',
      'table' => 'Furniture type: TABLE. Preserve top thickness, edge profile, apron geometry, and leg taper and placement.',
      default => 'Preserve the product\'s component counts, proportions, and construction relationships.',
    };

    return "FURNITURE CATALOG EDIT\n" . $fidelity
      . "\n\nVIEW TO PRESERVE\nExpected view: " . $viewText . "\nCamera elevation: " . $elevation
      . "\nVisible faces and landmarks: " . ($landmarks !== '' ? $landmarks : 'as visible in the source image')
      . "\nFraming intent: " . $framing
      . "\nOptical correction for this photo: " . ($correction ?: 'Correct only distortion evident in this source.')
      . "\n" . $base
      . "\nKeep the camera on the same side of the product and preserve the view class. Maintain the same near corner, visible long side, and direction of depth. Make small leveling corrections only. Before finalizing, verify the view and silhouette match this specification; if the output rotated to a different view, correct it.";
  }

  public function analyzeView(FileInterface $source): ?array {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $apiKey = EnvKey::get((string) $config->get('description_key_env')) ?? '';
    $path = $this->fileSystem->realpath($source->getFileUri());
    if ($apiKey === '' || $path === FALSE) {
      return NULL;
    }
    $mime = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path) ?: 'image/jpeg';
    $data = base64_encode((string) file_get_contents($path));
    try {
      $response = $this->httpClient->request('POST', $config->get('description_provider_url') . '/chat/completions', [
        'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'],
        'json' => [
          'model' => (string) ($config->get('description_model') ?: 'gpt-4.1-mini'),
          'messages' => [
            ['role' => 'system', 'content' => 'You analyze product photos for an image editing pipeline. Reply ONLY with compact JSON, no markdown.'],
            ['role' => 'user', 'content' => [
              ['type' => 'text', 'text' => 'Analyze this FURNITURE photo for an image editing pipeline. First identify the furniture type (bed, sofa, cabinet, mattress, chair, table, other). Then determine the camera viewpoint relative to the product. Reply exactly as JSON: {"furniture_type":"bed|sofa|cabinet|mattress|chair|table|other","view":"front|rear|side|three-quarter|overhead|detail|unknown","elevation":"low|level|high|unknown","landmarks":"one or two sentences using image-left and image-right, naming the furniture parts visible (headboard, footboard, armrest, seat rail, drawer face, door panel)","correction":"one concrete optical correction based on visible product edges, or retain perspective if balanced","framing":"full product or detail crop"}. For a bed: a centered footboard with the headboard directly behind it is front-facing even when the mattress top is visible; name which long rail is visible. For a sofa or chair: name the armrest and seat orientation. For a cabinet: name the door/drawer faces visible. Use unknown when evidence is weak. Do not guess product dimensions.'],
              ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $data]],
            ]],
          ],
        ],
        'timeout' => 60,
      ]);
      $json = json_decode((string) $response->getBody(), TRUE);
      $text = $json['choices'][0]['message']['content'] ?? NULL;
      if (!is_string($text)) {
        return NULL;
      }
      $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)));
      $parsed = json_decode($text, TRUE);
      if (!is_array($parsed) || !isset($parsed['view'])) {
        return NULL;
      }
      return [
        'furniture_type' => (string) ($parsed['furniture_type'] ?? 'other'),
        'view' => (string) $parsed['view'],
        'elevation' => (string) ($parsed['elevation'] ?? 'unknown'),
        'correction' => is_string($parsed['correction'] ?? NULL) ? $parsed['correction'] : '',
        'landmarks' => (string) ($parsed['landmarks'] ?? ''),
        'framing' => (string) ($parsed['framing'] ?? 'full product'),
      ];
    }
    catch (GuzzleException $e) {
      \Drupal::logger('product_photo_studio')->warning('View analysis failed: @msg', ['@msg' => $e->getMessage()]);
      return NULL;
    }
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

  /**
   * Delivers an opaque PNG at 4K UHD or larger in the original orientation.
   */
  private function prepareCatalogPng(string $data): string {
    $source = @imagecreatefromstring($data);
    if ($source === FALSE) {
      throw new \RuntimeException('Could not decode the generated product photo.');
    }
    $width = imagesx($source);
    $height = imagesy($source);
    $scale = max(1, 3840 / max($width, $height));
    $scaledWidth = (int) round($width * $scale);
    $scaledHeight = (int) round($height * $scale);
    $canvasWidth = max(2160, $scaledWidth);
    $canvasHeight = max(2160, $scaledHeight);
    $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
    if ($canvas === FALSE) {
      throw new \RuntimeException('Could not allocate the 4K product canvas.');
    }
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    $left = intdiv($canvasWidth - $scaledWidth, 2);
    $top = intdiv($canvasHeight - $scaledHeight, 2);
    if (!imagecopyresampled($canvas, $source, $left, $top, 0, 0, $scaledWidth, $scaledHeight, $width, $height)) {
      throw new \RuntimeException('Could not resize the generated product photo.');
    }
    unset($source);
    ob_start();
    try {
      if (!imagepng($canvas, NULL, 4)) {
        throw new \RuntimeException('Could not encode the studio PNG.');
      }
      return (string) ob_get_contents();
    }
    finally {
      ob_end_clean();
    }
  }

  public function saveToMedia(string $imageData, string $description, array $details = [], ?FileInterface $source = NULL, ?array $view = NULL): ?\Drupal\media\MediaInterface {
    if (strlen($imageData) < 100) {
      throw new \RuntimeException('Image provider returned an invalid image.');
    }
    $directory = 'public://product-photo-studio';
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    // Bind the output filename to its source FID and input position when
    // available, so concurrent generations cannot overwrite or misassociate.
    $sourceTag = $source !== NULL ? '-src' . $source->id() : '';
    $viewParts = array_filter([
      (string) ($view['furniture_type'] ?? ''),
      (string) ($view['view'] ?? ''),
    ]);
    $viewTag = $viewParts !== [] ? '-' . preg_replace('/[^a-z0-9]+/i', '-', strtolower(implode('-', $viewParts))) : '';
    $filename = 'studio-' . date('Ymd-His') . $sourceTag . $viewTag . '-' . bin2hex(random_bytes(4)) . '.png';
    $destination = $directory . '/' . $filename;
    $imageData = $this->prepareCatalogPng($imageData);
    if (file_put_contents($destination, $imageData) !== strlen($imageData)) {
      throw new \RuntimeException('Could not save the complete 4K studio photo.');
    }
    $fileStorage = $this->entityTypeManager->getStorage('file');
    /** @var \Drupal\file\FileInterface $file */
    $file = $fileStorage->create(['uri' => $destination, 'status' => 1, 'uid' => \Drupal::currentUser()->id()]);
    $file->save();
    $mediaStorage = $this->entityTypeManager->getStorage('media');
    /** @var \Drupal\media\MediaInterface $media */
    $viewSuffixParts = array_filter([
      (string) ($view['furniture_type'] ?? ''),
      (string) ($view['view'] ?? ''),
    ]);
    $viewSuffix = $viewSuffixParts !== [] ? ' (' . implode(' ', $viewSuffixParts) . ')' : '';
    $media = $mediaStorage->create([
      'bundle' => 'image',
      'uid' => \Drupal::currentUser()->id(),
      'status' => 0,
      'field_studio_generated' => 1,
      'name' => mb_substr(preg_split('/[.\n]/', $description, 2)[0] ?: 'Studio product photo', 0, 255 - strlen($viewSuffix)) . $viewSuffix,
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
