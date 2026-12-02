<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * WordPress-style review queue for generated studio photos.
 */
final class ReviewForm extends FormBase {

  public function getFormId(): string {
    return 'product_photo_studio_reviews';
  }

  public static function create(ContainerInterface $container): static {
    return new self();
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'product_photo_studio/studio';

    $fieldManager = \Drupal::service('entity_field.manager');
    $definitions = $fieldManager->getFieldDefinitions('media', 'image');
    if (!array_key_exists('field_studio_generated', $definitions)) {
      $fieldManager->clearCachedFieldDefinitions();
      $definitions = $fieldManager->getFieldDefinitions('media', 'image');
    }
    if (!array_key_exists('field_studio_generated', $definitions)) {
      $form['empty'] = [
        '#markup' => '<p class="studio-empty">Setup incomplete: the <code>field_studio_generated</code> field is missing. Run <code>ddev drush updb -y</code> to create it.</p>',
      ];
      return $form;
    }

    $storage = \Drupal::entityTypeManager()->getStorage('media');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', 'image')
      ->condition('status', 0)
      ->condition('field_studio_generated', 1)
      ->sort('created', 'DESC')
      ->range(0, 20);
    $ids = $query->execute();
    if ($ids === []) {
      $form['empty'] = [
        '#markup' => '<p class="studio-empty">No drafts waiting for review. Generate a photo from the <a href="/product-studio/generate">upload form</a> and it will appear here.</p>',
      ];
      return $form;
    }

    $form['help'] = [
      '#markup' => '<p class="studio-intro">Approve to publish to the Media Library, or edit details first.</p>',
    ];

    /** @var \Drupal\media\MediaInterface $media */
    foreach ($storage->loadMultiple($ids) as $media) {
      $mid = $media->id();
      $image = $media->get('field_media_image')->first();

      $form['items'][$mid] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['studio-review-item']],
      ];
      $file = NULL;
      if ($image) {
        $fid = $image->get('target_id')->getValue();
        $file = $fid ? \Drupal::entityTypeManager()->getStorage('file')->load($fid) : NULL;
      }
      if ($file) {
        $form['items'][$mid]['preview'] = [
          '#theme' => 'image_style',
          '#style_name' => 'medium',
          '#uri' => $file->getFileUri(),
          '#alt' => 'Draft preview',
        ];
      }
      else {
        $form['items'][$mid]['preview'] = [
          '#markup' => '<p class="studio-empty">Missing image file (skipped).</p>',
        ];
      }
      $form['items'][$mid]['name'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Title'),
        '#default_value' => $media->label(),
      ];
      $form['items'][$mid]['description'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Description'),
        '#default_value' => $media->get('field_media_image')->first()?->get('alt')->getValue() ?? '',
        '#rows' => 4,
      ];
      $form['items'][$mid]['approve'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Publish this product'),
        '#return_value' => $mid,
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save and publish selected'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    $storage = \Drupal::entityTypeManager()->getStorage('media');
    $published = 0;
    foreach ($values['items'] ?? [] as $mid => $item) {
      if (empty($item['approve'])) {
        continue;
      }
      /** @var \Drupal\media\MediaInterface $media */
      $media = $storage->load($mid);
      if ($media === NULL) {
        continue;
      }
      $media->setName((string) $item['name']);
      $first = $media->get('field_media_image')->first();
      if ($first) {
        $first->set('alt', mb_substr((string) $item['description'], 0, 512));
      }
      $media->setPublished();
      $media->save();
      $published++;
    }
    $this->messenger()->addStatus($this->t('Published @count product(s).', ['@count' => $published]));
  }

}
