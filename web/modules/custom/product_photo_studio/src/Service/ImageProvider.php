<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\product_photo_studio\Service\ApiKeyResolver;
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
Reconstruct the furniture from the source's visible construction and supplied dimensions. Correct its distorted projection before styling. Render from the same side and intentional elevation, from far enough away for a 200mm full-frame catalog look. Leave room around the whole silhouette unless the source is a deliberate detail. Keep depth readable along the side while reducing enlargement of the nearest corner. For a rectangular bed whose head and foot have equal physical widths, the projected foot width should be at most about 1.2 times the projected head width. Apply this only to corresponding widths across the same product. Keep the actual length, component thickness, headboard height and designed tapers. Render at 4K. Level accidental camera roll.

Preserve material grain, stitching, hardware, colors, bedding and on-product items. Use neutral soft studio light, a classic seamless pure white (#FFFFFF) background and a subtle contact shadow directly beneath the product. Remove the room, tiles and clutter. Give a full-product view breathing room and preserve an intentional detail crop. Compare the result with the source for the same visible side, elevation and silhouette.
PROMPT,
  ];

  private const BED_STUDIO_PROMPT = <<<'PROMPT'
Transform the bed and mattress in the input image into a standardized IKEA-style 3D CGI e-commerce product render on a 100% pure solid white (#FFFFFF) background.

CAMERA & GEOMETRY:
- Lens: 200mm telephoto studio projection (near-orthographic, zero wide-angle distortion, straight verticals).
- Angle: Elevated 22-degree 3/4 view looking slightly down at the mattress.
- Orientation:
  * Standard beds: Foot facing bottom-left, headboard at back-right (footboard on viewer's left, long side rail on viewer's right).
  * Daybeds/sofa-beds (long back rail): Broadside 3/4 angle facing bottom-right.
- Framing: Centered in a 1:1 square canvas with 10% pure white margin on all sides.

SUBJECT & PROPORTIONS:
- Size Lock: Strictly preserve the input's true footprint ratio (keep Single beds narrow ~1:2 width-to-length; keep Queen/King wide). Never widen a Single bed.
- Cleanup: Reconstruct the exact mattress thickness, sheet/fabric pattern, headboard shape, frame material, under-bed drawers, and legs from the input. Smooth messy wrinkles into a taut, tailored finish. Remove all room clutter, walls, floors, loose blankets, and extra pillows.

LIGHTING & BACKGROUND:
- Pure #FFFFFF cutout with crisp edges.
- Bright, even 3D studio global illumination with subtle self-shading in crevices only. Zero floor drop shadows or reflections.
PROMPT;

  private const BED_STUDIO_GUIDE = 'Render the standardized IKEA-style 3D CGI bed view: 200mm near-orthographic projection, 22-degree elevation, standard bed foot facing lower-left with headboard back-right, daybed/sofa-bed broadside 3/4 facing lower-right, 1:1 square canvas with 10% white margin.';

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileSystemInterface $fileSystem,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ApiKeyResolver $credentialResolver,
  ) {}

  public function getPresets(): array {
    return [
      'white' => 'Pure white — perspective-corrected original angle',
    ];
  }

  public function isConfigured(?int $uid = NULL): bool {
    $uid ??= (int) \Drupal::currentUser()->id();
    $config = $this->configFactory->get('product_photo_studio.settings');
    return (bool) $config->get('image_base_url') && $this->credentialResolver->hasCredential('image', $uid);
  }

  public function generate(FileInterface $source, string $preset, array $details = [], ?array $view = NULL): array {
    return $this->generateWithPrompt($source, $this->buildPrompt($preset, $view, $details), $details, $view);
  }

  /**
   * Generates an edit using the merchant's saved photography prompt.
   *
   * The saved prompt fully controls photographic treatment (background,
   * lighting, shadows, presentation). Generic product-fidelity and
   * source-viewpoint rules are appended without overriding it.
   */
  public function generateWithPrompt(FileInterface $source, string $customPrompt, array $details = [], ?array $view = NULL): array {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $apiKey = $this->credentialResolver->getCredential('image', (int) \Drupal::currentUser()->id()) ?? '';
    if ($apiKey === '') {
      throw new \RuntimeException('Your Studio image generation key is not configured. Add it on My API settings.');
    }
    $uri = $source->getFileUri();
    $path = $this->fileSystem->realpath($uri);
    if ($path === FALSE) {
      throw new \RuntimeException('Cannot read the uploaded file.');
    }
    $prompt = $customPrompt . "\n\n" . $this->genericFidelitySpec($view);
    $dimensions = array_intersect_key($details, array_flip(['length_cm', 'width_cm', 'height_cm']));
    $measurements = $this->formatDetails($dimensions);
    if ($measurements !== 'none provided' && ($view['furniture_type'] ?? '') !== 'bed') {
      $prompt .= "\nUse these physical dimensions for the product proportions: " . $measurements . ". Keep measurements off the image.";
    }
    if (\Drupal::state()->get('product_photo_studio.test_mode') === TRUE) {
      // Record the exact prompt and source bytes that would be sent to the
      // editor, then return a deterministic image without contacting any
      // provider. Capturing the bytes catches a swapped photo.
      \Drupal::state()->set('product_photo_studio_test_last_requests', array_merge(
        (array) \Drupal::state()->get('product_photo_studio_test_last_requests', []),
        [['prompt' => $prompt, 'source_bytes' => (string) file_get_contents($path)]]
      ));
      return ['data' => $this->testPng(), 'visual_review' => 'pass'];
    }

    $feedback = '';
    for ($attempt = 0; $attempt < 2; $attempt++) {
      $result = $this->editImage($path, $prompt . $feedback, $apiKey);
      $review = $this->reviewEdit($path, $result['data'], $view, $details);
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
  private function reviewEdit(string $path, string $candidate, ?array $view, array $details = []): array {
    $image = @getimagesizefromstring($candidate);
    if ($image === FALSE) {
      throw new \RuntimeException('Image provider returned unreadable image data.');
    }
    $config = $this->configFactory->get('product_photo_studio.settings');
    $key = $this->credentialResolver->getCredential('description', (int) \Drupal::currentUser()->id());
    $manual = ['verdict' => 'manual'];
    if (!$key) {
      return $manual;
    }

    $instruction = <<<'REVIEW'
Image 1 is the original furniture photo. Image 2 is the candidate catalog edit. Compare their actual pixels. For standard beds, the foot must face the bottom-left, the footboard must appear on the viewer's left, and the long side rail on the viewer's right; daybeds/sofa-beds should use a broadside 3/4 angle facing bottom-right. Also verify the input footprint ratio is preserved without widening a Single bed. Then inspect the candidate for exaggerated foreground size relative to corresponding equal-width parts farther away, warped straight seams, lost product length, altered hardware or bedding, floating feet and remaining room or tiles. Allow natural depth and designed taper, but reject floor drop shadows or reflections for bed renders. If a clear defect is visible, return {"verdict":"retry","reason":"specific visible defect and its correction"}. If the evidence is ambiguous use {"verdict":"manual"}. Otherwise use {"verdict":"pass"}. Return only JSON.
REVIEW;
    $isBed = ($view['furniture_type'] ?? '') === 'bed';
    if ($isBed) {
      $instruction .= "\n" . self::BED_STUDIO_GUIDE . ' Also return camera_elevation_degrees as the apparent downward viewing angle, bed_orientation as standard/daybed, foot_direction as lower-left/other, and white_margin_percent for the smallest horizontal and vertical white margin around the isolated bed. If these cannot be measured reliably, use manual.';
    }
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
          'model' => $this->descriptionModel(),
          'messages' => [['role' => 'user', 'content' => $content]],
        ],
        'timeout' => 60,
      ]);
      $body = json_decode((string) $response->getBody(), TRUE);
      $text = $body['choices'][0]['message']['content'] ?? NULL;
      $review = is_string($text) ? json_decode(trim($text), TRUE) : NULL;
      if (!$isBed && ($review['verdict'] ?? NULL) === 'pass') {
        return ['verdict' => 'pass'];
      }
      if ($isBed && ($review['verdict'] ?? NULL) === 'pass') {
        $elevation = $review['camera_elevation_degrees'] ?? NULL;
        $footDirection = $review['foot_direction'] ?? NULL;
        $margin = $review['white_margin_percent'] ?? NULL;
        if (!is_numeric($elevation) || !is_string($footDirection) || !is_numeric($margin)) {
          return $manual;
        }
        if ($elevation < 16 || $elevation > 28) {
          return ['verdict' => 'retry', 'reason' => 'The camera elevation is not close to 22 degrees. Render the standardized IKEA-style 3D CGI 3/4 view while preserving size classification and materials.'];
        }
        if (($review['bed_orientation'] ?? NULL) === 'standard' && $footDirection !== 'lower-left') {
          return ['verdict' => 'retry', 'reason' => 'The foot is not facing the bottom-left. Rotate the standard bed so the foot faces bottom-left and the headboard sits back right.'];
        }
        if ($margin < 6 || $margin > 14) {
          return ['verdict' => 'retry', 'reason' => 'The white margin is not close to 10%. Center the complete isolated bed on the square canvas with approximately 10% white margin on every side.'];
        }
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
   * Industry-neutral fidelity and viewpoint rules for merchant prompts.
   */
  private function genericFidelitySpec(?array $view): string {
    $lines = [
      'PRODUCT FIDELITY (applies to every product):',
      '- Preserve the actual item shape, proportions, materials, colors, visible details, branding, and label text exactly as shown.',
      '- Do not add, remove, or merge components. Do not hallucinate features.',
      '- Preserve the source viewpoint: a front view stays frontal, a side view stays on the same side, and a detail shot remains a detail shot.',
      '- Correct only distracting perspective distortion evident in the source. Render straight lines straight.',
    ];
    $furnitureType = (string) ($view['furniture_type'] ?? 'other');
    $specialized = match ($furnitureType) {
      'bed' => 'Furniture-specific: preserve the real length-to-width ratio, mattress thickness, headboard silhouette, rail height, leg count and placement, and visible bedding. Preserve the IKEA-style 200mm near-orthographic catalog treatment for beds.',
      'sofa' => 'Furniture-specific: preserve seat count, arm shape, cushion arrangement, upholstery texture, base geometry, and leg placement.',
      'mattress' => 'Furniture-specific: preserve quilting pattern, side panel stitching, piping, corner construction, and label position and text.',
      'chair' => 'Furniture-specific: preserve back height, seat depth, leg angle and count, and upholstery seams.',
      'cabinet', 'table' => 'Furniture-specific: preserve drawer/door counts, panel alignment, handle positions, top thickness, edge profile, apron geometry, and leg taper and placement.',
      default => '',
    };
    if ($specialized !== '') {
      $lines[] = $specialized;
    }
    return implode("\n", $lines);
  }

  /**
   * Assembles the per-source prompt. The source view analysis, when available,
   * is embedded so the output preserves that source's own viewpoint.
   */
  private function buildPrompt(string $preset, ?array $view, array $details = []): string {
    if (($view['furniture_type'] ?? '') === 'bed') {
      return self::BED_STUDIO_PROMPT . "
" . $this->bedAttributeSpec($view);
    }
    $base = self::PROMPTS[$preset] ?? self::PROMPTS['white'];
    if ($view === NULL) {
      // Uncertain view: instruct preservation of whatever the source shows.
      return $base . "\nVIEW AUTHORITY: preserve the view class, camera side, visible faces, and elevation of the supplied source image. Do not rotate the product into a different view and do not default to a three-quarter angle.";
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
    $apiKey = $this->credentialResolver->getCredential('description', (int) \Drupal::currentUser()->id()) ?? '';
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
          'model' => $this->descriptionModel(),
          'messages' => [
            ['role' => 'system', 'content' => 'You analyze product photos for an image editing pipeline. Reply ONLY with compact JSON, no markdown.'],
            ['role' => 'user', 'content' => [
              ['type' => 'text', 'text' => 'Analyze this FURNITURE photo for an image editing pipeline. Reply ONLY with compact JSON, no markdown. Base structure: {"furniture_type":"bed|sofa|cabinet|mattress|chair|table|other","view":"front|rear|side|three-quarter|overhead|detail|unknown","elevation":"low|level|high|unknown","landmarks":"one or two sentences","correction":"one concrete optical correction or retain perspective if balanced","framing":"full product or detail crop"}. If furniture_type is bed, also include exactly: {"bed_orientation":"standard|daybed","footprint_ratio":0.00,"mattress_thickness_cm":0,"headboard":{"shape":"string","height_cm":0,"material":"string","color":"#hex"},"frame":{"material":"string","color":"#hex","drawers":0},"legs":{"style":"string","height_cm":0,"material":"string"},"bedding":{"type":"string","color":"#hex","pattern":"string"}}. Estimate footprint_ratio from visible proportions corrected for perspective (width divided by length); single beds are about 0.43, queen about 0.80, king about 0.94. Estimate measurements from visible scale cues; use 0 for unknown numbers and unknown for unknown strings. Colors must be hex codes sampled from the image. Do not guess absolute dimensions beyond these estimates.'],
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
      ] + $this->normalizeBedAttributes($parsed);
    }
    catch (GuzzleException $e) {
      \Drupal::logger('product_photo_studio')->warning('View analysis failed: @msg', ['@msg' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Normalizes the model's structured bed attributes for prompt assembly.
   */
  private function normalizeBedAttributes(array $parsed): array {
    if (($parsed['furniture_type'] ?? '') !== 'bed') {
      return [];
    }
    $defaults = [
      'bed_orientation' => 'standard',
      'footprint_ratio' => 0.0,
      'mattress_thickness_cm' => 0,
      'headboard' => ['shape' => 'unknown', 'height_cm' => 0, 'material' => 'unknown', 'color' => '#FFFFFF'],
      'frame' => ['material' => 'unknown', 'color' => '#FFFFFF', 'drawers' => 0],
      'legs' => ['style' => 'unknown', 'height_cm' => 0, 'material' => 'unknown'],
      'bedding' => ['type' => 'unknown', 'color' => '#FFFFFF', 'pattern' => 'unknown'],
    ];
    $result = [];
    foreach ($defaults as $key => $default) {
      $value = $parsed[$key] ?? $default;
      $result[$key] = is_array($default) && is_array($value)
        ? array_merge($default, $value)
        : (is_scalar($value) ? $value : $default);
    }
    $result['footprint_ratio'] = (float) $result['footprint_ratio'];
    $result['mattress_thickness_cm'] = (float) $result['mattress_thickness_cm'];
    return $result;
  }

  /**
   * Builds the numeric and structured constraints that lock bed geometry.
   */
  private function bedAttributeSpec(array $view): string {
    $ratio = (float) ($view['footprint_ratio'] ?? 0);
    $orientation = (string) ($view['bed_orientation'] ?? 'standard');
    $mattress = (float) ($view['mattress_thickness_cm'] ?? 0);
    $headboard = (array) ($view['headboard'] ?? []);
    $frame = (array) ($view['frame'] ?? []);
    $legs = (array) ($view['legs'] ?? []);
    $bedding = (array) ($view['bedding'] ?? []);

    $lines = [
      'STRUCTURED SUBJECT LOCK (from image analysis):',
      '- Bed orientation: ' . $orientation,
    ];
    if ($ratio > 0) {
      $lines[] = sprintf('- FOOTPRINT LOCK: width-to-length ratio = %.2f. The rendered bed must visibly preserve this ratio. Never widen a narrow bed.', $ratio);
    }
    if ($mattress > 0) {
      $lines[] = sprintf('- Mattress thickness: approximately %d cm.', (int) round($mattress));
    }
    if (!empty($headboard['shape'])) {
      $lines[] = sprintf('- Headboard: %s shape, %s material, %s color%s.', $headboard['shape'], $headboard['material'] ?? 'unknown', $headboard['color'] ?? '#FFFFFF', ((float) ($headboard['height_cm'] ?? 0)) > 0 ? sprintf(', approximately %d cm high', (int) round((float) $headboard['height_cm'])) : '');
    }
    if (!empty($frame['material'])) {
      $lines[] = sprintf('- Frame: %s material, %s color, %d drawer(s).', $frame['material'], $frame['color'] ?? '#FFFFFF', (int) ($frame['drawers'] ?? 0));
    }
    if (!empty($legs['style'])) {
      $lines[] = sprintf('- Legs: %s style, %s material%s.', $legs['style'], $legs['material'] ?? 'unknown', ((float) ($legs['height_cm'] ?? 0)) > 0 ? sprintf(', approximately %d cm high', (int) round((float) $legs['height_cm'])) : '');
    }
    if (!empty($bedding['type'])) {
      $lines[] = sprintf('- Bedding: %s, %s color, %s pattern.', $bedding['type'], $bedding['color'] ?? '#FFFFFF', $bedding['pattern'] ?? 'unknown');
    }
    return implode("
", $lines);
  }

  public function descriptionModelForTests(): string {
    return $this->descriptionModel();
  }

  private function descriptionModel(): string {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $host = parse_url((string) $config->get('description_provider_url'), PHP_URL_HOST);
    return trim((string) $config->get('description_model')) ?: ($host === 'api.ilmu.ai' ? 'ilmu-vision-v1.3' : 'gpt-4.1-mini');
  }

  public function describe(FileInterface $image, array $details = []): string {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $apiKey = $this->credentialResolver->getCredential('description', (int) \Drupal::currentUser()->id()) ?? '';
    $uri = $image->getFileUri();
    $path = $this->fileSystem->realpath($uri);
    if ($apiKey === '' || $path === FALSE) {
      \Drupal::logger('product_photo_studio')->warning($apiKey === '' ? 'Description skipped: API key unavailable.' : 'Description skipped: source file unavailable.');
      return '';
    }
    $mime = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path) ?: 'image/png';
    $data = base64_encode((string) file_get_contents($path));
    try {
      $response = $this->httpClient->request('POST', $config->get('description_provider_url') . '/chat/completions', [
        'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'],
        'json' => [
          'model' => $this->descriptionModel(),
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
      if (!is_string($text) || trim($text) === '') {
        \Drupal::logger('product_photo_studio')->warning('Description provider returned no text for model @model.', ['@model' => $this->descriptionModel()]);
        return '';
      }
      return trim($text);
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

  /**
   * Returns a deterministic PNG for test mode.
   */
  private function testPng(): string {
    $im = imagecreatetruecolor(64, 64);
    imagefill($im, 0, 0, imagecolorallocate($im, 240, 240, 240));
    ob_start();
    imagepng($im, NULL, 6);
    $data = (string) ob_get_clean();
    imagedestroy($im);
    return $data;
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
   * Delivers an opaque 4K PNG; beds use a square canvas and 10% margin.
   */
  private function prepareCatalogPng(string $data, string $destination, bool $square = FALSE): void {
    $source = @imagecreatefromstring($data);
    if ($source === FALSE) {
      throw new \RuntimeException('Could not decode the generated product photo.');
    }
    $width = imagesx($source);
    $height = imagesy($source);
    if ($square) {
      $canvasSize = 3840;
      $contentSize = (int) floor($canvasSize * 0.90);
      $scale = min($contentSize / $width, $contentSize / $height, 1);
      $scaledWidth = max(1, (int) round($width * $scale));
      $scaledHeight = max(1, (int) round($height * $scale));
      $canvas = imagecreatetruecolor($canvasSize, $canvasSize);
      $canvasWidth = $canvasHeight = $canvasSize;
    }
    else {
      $scale = max(1, 3840 / max($width, $height));
      $scaledWidth = (int) round($width * $scale);
      $scaledHeight = (int) round($height * $scale);
      $canvasWidth = max(2160, $scaledWidth);
      $canvasHeight = max(2160, $scaledHeight);
      $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
    }
    if ($canvas === FALSE) {
      throw new \RuntimeException('Could not allocate the 4K product canvas.');
    }
    // A rectangle paints the blank canvas without a canvas-sized flood-fill buffer.
    imagefilledrectangle($canvas, 0, 0, $canvasWidth - 1, $canvasHeight - 1, imagecolorallocate($canvas, 255, 255, 255));
    $left = intdiv($canvasWidth - $scaledWidth, 2);
    $top = intdiv($canvasHeight - $scaledHeight, 2);
    if (!imagecopyresampled($canvas, $source, $left, $top, 0, 0, $scaledWidth, $scaledHeight, $width, $height)) {
      throw new \RuntimeException('Could not resize the generated product photo.');
    }
    unset($source);
    // GD's PNG encoder can allocate a second full raster. Stream opaque RGB
    // scanlines through zlib so encoding needs only a small strip at a time.
    $stream = fopen($destination, 'wb');
    if ($stream === FALSE) {
      throw new \RuntimeException('Could not open the studio photo for writing.');
    }
    try {
      if (fwrite($stream, "\x89PNG\r\n\x1a\n") !== 8) {
        throw new \RuntimeException('Could not write the studio PNG signature.');
      }
      $this->writePngChunk($stream, 'IHDR', pack('NNCCCCC', $canvasWidth, $canvasHeight, 8, 2, 0, 0, 0));
      $encoder = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 4]);
      if ($encoder === FALSE) {
        throw new \RuntimeException('Could not initialize the studio PNG encoder.');
      }
      $strip = '';
      for ($y = 0; $y < $canvasHeight; $y++) {
        $strip .= "\0";
        for ($x = 0; $x < $canvasWidth; $x++) {
          $rgb = imagecolorat($canvas, $x, $y);
          $strip .= pack('CCC', $rgb >> 16, $rgb >> 8, $rgb);
        }
        $last = $y + 1 === $canvasHeight;
        if ($last || ($y + 1) % 32 === 0) {
          $compressed = deflate_add($encoder, $strip, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH);
          if ($compressed === FALSE) {
            throw new \RuntimeException('Could not encode the studio PNG.');
          }
          if ($compressed !== '') {
            $this->writePngChunk($stream, 'IDAT', $compressed);
          }
          $strip = '';
        }
      }
      $this->writePngChunk($stream, 'IEND', '');
      if (!fflush($stream)) {
        throw new \RuntimeException('Could not flush the studio PNG.');
      }
    }
    catch (\Throwable $error) {
      fclose($stream);
      unlink($destination);
      throw $error;
    }
    fclose($stream);
  }

  private function writePngChunk($stream, string $type, string $data): void {
    $payload = $type . $data;
    $chunk = pack('N', strlen($data)) . $payload . hash('crc32b', $payload, TRUE);
    if (fwrite($stream, $chunk) !== strlen($chunk)) {
      throw new \RuntimeException('Could not write the complete studio PNG.');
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
    $this->prepareCatalogPng($imageData, $destination, ($view['furniture_type'] ?? '') === 'bed');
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
