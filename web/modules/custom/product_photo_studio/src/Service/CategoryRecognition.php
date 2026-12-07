<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\product_photo_studio\Entity\PromptProfile;
use Drupal\file\FileInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Recognizes the merchant's configured category for a batch of photos.
 */
final class CategoryRecognition {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Loads all enabled prompt profiles.
   *
   * @return \Drupal\product_photo_studio\Entity\PromptProfile[]
   */
  public function loadEnabledProfiles(): array {
    $profiles = $this->entityTypeManager
      ->getStorage('product_studio_prompt_profile')
      ->loadByProperties(['enabled' => TRUE]);
    return array_filter($profiles, static fn($p) => $p instanceof PromptProfile);
  }

  /**
   * Loads the enabled default profile, if one is usable.
   */
  public function loadDefaultProfile(): ?PromptProfile {
    $defaultId = (string) \Drupal::config('product_photo_studio.prompt_settings')->get('default_profile_id');
    if ($defaultId === '') {
      return NULL;
    }
    $profile = $this->entityTypeManager
      ->getStorage('product_studio_prompt_profile')
      ->load($defaultId);
    return $profile instanceof PromptProfile && $profile->isEnabled() ? $profile : NULL;
  }

  /**
   * Recognizes one category for a batch of photos of the same item.
   *
   * @param \Drupal\file\FileInterface[] $files
   *
   * @return array{status: string, profile_id?: string, reason?: string}
   */
  public function recognize(array $files): array {
    $profiles = $this->loadEnabledProfiles();
    if ($profiles === []) {
      return ['status' => 'no_profiles'];
    }

    $content = [
      ['type' => 'text', 'text' => $this->instruction($profiles)],
    ];
    foreach ($files as $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      $path = \Drupal::service('file_system')->realpath($file->getFileUri());
      if ($path === FALSE) {
        continue;
      }
      $mime = mime_content_type($path) ?: 'image/jpeg';
      $data = base64_encode((string) file_get_contents($path));
      $content[] = [
        'type' => 'image_url',
        'image_url' => ['url' => 'data:' . $mime . ';base64,' . $data],
      ];
    }
    if (count($content) === 1) {
      return ['status' => 'error', 'reason' => 'No readable images were provided.'];
    }

    $config = \Drupal::config('product_photo_studio.settings');
    $apiKey = \Drupal::service('product_photo_studio.api_key_resolver')->getCredential('description', (int) \Drupal::currentUser()->id()) ?? '';
    if ($apiKey === '') {
      return ['status' => 'error', 'reason' => 'Description API key environment variable is not set.'];
    }

    try {
      $response = $this->httpClient->request('POST', $config->get('description_provider_url') . '/chat/completions', [
        'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'],
        'json' => [
          'model' => $this->descriptionModel(),
          'messages' => [
            ['role' => 'system', 'content' => 'You classify product photos for an image editing pipeline. Reply ONLY with compact JSON, no markdown.'],
            ['role' => 'user', 'content' => $content],
          ],
        ],
        'timeout' => 60,
      ]);
      $body = json_decode((string) $response->getBody(), TRUE);
      $text = $body['choices'][0]['message']['content'] ?? NULL;
      if (!is_string($text) || trim($text) === '') {
        return ['status' => 'error', 'reason' => 'The recognition provider returned no text.'];
      }
      $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)));
      $parsed = json_decode($text, TRUE);
      if (!is_array($parsed)) {
        return ['status' => 'error', 'reason' => 'The recognition provider returned invalid JSON.'];
      }

      $status = (string) ($parsed['status'] ?? '');
      $profileId = isset($parsed['profile_id']) ? (string) $parsed['profile_id'] : '';
      // Server-side validation: only a currently enabled profile is accepted.
      if ($status === 'match') {
        $profile = $profiles[$profileId] ?? NULL;
        if ($profile instanceof PromptProfile) {
          return ['status' => 'match', 'profile_id' => $profileId];
        }
        return ['status' => 'no_clear_match'];
      }
      if ($status === 'conflict') {
        return ['status' => 'conflict', 'reason' => (string) ($parsed['reason'] ?? 'The photos appear to show different items.')];
      }
      if ($status === 'no_clear_match') {
        return ['status' => 'no_clear_match'];
      }
      return ['status' => 'error', 'reason' => 'The recognition provider returned an unrecognized result.'];
    }
    catch (GuzzleException $e) {
      return ['status' => 'error', 'reason' => 'Recognition API failed: ' . $e->getMessage()];
    }
  }

  private function descriptionModel(): string {
    $config = $this->configFactory->get('product_photo_studio.settings');
    $host = parse_url((string) $config->get('description_provider_url'), PHP_URL_HOST);
    return (string) ($config->get('description_model') ?: ($host === 'api.ilmu.ai' ? 'ilmu-vision-v1.3' : 'gpt-4.1-mini'));
  }

  private function instruction(array $profiles): string {
    $choices = [];
    foreach ($profiles as $profile) {
      $choices[] = sprintf(
        '- id: %s; name: %s; how to recognize: %s',
        $profile->id(),
        $profile->label(),
        $profile->getRecognitionDescription() ?: '(no recognition description provided)'
      );
    }
    return "All supplied images are views of ONE catalog item. Choose exactly one category from this merchant's configured list:\n"
      . implode("\n", $choices)
      . "\n\nRespect the merchant's category boundaries: identifying only a broad type (for example 'footwear' when Running Shoes and Leather Boots are separate) is not a clear match. If the photos do not show enough evidence to distinguish the categories, return no_clear_match. If the images clearly show different items, return conflict.\n"
      . 'Reply ONLY as JSON: {"status":"match|no_clear_match|conflict|error","profile_id":"<chosen id when match, otherwise empty>","reason":"<short explanation>"}';
  }

}
