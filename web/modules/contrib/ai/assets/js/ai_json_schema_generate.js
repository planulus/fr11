/**
 * @file
 * "Create with AI" for JSON schema fields.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Sets the value of a JSON schema field after "Use this schema".
   *
   * @param {Drupal.Ajax} ajax
   *   The AJAX object.
   * @param {object} response
   *   The command, with the editor ID as target and the JSON as value.
   */
  Drupal.AjaxCommands.prototype.aiJsonSchemaSetValue = (ajax, response) => {
    const hidden = document.querySelector(`[data-ai-json-schema-textarea="${response.target}"]`);
    const fallback = document.querySelector(`[data-ai-json-schema-fallback="${response.target}"]`);
    if (hidden) {
      hidden.value = response.value;
      // The CodeMirror editor listens for this to show the new value.
      hidden.dispatchEvent(new CustomEvent('ai-json-schema:set', { detail: { value: response.value } }));
      hidden.dispatchEvent(new Event('change', { bubbles: true }));
    }
    if (fallback) {
      fallback.value = response.value;
    }
    Drupal.announce(Drupal.t('The schema was added.'));
  };

  Drupal.behaviors.aiJsonSchemaGenerate = {
    attach(context) {
      // Show the throbber over the page while the dialog opens. Next to the
      // button it would push the editor down.
      once('ai-json-schema-generate-progress', '[data-ai-json-schema-generate]', context).forEach((link) => {
        Drupal.ajax.instances.forEach((instance) => {
          if (instance && instance.element === link) {
            instance.progress = { type: 'fullscreen' };
          }
        });
      });

      // Start from the value of the field that opened the dialog.
      once('ai-json-schema-current', '[data-ai-json-schema-generate-current]', context).forEach((input) => {
        const form = input.closest('form');
        const target = form ? form.querySelector('input[name="target"]') : null;
        const source = target ? document.querySelector(`[data-ai-json-schema-textarea="${target.value}"]`) : null;
        if (source && !input.value) {
          input.value = source.value;
        }
      });

      // The answer the field offers as a start, such as the last chat answer.
      once('ai-json-schema-answer', '[data-ai-json-schema-generate-answer]', context).forEach((input) => {
        const form = input.closest('form');
        const target = form ? form.querySelector('input[name="target"]') : null;
        const button = target ? document.querySelector(`[data-ai-json-schema-generate="${target.value}"]`) : null;
        if (button && !input.value) {
          input.value = button.dataset.aiJsonSchemaAnswer || '';
        }
      });

      // Fields and JSON views of the result.
      once('ai-json-schema-views', '[data-ai-json-schema-view]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const form = button.closest('form');
          form.querySelectorAll('[data-ai-json-schema-view]').forEach((other) => {
            other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
          });
          form.querySelectorAll('[data-ai-json-schema-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.aiJsonSchemaPanel !== button.dataset.aiJsonSchemaView;
          });
        });
      });
    },
  };
})(Drupal, once);
