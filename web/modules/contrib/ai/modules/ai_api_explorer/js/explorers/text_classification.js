/**
 * @file
 * The text classification explorer: label presets and the run button.
 *
 * The labels are chips, see ExplorerUi::labelChips(). This script shows the
 * presets below them, marks the preset that matches and counts the labels
 * on the run button.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Returns labels in the form used to compare sets of labels.
   *
   * @param {string[]} labels
   *   The labels.
   *
   * @return {string}
   *   The labels in lower case, sorted.
   */
  const setKey = (labels) => labels.map((label) => label.toLocaleLowerCase()).sort().join('\n');

  /**
   * Returns the labels of the textarea.
   *
   * @param {HTMLTextAreaElement} textarea
   *   The labels textarea.
   *
   * @return {string[]}
   *   The labels.
   */
  const labelsOf = (textarea) => (Drupal.aieLabelChips
    ? Drupal.aieLabelChips.get(textarea)
    : textarea.value.split(/[\r\n]+/).map((label) => label.trim()).filter((label) => label !== ''));

  Drupal.behaviors.aieTextClassificationLabels = {
    attach(context) {
      once('aie-text-classification-labels', '[data-aie-text-classification-labels]', context).forEach((textarea) => {
        const { form } = textarea;
        const item = textarea.closest('.js-form-item, .form-item') || textarea.parentElement;
        const describedBy = textarea.getAttribute('aria-describedby');
        const description = describedBy ? document.getElementById(describedBy) : null;
        const presets = form.querySelector('[data-aie-text-classification-presets]');
        const run = form.querySelector('[data-aie-run-submit]');
        const runLabel = run ? run.value : '';

        const update = (labels) => {
          if (run && run.tagName === 'INPUT') {
            run.value = labels.length
              ? Drupal.formatPlural(labels.length, 'Classify against 1 label', 'Classify against @count labels')
              : runLabel;
          }
          if (presets) {
            const current = setKey(labels);
            presets.querySelectorAll('[data-aie-text-classification-preset]').forEach((button) => {
              const preset = setKey(JSON.parse(button.dataset.aieTextClassificationPreset));
              button.setAttribute('aria-pressed', preset === current ? 'true' : 'false');
            });
          }
        };

        if (presets) {
          item.insertBefore(presets, description && description.parentNode === item ? description : null);
          presets.hidden = false;
          presets.querySelectorAll('[data-aie-text-classification-preset]').forEach((button) => {
            button.addEventListener('click', () => {
              Drupal.aieLabelChips.set(textarea, JSON.parse(button.dataset.aieTextClassificationPreset));
              update(labelsOf(textarea));
            });
          });
        }
        textarea.addEventListener('aie:labels', (event) => update(event.detail.labels));
        update(labelsOf(textarea));
      });
    },
  };
})(Drupal, once);
