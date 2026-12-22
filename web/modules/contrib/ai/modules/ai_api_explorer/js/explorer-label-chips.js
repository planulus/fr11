/**
 * @file
 * Labels as removable chips, see ExplorerUi::labelChips().
 *
 * The labels textarea stays the real form value, one label per line. This
 * script hides it, shows the labels as chips with an input to add more and
 * keeps the textarea in sync, so the form also works without JavaScript.
 * After each change, the textarea fires an "aie:labels" event with the
 * labels in event.detail.labels.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Returns a label in the form used to compare labels.
   *
   * @param {string} label
   *   The label.
   *
   * @return {string}
   *   The label in lower case.
   */
  const key = (label) => label.toLocaleLowerCase();

  /**
   * Splits text into trimmed labels.
   *
   * @param {string} text
   *   Labels separated by new lines, or by commas when typed or pasted.
   * @param {boolean} commas
   *   Whether commas separate labels too.
   *
   * @return {string[]}
   *   The labels, without empty ones.
   */
  const split = (text, commas) => text
    .split(commas ? /[\r\n,]+/ : /[\r\n]+/)
    .map((label) => label.trim())
    .filter((label) => label !== '');

  /**
   * Announces a change to screen reader users, when core offers it.
   *
   * @param {string} message
   *   The message.
   */
  const announce = (message) => {
    if (Drupal.announce) {
      Drupal.announce(message);
    }
  };

  // The widget of each textarea.
  const widgets = new WeakMap();

  /**
   * Reads and sets the labels of a label chips textarea.
   */
  Drupal.aieLabelChips = {
    /**
     * Returns the labels.
     *
     * @param {HTMLTextAreaElement} textarea
     *   The textarea.
     *
     * @return {string[]}
     *   The labels.
     */
    get(textarea) {
      const widget = widgets.get(textarea);
      return widget ? widget.labels.slice() : split(textarea.value, false);
    },

    /**
     * Replaces the labels.
     *
     * @param {HTMLTextAreaElement} textarea
     *   The textarea.
     * @param {string[]} labels
     *   The new labels.
     */
    set(textarea, labels) {
      const widget = widgets.get(textarea);
      if (widget) {
        widget.set(labels);
      }
      else {
        textarea.value = labels.join('\n');
      }
    },
  };

  Drupal.behaviors.aieLabelChips = {
    attach(context) {
      once('aie-label-chips', '[data-aie-label-chips]', context).forEach((textarea) => {
        const item = textarea.closest('.js-form-item, .form-item') || textarea.parentElement;
        const wrapper = textarea.closest('.form-textarea-wrapper') || textarea;
        const label = item.querySelector(`label[for="${textarea.id}"]`);
        const describedBy = textarea.getAttribute('aria-describedby');
        const description = describedBy ? document.getElementById(describedBy) : null;
        const widget = { labels: [] };

        const box = document.createElement('div');
        box.className = 'aie-label-chips';
        const list = document.createElement('ul');
        list.className = 'aie-label-chips__list';
        list.setAttribute('aria-label', label ? label.textContent.trim() : Drupal.t('Labels'));
        const input = document.createElement('input');
        input.type = 'text';
        input.id = `${textarea.id}-add`;
        input.className = 'aie-label-chips__add';
        input.autocomplete = 'off';
        input.placeholder = textarea.dataset.aieAddPlaceholder || Drupal.t('Add a label and press Enter');
        if (description) {
          input.setAttribute('aria-describedby', description.id);
        }
        box.append(list, input);
        wrapper.after(box);
        wrapper.hidden = true;
        if (label) {
          label.htmlFor = input.id;
        }
        // Without the script the description says one label per line.
        item.querySelectorAll('[data-aie-label-chips-nojs]').forEach((element) => {
          element.hidden = true;
        });

        // The textarea gets the chips plus what is typed but not added yet,
        // since the run button submits on mousedown, before a blur.
        const sync = () => {
          const pending = input.value.trim();
          const values = widget.labels.slice();
          if (pending !== '' && !widget.labels.some((existing) => key(existing) === key(pending))) {
            values.push(pending);
          }
          textarea.value = values.join('\n');
          list.hidden = widget.labels.length === 0;
          textarea.dispatchEvent(new CustomEvent('aie:labels', {
            bubbles: true,
            detail: { labels: widget.labels.slice() },
          }));
        };

        const render = () => {
          list.textContent = '';
          widget.labels.forEach((value, index) => {
            const chip = document.createElement('li');
            chip.className = 'aie-tag';
            const text = document.createElement('span');
            text.className = 'aie-label-chips__text';
            text.textContent = value;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'aie-icon-btn';
            remove.innerHTML = Drupal.aieIcon('close', 14);
            remove.dataset.index = index;
            remove.setAttribute('aria-label', Drupal.t('Remove label @label', { '@label': value }));
            remove.title = remove.getAttribute('aria-label');
            chip.append(text, remove);
            list.append(chip);
          });
          sync();
        };

        /**
         * Adds labels that are not there yet.
         *
         * @param {string[]} values
         *   The labels to add.
         *
         * @return {number}
         *   How many labels were added.
         */
        const add = (values) => {
          let added = 0;
          values.forEach((value) => {
            if (!widget.labels.some((existing) => key(existing) === key(value))) {
              widget.labels.push(value);
              added += 1;
            }
          });
          render();
          return added;
        };

        /**
         * Adds the typed labels, or the given text, and empties the input.
         *
         * @param {string} [text]
         *   Text to split into labels instead of the value of the input.
         */
        const commit = (text) => {
          const values = split(text ?? input.value, true);
          input.value = '';
          if (!values.length) {
            sync();
            return;
          }
          if (add(values)) {
            announce(Drupal.formatPlural(widget.labels.length, 'Label added, 1 label', 'Label added, @count labels'));
          }
          else {
            announce(Drupal.t('That label is already there.'));
          }
        };

        widget.set = (labels) => {
          widget.labels = [];
          input.value = '';
          add(labels);
          announce(Drupal.t('Labels set to @labels', { '@labels': widget.labels.join(', ') }));
        };
        widgets.set(textarea, widget);

        input.addEventListener('keydown', (event) => {
          // Enter would submit the form with the first button.
          if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            commit();
          }
          else if (event.key === 'Backspace' && input.value === '' && widget.labels.length) {
            const last = list.querySelector('li:last-child button');
            if (last) {
              event.preventDefault();
              last.focus();
            }
          }
        });
        input.addEventListener('input', sync);
        input.addEventListener('blur', () => {
          if (input.value.trim() !== '') {
            commit();
          }
        });
        input.addEventListener('paste', (event) => {
          const text = (event.clipboardData || window.clipboardData).getData('text');
          if (/[\r\n,]/.test(text)) {
            event.preventDefault();
            // Splits the input with the pasted text in place; an input
            // cannot hold the line breaks.
            const start = input.selectionStart ?? input.value.length;
            const end = input.selectionEnd ?? start;
            commit(input.value.slice(0, start) + text + input.value.slice(end));
          }
        });
        // A click on the empty part of the box focuses the input.
        box.addEventListener('click', (event) => {
          if (event.target === box || event.target === list) {
            input.focus();
          }
        });
        list.addEventListener('click', (event) => {
          const button = event.target.closest('button[data-index]');
          if (!button) {
            return;
          }
          const index = Number(button.dataset.index);
          const [removed] = widget.labels.splice(index, 1);
          render();
          announce(Drupal.t('Removed label @label', { '@label': removed }));
          // Keep the focus in the chips: on the next chip, or on the input.
          const next = list.querySelectorAll('button[data-index]')[Math.min(index, widget.labels.length - 1)];
          (next || input).focus();
        });

        add(split(textarea.value, false));
      });
    },
  };
})(Drupal, once);
