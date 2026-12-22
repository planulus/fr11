/**
 * @file
 * The image classification explorer: the label count and the score cut-off.
 *
 * The labels are chips of ExplorerUi::labelChips(); this script keeps the
 * count next to their title up to date.
 *
 * The cut-off only hides low scores in the results: the server renders every
 * score, and this script hides the bars below the cut-off, never the best.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Returns the selected label mode of a form.
   *
   * @param {HTMLFormElement} form
   *   The explorer form.
   *
   * @return {string}
   *   Either "mine" or "model".
   */
  const labelMode = (form) => {
    const checked = form.querySelector('input[name="label_mode"]:checked');
    return checked && checked.value === 'model' ? 'model' : 'mine';
  };

  /**
   * Returns the cut-off of a form.
   *
   * @param {HTMLElement} element
   *   An element in the explorer.
   *
   * @return {number}
   *   The cut-off, 0 when there is none.
   */
  const cutOff = (element) => {
    const root = element.closest('.aie') || document;
    const range = root.querySelector('[data-aie-image-classification-min]');
    const value = range ? parseFloat(range.value) : 0;
    return Number.isFinite(value) ? value : 0;
  };

  /**
   * Hides the bars of a run below the cut-off, except the best one.
   *
   * @param {HTMLElement} container
   *   The scores container of a run.
   * @param {number} min
   *   The cut-off.
   */
  const applyCutOff = (container, min) => {
    let scores = [];
    try {
      scores = JSON.parse(container.dataset.aieImageClassificationScores || '[]');
    }
    catch (e) {
      return;
    }
    let hidden = 0;
    container.querySelectorAll('.aie-bar').forEach((bar, index) => {
      const score = scores[index];
      // Labels without a score have nothing to compare, so they stay.
      const hide = index > 0 && typeof score === 'number' && score < min;
      bar.hidden = hide;
      hidden += hide ? 1 : 0;
    });
    const note = container.querySelector('[data-aie-image-classification-hidden]');
    if (note) {
      note.hidden = hidden === 0;
      note.textContent = hidden
        ? Drupal.formatPlural(hidden, '1 label below @min hidden', '@count labels below @min hidden', { '@min': min.toFixed(2) })
        : '';
    }
  };

  Drupal.behaviors.aieImageClassificationLabels = {
    attach(context) {
      once('aie-image-classification-labels', '[data-aie-image-classification-labels]', context).forEach((textarea) => {
        const { form } = textarea;
        const count = form.querySelector('[data-aie-image-classification-count]');
        if (!count) {
          return;
        }
        // The count next to the section title: the labels, or "Model".
        const updateCount = () => {
          count.textContent = labelMode(form) === 'model'
            ? (count.dataset.aieModelText || Drupal.t('Model'))
            : String(Drupal.aieLabelChips.get(textarea).length);
        };
        textarea.addEventListener('aie:labels', updateCount);
        form.querySelectorAll('input[name="label_mode"]').forEach((radio) => {
          radio.addEventListener('change', updateCount);
        });
        updateCount();
      });
    },
  };

  Drupal.behaviors.aieImageClassificationCutOff = {
    attach(context) {
      once('aie-image-classification-min', '[data-aie-image-classification-min]', context).forEach((range) => {
        const root = range.closest('.aie') || document;
        // The value next to the slider, in the row the design shows.
        const row = document.createElement('div');
        row.className = 'aie-image-classification__range';
        const output = document.createElement('output');
        output.htmlFor = range.id;
        output.setAttribute('aria-hidden', 'true');
        range.before(row);
        row.append(range, output);

        const update = () => {
          const min = cutOff(range);
          output.textContent = min.toFixed(2);
          range.setAttribute('aria-valuetext', min.toFixed(2));
          root.querySelectorAll('[data-aie-image-classification-scores]').forEach((container) => {
            applyCutOff(container, min);
          });
        };
        range.addEventListener('input', update);
        range.addEventListener('change', update);
        update();
      });

      // Runs that arrive later, such as a new run, get the current cut-off.
      once('aie-image-classification-scores', '[data-aie-image-classification-scores]', context).forEach((container) => {
        applyCutOff(container, cutOff(container));
      });
    },
  };
})(Drupal, once);
