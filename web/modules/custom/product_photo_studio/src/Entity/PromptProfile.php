<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;

/**
 * Defines a product photography prompt profile.
 *
 * @ConfigEntityType(
 *   id = "product_studio_prompt_profile",
 *   label = @Translation("Prompt profile"),
 *   label_collection = @Translation("Prompt profiles"),
 *   label_singular = @Translation("prompt profile"),
 *   label_plural = @Translation("prompt profiles"),
 *   handlers = {
 *     "list_builder" = "Drupal\product_photo_studio\PromptProfileListBuilder",
 *     "form" = {
 *       "add" = "Drupal\product_photo_studio\Form\PromptProfileForm",
 *       "edit" = "Drupal\product_photo_studio\Form\PromptProfileForm",
 *       "delete" = "Drupal\product_photo_studio\Form\PromptProfileDeleteForm",
 *     },
 *   },
 *   admin_permission = "manage product photo studio prompt settings",
 *   config_prefix = "prompt_profile",
 *   config_export = {"id", "label", "recognitionDescription", "prompt", "enabled"},
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "label",
 *   },
 *   links = {
 *     "collection" = "/admin/commerce/config/product-studio/prompt-settings",
 *     "add-form" = "/admin/commerce/config/product-studio/prompt-settings/add",
 *     "edit-form" = "/admin/commerce/config/product-studio/prompt-settings/{product_studio_prompt_profile}/edit",
 *     "delete-form" = "/admin/commerce/config/product-studio/prompt-settings/{product_studio_prompt_profile}/delete",
 *   },
 * )
 */
final class PromptProfile extends ConfigEntityBase {

  protected string $id = '';

  protected string $label = '';

  protected string $recognitionDescription = '';

  protected string $prompt = '';

  protected bool $enabled = TRUE;

  public function getRecognitionDescription(): string {
    return $this->recognitionDescription;
  }

  public function getPrompt(): string {
    return $this->prompt;
  }

  public function isEnabled(): bool {
    return $this->enabled;
  }

  public function setEnabled(bool $enabled): void {
    $this->enabled = $enabled;
  }

  public function setLabel(string $label): void {
    $this->label = $label;
  }

  public function setPrompt(string $prompt): void {
    $this->prompt = $prompt;
  }

  public function setRecognitionDescription(string $description): void {
    $this->recognitionDescription = $description;
  }

}
