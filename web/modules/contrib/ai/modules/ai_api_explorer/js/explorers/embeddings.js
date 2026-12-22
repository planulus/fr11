/**
 * @file
 * The embeddings explorer: text rows, model facts and nearest texts.
 *
 * The image picker is on only for models that say they read images; for
 * other models it is off, with the reason.
 */

((Drupal, once) => {
  'use strict';

  // One text or Compare, and adding and removing the rows of Compare.
  Drupal.behaviors.aieEmbeddingsTexts = {
    attach(context) {
      once('aie-embeddings-texts', '[data-aie-embeddings-texts]', context).forEach((list) => {
        const form = list.closest('form');
        const rows = Array.from(list.querySelectorAll('[data-aie-embeddings-row]'));
        const fields = rows.map((row) => row.querySelector('textarea'));
        const add = list.querySelector('[data-aie-embeddings-add]');
        let count = Number(list.dataset.aieEmbeddingsCount) || 2;

        const mode = () => {
          const checked = form.querySelector('input[name="mode"]:checked');
          return checked ? checked.value : 'one';
        };
        const lastFilled = () => fields.reduce((last, field, index) => (field.value.trim() !== '' ? index : last), -1);
        const render = () => {
          list.dataset.aieEmbeddingsMode = mode();
          rows.forEach((row, index) => {
            row.hidden = index >= count;
          });
          add.disabled = count >= rows.length;
        };

        form.addEventListener('change', (event) => {
          if (event.target.name === 'mode') {
            // Texts typed before switching stay and show again.
            count = Math.min(rows.length, Math.max(count, lastFilled() + 1));
            render();
          }
        });
        add.addEventListener('click', () => {
          if (count < rows.length) {
            count += 1;
            render();
            fields[count - 1].focus();
          }
        });
        list.addEventListener('click', (event) => {
          const button = event.target.closest('[data-aie-embeddings-remove]');
          if (!button) {
            return;
          }
          // Later texts move up, so the numbers stay in order.
          const index = rows.indexOf(button.closest('[data-aie-embeddings-row]'));
          for (let i = index; i < count - 1; i += 1) {
            fields[i].value = fields[i + 1].value;
          }
          fields[count - 1].value = '';
          if (count > 2) {
            count -= 1;
          }
          render();
          fields[Math.min(index, count - 1)].focus();
        });
        render();
      });
    },
  };

  // The facts of the picked model.
  Drupal.behaviors.aieEmbeddingsModel = {
    attach(context) {
      once('aie-embeddings-model', '[data-aie-embeddings-models]', context).forEach((facts) => {
        const form = facts.closest('form');
        const chips = facts.querySelector('[data-aie-embeddings-chips]');
        const image = form.querySelector('[data-aie-embeddings-image]');
        const hint = image ? image.querySelector('[data-aie-embeddings-image-hint]') : null;
        const hintText = hint ? hint.textContent : '';
        let models = {};
        try {
          models = JSON.parse(facts.dataset.aieEmbeddingsModels || '{}');
        }
        catch (error) {
          models = {};
        }

        const update = () => {
          const select = form.querySelector('select[name="provider[provider_model]"]');
          const model = select ? models[select.value] : null;
          chips.textContent = '';
          ((model && model.chips) || []).forEach((label) => {
            const chip = document.createElement('span');
            chip.className = 'aie-chip';
            chip.textContent = label;
            chips.append(chip);
          });
          if (!image) {
            return;
          }
          // Null: neither the model nor AI core says whether it reads images.
          // Providers that do not say drop the image, so it is off then too.
          const reads = model ? model.image : null;
          image.querySelectorAll('fieldset').forEach((fieldset) => {
            fieldset.disabled = reads !== true;
          });
          if (hint) {
            if (reads === true || !model) {
              hint.textContent = hintText;
            }
            else {
              // Set as text, so the label is not escaped here.
              const reason = reads === false ? hint.dataset.aieOff : hint.dataset.aieUnknown;
              hint.textContent = reason.replace('@model', () => model.label);
            }
          }
        };

        // Capture: the select's AJAX handler stops the event from bubbling.
        form.addEventListener('change', (event) => {
          if (event.target.name === 'provider[provider_model]') {
            update();
          }
        }, true);
        // Browsers can restore another model on reload.
        update();
      });
    },
  };

  // "Nearest to" shows the list of the text picked in the select.
  Drupal.behaviors.aieEmbeddingsNearest = {
    attach(context) {
      once('aie-embeddings-anchor', '[data-aie-embeddings-anchor]', context).forEach((select) => {
        const card = select.closest('.aie-run');
        select.addEventListener('change', () => {
          card.querySelectorAll('[data-aie-embeddings-near]').forEach((list) => {
            list.hidden = list.dataset.aieEmbeddingsNear !== select.value;
          });
        });
      });
    },
  };
})(Drupal, once);
