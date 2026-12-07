/**
 * @file
 * Busy feedback for Product Studio Photo generation.
 *
 * Blocks duplicate submissions with a form-level flag, preserves the Generate
 * submit button's original name and value, and shows "Generating…" in a
 * separate accessible status element.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.productPhotoStudioGenerate = {
    attach(context) {
      once('product-photo-studio-generate', 'form', context).forEach((form) => {
        if (form.dataset.productPhotoStudioBound === 'true') {
          return;
        }
        form.dataset.productPhotoStudioBound = 'true';

        const generateButton = form.querySelector('.product-photo-studio-generate');
        if (!generateButton) {
          return;
        }

        const results = form.querySelector('.product-photo-studio-results');
        if (results) {
          const count = document.createElement('p');
          count.className = 'studio-selection-count';
          count.setAttribute('role', 'status');
          results.prepend(count);
          const updateCount = () => {
            const selected = results.querySelectorAll('input[type="checkbox"]:checked').length;
            count.textContent = Drupal.formatPlural(selected, '1 photo selected for the listing', '@count photos selected for the listing');
          };
          results.addEventListener('change', updateCount);
          updateCount();
        }

        // Form-level duplicate guard: one generation at a time.
        let generating = false;

        form.addEventListener('submit', (event) => {
          const isGenerate = event.submitter === generateButton
            || (event.submitter && event.submitter.classList.contains('product-photo-studio-generate'));

          if (isGenerate && generating) {
            event.preventDefault();
            return;
          }

          if (!isGenerate) {
            return;
          }

          generating = true;

          // The button's name/value must survive submission so the server
          // receives the same trigger it expects. Never rename or re-value it;
          // disable after the browser has encoded the submitter.
          window.setTimeout(() => {
            generateButton.disabled = true;
            generateButton.classList.add('is-busy');
          }, 0);

          // Accessible status lives outside the button, so screen readers
          // announce it and the button label stays stable.
          if (!form.querySelector('.product-photo-studio-status-live')) {
            const status = document.createElement('div');
            status.className = 'product-photo-studio-status-live';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            status.textContent = Drupal.t('Generating studio photos…');
            generateButton.insertAdjacentElement('afterend', status);
          }
        });
      });
    },
  };
}(Drupal, once));
