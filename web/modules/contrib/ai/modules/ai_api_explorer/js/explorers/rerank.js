/**
 * @file
 * The rerank explorer: documents as numbered rows.
 *
 * The documents textarea stays the real form value, documents separated by a
 * blank line. This script hides it, shows one numbered, growing field per
 * document with buttons to add and remove them, and keeps the textarea in
 * sync, so the form also works without JavaScript. "Paste a list" shows the
 * textarea again.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Splits text into documents, like RerankGenerator::parseDocuments().
   *
   * @param {string} text
   *   Documents separated by a blank line.
   *
   * @return {string[]}
   *   The documents, trimmed, without empty ones.
   */
  const split = (text) => text
    .replace(/\r\n?/g, '\n')
    .split(/\n\s*\n/)
    .map((document) => document.trim())
    .filter((document) => document !== '');

  /**
   * Returns a document as one entry of the textarea.
   *
   * A blank line ends a document, so blank lines inside one become a single
   * line break.
   *
   * @param {string} text
   *   The text of a row.
   *
   * @return {string}
   *   The document.
   */
  const clean = (text) => text.replace(/\r\n?/g, '\n').replace(/\n\s*\n/g, '\n').trim();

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

  /**
   * Makes a field as tall as its text.
   *
   * @param {HTMLTextAreaElement} field
   *   The field.
   */
  const grow = (field) => {
    // A hidden field has no height to measure; it grows when shown or focused.
    if (!field.offsetParent) {
      return;
    }
    field.style.height = 'auto';
    field.style.height = `${field.scrollHeight + field.offsetHeight - field.clientHeight}px`;
  };

  Drupal.behaviors.aieRerankDocuments = {
    attach(context) {
      once('aie-rerank-documents', '[data-aie-rerank-documents]', context).forEach((textarea) => {
        const { form } = textarea;
        const item = textarea.closest('.js-form-item, .form-item') || textarea.parentElement;
        const wrapper = textarea.closest('.form-textarea-wrapper') || textarea;
        const label = item.querySelector(`label[for="${textarea.id}"]`);
        const run = form.querySelector('[data-aie-run-submit]');
        const runLabel = run ? run.value : '';
        const nojs = Array.from(item.querySelectorAll('[data-aie-rerank-nojs]'));
        let asText = false;

        const head = document.createElement('div');
        head.className = 'aie-rerank__head';
        const count = document.createElement('span');
        count.className = 'aie-count';
        const mode = document.createElement('button');
        mode.type = 'button';
        mode.className = 'aie-rerank__mode';
        if (label) {
          label.id = label.id || `${textarea.id}-label`;
          label.parentNode.insertBefore(head, label);
          head.append(label, count, mode);
        }
        else {
          item.prepend(head);
          head.append(count, mode);
        }

        const box = document.createElement('div');
        box.className = 'aie-rerank__docs';
        box.setAttribute('role', 'group');
        if (label) {
          box.setAttribute('aria-labelledby', label.id);
        }
        const list = document.createElement('ol');
        list.className = 'aie-rerank__rows';
        const add = document.createElement('button');
        add.type = 'button';
        add.className = 'aie-btn aie-btn--sm aie-btn--ghost aie-rerank__add';
        add.innerHTML = `${Drupal.aieIcon('plus', 14)}<span>${Drupal.t('Add a document')}</span>`;
        box.append(list, add);
        wrapper.after(box);

        const fields = () => Array.from(list.querySelectorAll('textarea'));

        // The textarea gets every filled row; empty rows stay until removed.
        const sync = () => {
          const documents = asText ? split(textarea.value) : fields().map((field) => clean(field.value)).filter((text) => text !== '');
          if (!asText) {
            textarea.value = documents.join('\n\n');
          }
          count.textContent = documents.length;
          count.hidden = documents.length === 0;
          if (run && run.tagName === 'INPUT') {
            run.value = documents.length
              ? Drupal.formatPlural(documents.length, 'Rerank 1 document', 'Rerank @count documents')
              : runLabel;
          }
        };

        // Numbers and labels follow the order of the rows.
        const renumber = () => {
          list.querySelectorAll('li').forEach((row, index) => {
            const number = index + 1;
            row.querySelector('.aie-rerank__num').textContent = number;
            row.querySelector('textarea').setAttribute('aria-label', Drupal.t('Document @number', { '@number': number }));
            const remove = row.querySelector('button');
            remove.setAttribute('aria-label', Drupal.t('Remove document @number', { '@number': number }));
            remove.title = remove.getAttribute('aria-label');
          });
        };

        /**
         * Adds a row.
         *
         * @param {string} value
         *   The document.
         * @param {HTMLElement|null} after
         *   The row to add it after, or null for the end.
         *
         * @return {HTMLTextAreaElement}
         *   The field of the new row.
         */
        const addRow = (value, after) => {
          const row = document.createElement('li');
          row.className = 'aie-rerank__row-edit';
          const number = document.createElement('span');
          number.className = 'aie-rerank__num';
          number.setAttribute('aria-hidden', 'true');
          const field = document.createElement('textarea');
          field.className = 'form-textarea form-element form-element--type-textarea aie-rerank__field';
          field.rows = 1;
          field.value = value;
          const remove = document.createElement('button');
          remove.type = 'button';
          remove.className = 'aie-icon-btn aie-rerank__remove';
          remove.innerHTML = Drupal.aieIcon('close', 14);
          row.append(number, field, remove);
          list.insertBefore(row, after ? after.nextSibling : null);
          return field;
        };

        // Rows from the textarea, at least one to type in.
        const fromText = () => {
          list.textContent = '';
          const documents = split(textarea.value);
          (documents.length ? documents : ['']).forEach((document) => addRow(document, null));
          renumber();
          fields().forEach(grow);
        };

        const showRows = (rows) => {
          asText = !rows;
          box.hidden = asText;
          wrapper.hidden = !asText;
          nojs.forEach((element) => {
            element.hidden = !asText;
          });
          mode.textContent = asText ? Drupal.t('Show as rows') : Drupal.t('Paste a list');
          if (label && asText) {
            label.htmlFor = textarea.id;
          }
          else if (label) {
            label.removeAttribute('for');
          }
          if (rows) {
            fromText();
          }
          sync();
        };

        list.addEventListener('focusin', (event) => {
          if (event.target.tagName === 'TEXTAREA') {
            grow(event.target);
          }
        });
        list.addEventListener('input', (event) => {
          if (event.target.tagName === 'TEXTAREA') {
            grow(event.target);
            sync();
          }
        });
        textarea.addEventListener('input', sync);

        // Pasting text with blank lines into a row makes a row per document.
        list.addEventListener('paste', (event) => {
          const field = event.target;
          if (field.tagName !== 'TEXTAREA') {
            return;
          }
          const text = (event.clipboardData || window.clipboardData).getData('text');
          const start = field.selectionStart ?? field.value.length;
          const end = field.selectionEnd ?? start;
          const documents = split(field.value.slice(0, start) + text + field.value.slice(end));
          if (documents.length < 2) {
            return;
          }
          event.preventDefault();
          field.value = documents.shift();
          let last = field;
          documents.forEach((document) => {
            last = addRow(document, last.closest('li'));
          });
          renumber();
          fields().forEach(grow);
          sync();
          last.focus();
          announce(Drupal.formatPlural(documents.length + 1, 'Pasted 1 document', 'Pasted @count documents'));
        });

        list.addEventListener('click', (event) => {
          const button = event.target.closest('.aie-rerank__remove');
          if (!button) {
            return;
          }
          const row = button.closest('li');
          const rows = Array.from(list.children);
          const index = rows.indexOf(row);
          if (rows.length === 1) {
            // Keep one row to type in.
            row.querySelector('textarea').value = '';
            grow(row.querySelector('textarea'));
          }
          else {
            row.remove();
          }
          renumber();
          sync();
          const next = fields()[Math.min(index, fields().length - 1)];
          if (next) {
            next.focus();
          }
          announce(Drupal.t('Removed document @number', { '@number': index + 1 }));
        });

        add.addEventListener('click', () => {
          const field = addRow('', null);
          renumber();
          grow(field);
          field.focus();
          announce(Drupal.t('Added document @number', { '@number': fields().length }));
        });

        mode.addEventListener('click', () => {
          showRows(asText);
          (asText ? textarea : fields()[0]).focus();
        });

        // Rows wrap differently when the panel shows or changes width.
        if (window.ResizeObserver) {
          let width = 0;
          new ResizeObserver(([entry]) => {
            const current = Math.round(entry.contentRect.width);
            if (current && current !== width) {
              width = current;
              fields().forEach(grow);
            }
          }).observe(list);
        }

        // Browsers restore the textarea on reload, so start from its value.
        showRows(true);
      });
    },
  };
})(Drupal, once);
