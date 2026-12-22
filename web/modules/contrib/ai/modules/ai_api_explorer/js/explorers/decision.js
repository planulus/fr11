/**
 * @file
 * The decision explorer: state fields, question cards and answer views.
 *
 * The state and questions textareas stay the real form values, so the form
 * also works without JavaScript. This script adds a fields editor for the
 * state and cards for the questions, keeps the textareas in sync and asks
 * the server to refresh the model check when the questions need other
 * features. In the results it switches between answers, JSON and code, and
 * moves the threshold of yes / no answers.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Creates an element.
   *
   * @param {string} tag
   *   The tag name.
   * @param {object} attributes
   *   Attributes; "text" sets the text and "html" trusted markup.
   * @param {Array} children
   *   Child nodes.
   *
   * @return {HTMLElement}
   *   The element.
   */
  const el = (tag, attributes = {}, children = []) => {
    const element = document.createElement(tag);
    Object.entries(attributes).forEach(([name, value]) => {
      if (value === null || value === undefined || value === false) {
        return;
      }
      if (name === 'text') {
        element.textContent = value;
      }
      else if (name === 'html') {
        element.innerHTML = value;
      }
      else {
        element.setAttribute(name, value === true ? '' : value);
      }
    });
    children.filter(Boolean).forEach((child) => element.append(child));
    return element;
  };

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
   * Returns the form item around a field.
   *
   * @param {HTMLElement} field
   *   The field.
   *
   * @return {HTMLElement}
   *   The form item, or the field.
   */
  const itemOf = (field) => field.closest('.js-form-item, .form-item') || field;

  /**
   * Notes that a part of the form cannot be sent as shown, or can again.
   *
   * The fields and cards are drafts of the state and questions textareas. A
   * draft that cannot be written to its textarea, such as two questions with
   * one ID, would be sent as it was before, so asking and exporting wait.
   *
   * @param {HTMLFormElement} form
   *   The form.
   * @param {string} part
   *   The part: state or questions.
   * @param {string} message
   *   What to fix, or an empty string when the part can be sent.
   */
  const setBlock = (form, part, message) => {
    form.aieDecisionBlocks = form.aieDecisionBlocks || {};
    if (message) {
      form.aieDecisionBlocks[part] = message;
    }
    else {
      delete form.aieDecisionBlocks[part];
    }
  };

  /**
   * Returns what to fix before the form can be sent.
   *
   * @param {HTMLFormElement} form
   *   The form.
   *
   * @return {string}
   *   The message of the first part that cannot be sent, or an empty string.
   */
  const blockOf = (form) => Object.values(form.aieDecisionBlocks || {})[0] || '';

  /**
   * Tells the user what to fix.
   *
   * @param {string} message
   *   The message.
   */
  const refuse = (message) => {
    Drupal.aieToast(message);
    announce(message);
  };

  /**
   * Stops Ask and Export JSON while a draft cannot be sent as shown.
   *
   * Runs before the listeners of the buttons: Drupal AJAX sends the run on
   * mousedown, Enter or Space, and Retry presses the run button too.
   *
   * @param {Event} event
   *   A mouse or key event inside the form.
   */
  const stopBlocked = (event) => {
    const key = event.type.startsWith('key');
    if (key && event.key !== 'Enter' && event.key !== ' ') {
      return;
    }
    const button = event.target instanceof Element ? event.target.closest('[data-aie-run-submit], [data-aie-decision-export-form]') : null;
    const message = button ? blockOf(event.currentTarget) : '';
    if (!message) {
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    // One press is several events; say it once.
    if (event.type === 'mousedown' || event.type === 'keydown') {
      refuse(message);
    }
  };

  /**
   * Makes a form hold Ask and Export JSON back for drafts that need a fix.
   *
   * @param {HTMLFormElement} form
   *   The form.
   */
  const guard = (form) => {
    if (form.aieDecisionGuarded) {
      return;
    }
    form.aieDecisionGuarded = true;
    ['mousedown', 'click', 'keydown', 'keypress'].forEach((type) => form.addEventListener(type, stopBlocked, true));
  };

  /**
   * Reads the state the way the server does.
   *
   * @param {string} raw
   *   The state as typed.
   *
   * @return {object}
   *   The kind (text, object, list or invalid) and the value.
   */
  const parseState = (raw) => {
    const trimmed = raw.trim();
    if (trimmed === '' || (trimmed[0] !== '{' && trimmed[0] !== '[')) {
      return { kind: 'text', value: raw };
    }
    try {
      const value = JSON.parse(trimmed);
      return { kind: Array.isArray(value) ? 'list' : 'object', value };
    }
    catch (error) {
      return { kind: 'invalid' };
    }
  };

  /**
   * Turns a state object into named fields, or null when it cannot be.
   *
   * @param {object} object
   *   The state.
   * @param {string} prefix
   *   The path of the object.
   * @param {Array} rows
   *   The fields found so far.
   *
   * @return {Array|null}
   *   Fields with a path, a value and the type of the value.
   */
  const flatten = (object, prefix = '', rows = []) => {
    const entries = Object.entries(object);
    for (let index = 0; index < entries.length; index++) {
      const [key, value] = entries[index];
      if (key === '' || key.includes('.')) {
        return null;
      }
      const path = prefix ? `${prefix}.${key}` : key;
      if (value && typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length) {
        if (!flatten(value, path, rows)) {
          return null;
        }
      }
      else if (value === null || ['string', 'number', 'boolean'].includes(typeof value)) {
        rows.push({ path, value: value === null ? '' : String(value), type: value === null ? 'null' : typeof value });
      }
      else {
        // Lists and empty objects have no fields to show.
        return null;
      }
    }
    return rows;
  };

  /**
   * Turns named fields back into a state object.
   *
   * @param {Array} rows
   *   The fields.
   *
   * @return {object}
   *   The object and the indexes of fields that clash with another one.
   */
  const unflatten = (rows) => {
    const object = {};
    const clashes = [];
    rows.forEach((row, index) => {
      const parts = row.path.trim().split('.');
      if (row.path.trim() === '') {
        return;
      }
      if (parts.some((part) => part === '')) {
        clashes.push(index);
        return;
      }
      let node = object;
      for (let depth = 0; depth < parts.length - 1; depth++) {
        if (!Object.hasOwn(node, parts[depth])) {
          node[parts[depth]] = {};
        }
        else if (!node[parts[depth]] || typeof node[parts[depth]] !== 'object') {
          clashes.push(index);
          return;
        }
        node = node[parts[depth]];
      }
      const last = parts[parts.length - 1];
      if (Object.hasOwn(node, last)) {
        clashes.push(index);
        return;
      }
      // Numbers, booleans and nulls keep their type while they still fit.
      let { value } = row;
      if (row.type === 'number' && value.trim() !== '' && !Number.isNaN(Number(value))) {
        value = Number(value);
      }
      else if (row.type === 'boolean' && (value === 'true' || value === 'false')) {
        value = value === 'true';
      }
      else if (row.type === 'null' && value === '') {
        value = null;
      }
      node[last] = value;
    });
    return { object, clashes };
  };

  /**
   * Reads the questions, or returns null when cards cannot show them.
   *
   * @param {string} raw
   *   The questions as typed.
   *
   * @return {Array|null}
   *   Questions with an ID and a definition, in order.
   */
  const parseQuestions = (raw) => {
    // No questions yet: show the cards, with the buttons to add one.
    if (raw.trim() === '') {
      return [];
    }
    let value;
    try {
      value = JSON.parse(raw);
    }
    catch (error) {
      return null;
    }
    if (!value || typeof value !== 'object' || Array.isArray(value)) {
      return null;
    }
    const questions = Object.entries(value).map(([id, definition]) => ({ id, definition }));
    const valid = questions.every(({ definition }) => definition && typeof definition === 'object' && !Array.isArray(definition) && ['noul', 'choice', 'score', 'box'].includes(definition.type));
    return valid ? questions : null;
  };

  /**
   * Whether a question has structured parts that the cards cannot edit.
   *
   * @param {object} definition
   *   The question.
   *
   * @return {boolean}
   *   TRUE when its instructions or criteria are objects.
   */
  const isStructured = (definition) => {
    const criteria = definition.criteria && typeof definition.criteria === 'object' ? Object.values(definition.criteria) : [];
    return typeof definition.instructions !== 'string' || criteria.some((value) => value !== null && typeof value === 'object');
  };

  /**
   * Counts the image slots with a file picked, as the server does.
   *
   * @param {HTMLFormElement} form
   *   The form.
   *
   * @return {number}
   *   The number of picked images; disabled slots are not sent.
   */
  const pickedImages = (form) => [...form.querySelectorAll('[data-aie-decision-images] [data-aie-file]')]
    .filter((picker) => {
      if (picker.closest('fieldset:disabled')) {
        return false;
      }
      const choice = picker.querySelector('input[type="radio"]:checked');
      const value = choice ? choice.value : '';
      if (value.startsWith('recent:')) {
        return true;
      }
      const field = value === 'upload' ? picker.querySelector('input[name$="[upload][fids]"]') : (value === 'media' ? picker.querySelector('[data-aie-file-media-value]') : null);
      return !!field && field.value.trim() !== '';
    }).length;

  /**
   * Returns what decides which models fit a request.
   *
   * @param {HTMLFormElement} form
   *   The form.
   *
   * @return {string}
   *   The shape: whether the state has fields and what each question uses.
   */
  const shapeOf = (form) => {
    const state = form.querySelector('[data-aie-decision-state]');
    const questions = form.querySelector('[data-aie-decision-questions]');
    const kind = state ? parseState(state.value).kind : 'text';
    let parts = 'invalid';
    try {
      const value = JSON.parse(questions.value);
      parts = Object.values(value).map((definition) => {
        if (!definition || typeof definition !== 'object') {
          return null;
        }
        const criteria = definition.criteria && typeof definition.criteria === 'object' ? Object.values(definition.criteria) : null;
        return [
          definition.type,
          typeof definition.instructions,
          criteria ? criteria.length : -1,
          criteria ? criteria.some((item) => item !== null) : false,
          criteria ? criteria.some((item) => item !== null && typeof item === 'object') : false,
        ];
      });
    }
    catch (error) {
      // Invalid questions fit no model; keep the last check.
    }
    return JSON.stringify([kind === 'text' ? 'text' : 'structured', parts, pickedImages(form)]);
  };

  /**
   * Refreshes the model check when the request needs other features.
   *
   * @param {HTMLFormElement} form
   *   The form.
   */
  const refreshModel = (form) => {
    clearTimeout(form.aieDecisionTimer);
    form.aieDecisionTimer = setTimeout(() => {
      const shape = shapeOf(form);
      const questions = form.querySelector('[data-aie-decision-questions]');
      if (!questions || shape === form.aieDecisionShape) {
        return;
      }
      form.aieDecisionShape = shape;
      questions.dispatchEvent(new Event('aie-decision-refresh'));
    }, 400);
  };

  /**
   * Splits instructions into text and backtick references.
   *
   * @param {string} text
   *   The instructions.
   *
   * @return {DocumentFragment}
   *   Text nodes and code chips.
   */
  const instructions = (text) => {
    const fragment = document.createDocumentFragment();
    text.split('`').forEach((part, index) => {
      if (part === '') {
        return;
      }
      fragment.append(index % 2 ? el('code', { class: 'aie-decision__ref', text: part }) : document.createTextNode(part));
    });
    return fragment;
  };

  /**
   * Returns the label of a question type.
   *
   * @param {string} type
   *   The type.
   *
   * @return {string}
   *   The label.
   */
  const typeLabel = (type) => ({
    noul: Drupal.t('Yes / No'),
    choice: Drupal.t('Choice'),
    score: Drupal.t('Score'),
    box: Drupal.t('Box'),
  })[type] || type;

  /**
   * Returns the text of a criterion.
   *
   * @param {*} value
   *   A description, an object or null.
   *
   * @return {string}
   *   The text.
   */
  const criterionText = (value) => {
    if (value === null || value === undefined) {
      return '';
    }
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
  };

  Drupal.behaviors.aieDecisionState = {
    attach(context) {
      once('aie-decision-state', '[data-aie-decision-state]', context).forEach((textarea) => {
        const { form } = textarea;
        const item = itemOf(textarea);
        const views = form.querySelector('[data-aie-view-switch="decision-state"]');
        const fieldsButton = views.querySelector('[data-aie-view="fields"]');
        const textButton = views.querySelector('[data-aie-view="text"]');
        const placeholders = {
          text: textarea.getAttribute('placeholder') || '',
          json: textarea.dataset.aieDecisionJsonPlaceholder || '',
        };
        const box = el('div', { class: 'aie-decision__fields' });
        const list = el('div', { class: 'aie-decision__field-list', role: 'list', 'aria-label': Drupal.t('State fields') });
        const add = el('button', {
          type: 'button',
          class: 'aie-decision__link',
          html: `${Drupal.aieIcon('plus', 14)}<span></span>`,
        });
        add.querySelector('span').textContent = textarea.dataset.aieDecisionAddField || Drupal.t('Add a field');
        box.append(list, add);
        item.after(box);
        let rows = [];
        let mode = 'json';
        const clashText = Drupal.t('Two state fields have the same name. Rename or remove one first: a field that clashes is not sent.');
        guard(form);

        // Writes the fields to the textarea and marks the ones that clash.
        const write = () => {
          const { object, clashes } = unflatten(rows);
          textarea.value = JSON.stringify(object, null, 2);
          // The textarea cannot hold a field that clashes, so asking, exporting
          // and the other views wait for the name to be fixed.
          setBlock(form, 'state', clashes.length ? clashText : '');
          list.querySelectorAll('.aie-decision__field').forEach((row, index) => {
            const clash = clashes.includes(index);
            row.classList.toggle('aie-decision__field--error', clash);
            row.querySelector('.aie-decision__path').setAttribute('aria-invalid', clash ? 'true' : 'false');
            row.querySelector('.aie-decision__field-error').hidden = !clash;
          });
          refreshModel(form);
        };

        const render = () => {
          list.textContent = '';
          rows.forEach((row, index) => {
            const long = row.value.length > 40 || row.value.includes('\n');
            const path = el('input', {
              type: 'text',
              class: 'aie-decision__path',
              value: row.path,
              'aria-label': Drupal.t('Field name'),
              placeholder: Drupal.t('name'),
              spellcheck: 'false',
              autocomplete: 'off',
            });
            const value = long
              ? el('textarea', { class: 'form-textarea form-element aie-decision__value', rows: 3 })
              : el('input', { type: 'text', class: 'form-text form-element aie-decision__value' });
            value.value = row.value;
            value.setAttribute('aria-label', Drupal.t('Value of @field', { '@field': row.path || Drupal.t('the new field') }));
            const remove = el('button', {
              type: 'button',
              class: 'aie-icon-btn',
              html: Drupal.aieIcon('trash', 15),
              'aria-label': Drupal.t('Remove @field', { '@field': row.path || Drupal.t('the new field') }),
              title: Drupal.t('Remove field'),
            });
            const error = el('p', {
              class: 'aie-decision__field-error',
              text: Drupal.t('Another field has this name, or a field inside it.'),
              hidden: true,
            });
            path.addEventListener('input', () => {
              row.path = path.value;
              const name = row.path || Drupal.t('the new field');
              value.setAttribute('aria-label', Drupal.t('Value of @field', { '@field': name }));
              remove.setAttribute('aria-label', Drupal.t('Remove @field', { '@field': name }));
              write();
            });
            value.addEventListener('input', () => {
              row.value = value.value;
              write();
            });
            remove.addEventListener('click', () => {
              rows.splice(index, 1);
              render();
              write();
              announce(Drupal.t('Field removed'));
              const next = list.querySelectorAll('.aie-decision__path')[Math.min(index, rows.length - 1)];
              (next || add).focus();
            });
            list.append(el('div', { class: 'aie-decision__field', role: 'listitem' }, [path, value, remove, error]));
          });
        };

        // Returns the text a state can be shown as, or null when it has
        // more than one field.
        const asText = () => {
          const parsed = parseState(textarea.value);
          if (parsed.kind === 'text' || parsed.kind === 'invalid') {
            return textarea.value;
          }
          const found = parsed.kind === 'object' ? flatten(parsed.value) : null;
          if (found && found.length === 0) {
            return '';
          }
          return found && found.length === 1 ? String(found[0].value) : null;
        };

        // The fields button works only for states that fields can show, and
        // the text button only for states that are or fit in one text.
        const updateFieldsButton = () => {
          const parsed = parseState(textarea.value);
          const usable = parsed.kind === 'text' || (parsed.kind === 'object' && flatten(parsed.value) !== null);
          fieldsButton.setAttribute('aria-disabled', usable ? 'false' : 'true');
          fieldsButton.title = usable ? '' : Drupal.t('This state has lists or is not valid JSON. Edit it as JSON.');
          if (textButton) {
            const fits = asText() !== null;
            textButton.setAttribute('aria-disabled', fits ? 'false' : 'true');
            textButton.title = fits ? '' : Drupal.t('This state has several fields. Remove all but one to use plain text.');
          }
        };

        // Returns whether the view changed; the switch follows either way.
        const show = (next) => {
          if (mode === 'fields' && next !== 'fields' && unflatten(rows).clashes.length) {
            // Another view would be built from the textarea, without the
            // field that clashes.
            refuse(clashText);
            return false;
          }
          if (next === 'text') {
            const text = asText();
            if (text === null) {
              announce(Drupal.t('This state has several fields. Remove all but one to use plain text.'));
              return false;
            }
            if (text !== textarea.value) {
              textarea.value = text;
              refreshModel(form);
            }
          }
          if (next === 'fields') {
            const parsed = parseState(textarea.value);
            let found = parsed.kind === 'object' ? flatten(parsed.value) : null;
            if (parsed.kind === 'text') {
              // Plain text becomes one field, so it can sit next to others.
              found = textarea.value.trim() === '' ? [{ path: '', value: '', type: 'string' }] : [{ path: 'text', value: textarea.value, type: 'string' }];
            }
            if (!found) {
              announce(Drupal.t('This state has lists or is not valid JSON. Edit it as JSON.'));
              return false;
            }
            rows = found;
            render();
            if (parsed.kind === 'text') {
              write();
            }
          }
          mode = next;
          item.hidden = mode === 'fields';
          box.hidden = mode !== 'fields';
          // Plain text reads as prose; JSON as code.
          textarea.classList.toggle('aie-decision__plain', mode === 'text');
          textarea.setAttribute('placeholder', mode === 'json' ? placeholders.json : placeholders.text);
          updateFieldsButton();
          return true;
        };

        // Disabled views are not pressed; this runs before the switch's own
        // click handler on the button.
        views.addEventListener('click', (event) => {
          const button = event.target.closest('[data-aie-view]');
          if (button && button.getAttribute('aria-disabled') === 'true') {
            event.stopPropagation();
          }
        }, true);
        // The switch also fires when content is added, such as a model
        // check; the fields are only rebuilt when the view changes.
        views.addEventListener('aie:view', (event) => {
          if (event.detail.value !== mode && !show(event.detail.value)) {
            Drupal.aieSetView(views, mode);
          }
        });
        add.addEventListener('click', () => {
          rows.push({ path: '', value: '', type: 'string' });
          render();
          // Keeps the marks of fields that clash.
          write();
          list.querySelector('.aie-decision__field:last-child .aie-decision__path').focus();
        });
        textarea.addEventListener('input', () => {
          updateFieldsButton();
          refreshModel(form);
        });

        const parsed = parseState(textarea.value);
        if (parsed.kind === 'text') {
          show('text');
        }
        else {
          show(parsed.kind === 'object' && flatten(parsed.value) ? 'fields' : 'json');
        }
        Drupal.aieSetView(views, mode);
      });
    },
  };

  Drupal.behaviors.aieDecisionQuestions = {
    attach(context) {
      once('aie-decision-questions', '[data-aie-decision-questions]', context).forEach((textarea) => {
        const { form } = textarea;
        const item = itemOf(textarea);
        const toggle = form.querySelector('[data-aie-decision-questions-toggle]');
        const jsonText = toggle.textContent;
        const count = form.querySelector('[data-aie-decision-count]');
        const run = form.querySelector('[data-aie-run-submit]');
        const box = el('div', { class: 'aie-decision__cards' });
        const list = el('div', { class: 'aie-decision__qlist' });
        const note = el('p', { class: 'aie-decision__hint aie-decision__hint--warning', hidden: true, role: 'status' });
        const adders = el('div', { class: 'aie-decision__addq' }, [el('span', { text: Drupal.t('Add a question:') })]);
        [['noul', Drupal.t('Yes / No')], ['choice', Drupal.t('Choice')], ['score', Drupal.t('Score')], ['box', Drupal.t('Box')]].forEach(([type, label]) => {
          const button = el('button', {
            type: 'button',
            class: 'aie-btn aie-btn--sm',
            html: `${Drupal.aieIcon('plus', 13)}<span></span>`,
            'data-type': type,
          });
          button.querySelector('span').textContent = label;
          button.setAttribute('aria-label', Drupal.t('Add a @type question', { '@type': label }));
          adders.append(button);
        });
        box.append(list, adders);
        item.after(note, box);
        let questions = [];
        let editing = null;
        let mode = 'cards';
        const idText = Drupal.t('Give each question its own ID first: until then the changes to the questions are not sent.');
        guard(form);

        // Whether a question has no ID or shares it, so the textarea, a JSON
        // object keyed by ID, cannot hold the cards.
        const unusableIds = () => {
          const ids = questions.map((question) => question.id.trim());
          return ids.some((id, index) => id === '' || ids.indexOf(id) !== index);
        };

        // Writes the questions to the textarea, unless an ID is unusable.
        const write = () => {
          const unusable = unusableIds();
          if (!unusable) {
            textarea.value = questions.length ? JSON.stringify(Object.fromEntries(questions.map((question) => [question.id.trim(), question.definition])), null, 2) : '';
          }
          // The textarea still has the questions as they were, so asking,
          // exporting and the JSON view wait for the IDs to be fixed.
          setBlock(form, 'questions', unusable ? idText : '');
          note.textContent = unusable ? idText : '';
          note.hidden = !unusable;
          update(questions.length);
          refreshModel(form);
          return !unusable;
        };

        // Shows the number of questions in the title and the run button.
        const update = (number) => {
          count.textContent = number;
          if (run && run.tagName === 'INPUT') {
            run.value = number ? Drupal.formatPlural(number, 'Ask 1 question', 'Ask @count questions') : Drupal.t('Ask');
          }
        };

        const field = (id, label, control, description) => {
          control.id = id;
          return el('div', { class: 'form-item aie-decision__edit-item' }, [
            el('label', { for: id, class: 'form-item__label', text: label }),
            control,
            description ? el('div', { class: 'form-item__description', text: description }) : null,
          ]);
        };

        // The editor of one question, in place of its card body.
        const editor = (question, index) => {
          const { definition } = question;
          const base = `${textarea.id}-q${index}`;
          const wrap = el('div', { class: 'aie-decision__q-edit' });
          const idInput = el('input', { type: 'text', class: 'form-text form-element aie-decision__mono', spellcheck: 'false', autocomplete: 'off' });
          idInput.value = question.id;
          const idError = el('p', { class: 'aie-decision__field-error', hidden: true, text: Drupal.t('Use a unique ID.') });
          idInput.addEventListener('input', () => {
            question.id = idInput.value;
            const ok = write();
            idInput.setAttribute('aria-invalid', ok ? 'false' : 'true');
            idError.hidden = ok;
          });
          wrap.append(field(`${base}-id`, Drupal.t('ID'), idInput, Drupal.t('Your code reads the answer by this ID.')), idError);

          const text = el('textarea', { class: 'form-textarea form-element', rows: 3 });
          text.value = definition.instructions;
          text.addEventListener('input', () => {
            definition.instructions = text.value;
            write();
          });
          wrap.append(field(`${base}-ins`, Drupal.t('Question'), text, Drupal.t('The complete question. Point at state fields with backticks, such as `ticket.message`.')));

          if (definition.type === 'choice') {
            const options = el('textarea', { class: 'form-textarea form-element aie-decision__mono', rows: 4, spellcheck: 'false' });
            options.value = Object.entries(definition.criteria || {}).map(([key, value]) => (value === null ? key : `${key}: ${value}`)).join('\n');
            options.addEventListener('input', () => {
              const criteria = {};
              options.value.split('\n').forEach((line) => {
                const at = line.indexOf(':');
                const key = (at === -1 ? line : line.slice(0, at)).trim();
                if (key !== '') {
                  const description = at === -1 ? '' : line.slice(at + 1).trim();
                  criteria[key] = description === '' ? null : description;
                }
              });
              definition.criteria = criteria;
              write();
            });
            wrap.append(field(`${base}-options`, Drupal.t('Options'), options, Drupal.t('One option per line: the key your code gets, then optionally a colon and what it means.')));
          }
          else if (definition.type === 'score') {
            const levels = el('textarea', { class: 'form-textarea form-element', rows: 4 });
            levels.value = Object.values(definition.criteria || {}).join('\n');
            levels.addEventListener('input', () => {
              definition.criteria = levels.value.split('\n').map((line) => line.trim()).filter((line) => line !== '');
              write();
            });
            wrap.append(field(`${base}-levels`, Drupal.t('Levels'), levels, Drupal.t('One level per line, lowest first. At least two.')));
          }
          else if (definition.type === 'box') {
            // Box questions take no criteria.
            wrap.append(el('p', { class: 'aie-decision__hint', text: Drupal.t('Name one target and the image to search, such as “the coffee mug in the target image”. Needs an image.') }));
          }
          else {
            const yes = el('input', { type: 'text', class: 'form-text form-element' });
            const no = el('input', { type: 'text', class: 'form-text form-element' });
            yes.value = definition.criteria ? definition.criteria.true || '' : '';
            no.value = definition.criteria ? definition.criteria.false || '' : '';
            const criteria = () => {
              // Criteria need both outcomes; with none the model decides.
              if (yes.value.trim() === '' && no.value.trim() === '') {
                delete definition.criteria;
              }
              else {
                definition.criteria = { true: yes.value, false: no.value };
              }
              write();
            };
            yes.addEventListener('input', criteria);
            no.addEventListener('input', criteria);
            wrap.append(
              field(`${base}-yes`, Drupal.t('Yes means (optional)'), yes),
              field(`${base}-no`, Drupal.t('No means (optional)'), no, Drupal.t('Fill in both, or leave both empty.')),
            );
          }
          const done = el('button', { type: 'button', class: 'aie-btn aie-btn--sm', text: Drupal.t('Done'), 'data-action': 'done' });
          wrap.append(el('div', { class: 'aie-decision__q-actions' }, [done]));
          return wrap;
        };

        const render = () => {
          list.textContent = '';
          questions.forEach((question, index) => {
            const { definition } = question;
            const open = editing === index;
            const head = el('div', { class: 'aie-decision__q-head' }, [
              el('span', { class: 'aie-decision__type', text: typeLabel(definition.type) }),
              el('span', { class: 'aie-decision__qid', text: question.id }),
              el('span', { class: 'aie-grow' }),
              el('button', {
                type: 'button',
                class: 'aie-icon-btn',
                html: Drupal.aieIcon('edit', 15),
                'data-action': 'edit',
                'aria-expanded': open ? 'true' : 'false',
                'aria-label': Drupal.t('Edit @id', { '@id': question.id }),
                title: Drupal.t('Edit question'),
              }),
              el('button', {
                type: 'button',
                class: 'aie-icon-btn',
                html: Drupal.aieIcon('trash', 15),
                'data-action': 'remove',
                'aria-label': Drupal.t('Remove @id', { '@id': question.id }),
                title: Drupal.t('Remove question'),
              }),
            ]);
            const card = el('article', { class: open ? 'aie-decision__q aie-decision__q--edit' : 'aie-decision__q', 'data-index': index }, [head]);
            if (open) {
              card.append(editor(question, index));
            }
            else {
              const body = el('p', { class: 'aie-decision__ins' });
              if (typeof definition.instructions === 'string') {
                body.append(definition.instructions.trim() === '' ? el('em', { text: Drupal.t('No question yet') }) : instructions(definition.instructions));
              }
              else {
                body.append(el('code', { class: 'aie-decision__structured', text: JSON.stringify(definition.instructions) }));
              }
              card.append(body);
              const criteria = definition.criteria && typeof definition.criteria === 'object' ? Object.entries(definition.criteria) : [];
              if (criteria.length) {
                card.append(el('ol', { class: 'aie-decision__crit' }, criteria.map(([key, value]) => el('li', {}, [
                  el('span', { class: 'aie-decision__key', text: key }),
                  el('span', { class: 'aie-decision__crit-text', text: criterionText(value) }),
                ]))));
              }
            }
            list.append(card);
          });
        };

        const show = (next) => {
          if (next === 'json' && mode === 'cards' && unusableIds()) {
            // The JSON would show the questions as they were.
            refuse(idText);
            return;
          }
          if (next === 'cards') {
            const parsed = parseQuestions(textarea.value);
            if (!parsed) {
              note.textContent = Drupal.t('Fix the JSON to see the questions as cards. Each question needs a type: noul, choice, score or box.');
              note.hidden = false;
              announce(note.textContent);
              return;
            }
            questions = parsed;
            editing = null;
            render();
          }
          note.hidden = true;
          mode = next;
          item.hidden = mode === 'cards';
          box.hidden = mode !== 'cards';
          toggle.textContent = mode === 'cards' ? jsonText : toggle.dataset.aieCardsText;
          toggle.setAttribute('aria-pressed', mode === 'cards' ? 'false' : 'true');
        };

        list.addEventListener('click', (event) => {
          const button = event.target.closest('button[data-action]');
          if (!button) {
            return;
          }
          const index = Number(button.closest('[data-index]').dataset.index);
          const question = questions[index];
          if (button.dataset.action === 'remove') {
            questions.splice(index, 1);
            editing = null;
            render();
            write();
            announce(Drupal.t('Removed question @id', { '@id': question.id }));
            const next = list.querySelectorAll('[data-action="edit"]')[Math.min(index, questions.length - 1)];
            (next || adders.querySelector('button')).focus();
          }
          else if (button.dataset.action === 'edit' && isStructured(question.definition)) {
            show('json');
            // The view stays on the cards while an ID needs a fix.
            if (mode === 'json') {
              textarea.focus();
              announce(Drupal.t('This question has structured parts. Edit it as JSON.'));
            }
          }
          else {
            editing = button.dataset.action === 'edit' && editing !== index ? index : null;
            render();
            const card = list.querySelector(`[data-index="${index}"]`);
            const target = editing === index ? card.querySelector('textarea') : card.querySelector('[data-action="edit"]');
            if (target) {
              target.focus();
            }
          }
        });
        list.addEventListener('keydown', (event) => {
          // Enter in a one-line field would submit the form.
          if (event.key === 'Enter' && event.target.matches('input')) {
            event.preventDefault();
            const done = event.target.closest('.aie-decision__q').querySelector('[data-action="done"]');
            if (done) {
              done.click();
            }
          }
        });
        adders.addEventListener('click', (event) => {
          const button = event.target.closest('button[data-type]');
          if (!button) {
            return;
          }
          const { type } = button.dataset;
          let number = questions.length + 1;
          while (questions.some((question) => question.id === `question_${number}`)) {
            number++;
          }
          const definition = { type, instructions: '' };
          if (type === 'choice') {
            definition.criteria = { option_1: null, option_2: null };
          }
          else if (type === 'score') {
            definition.criteria = [Drupal.t('Low'), Drupal.t('Medium'), Drupal.t('High')];
          }
          questions.push({ id: `question_${number}`, definition });
          editing = questions.length - 1;
          render();
          write();
          announce(Drupal.t('Question added'));
          list.querySelector(`[data-index="${editing}"] textarea`).focus();
        });
        toggle.addEventListener('click', () => show(mode === 'cards' ? 'json' : 'cards'));
        textarea.addEventListener('input', () => {
          const parsed = parseQuestions(textarea.value);
          if (parsed) {
            update(parsed.length);
          }
          refreshModel(form);
        });

        toggle.hidden = false;
        show(parseQuestions(textarea.value) ? 'cards' : 'json');
        form.aieDecisionShape = shapeOf(form);
      });
    },
  };

  /**
   * Turns the image pickers on or off for the selected model.
   *
   * @param {HTMLFormElement} form
   *   The form.
   */
  const updateImages = (form) => {
    const toggle = form.querySelector('[data-aie-decision-images-toggle]');
    const images = form.querySelector('[data-aie-decision-images]');
    const hint = form.querySelector('[data-aie-decision-images-hint]');
    if (!toggle || !images || !hint) {
      return;
    }
    if (hint.dataset.aieText === undefined) {
      hint.dataset.aieText = hint.textContent;
    }
    const check = form.querySelector('[data-aie-decision-image-support]');
    const off = check && check.dataset.aieDecisionImageSupport === '0';
    toggle.disabled = off;
    images.querySelectorAll('fieldset').forEach((fieldset) => {
      fieldset.disabled = off;
    });
    if (off && toggle.aieDecisionShow) {
      toggle.aieDecisionShow(false);
    }
    hint.textContent = off ? check.dataset.aieDecisionImagesOff : hint.dataset.aieText;
    hint.classList.toggle('aie-decision__hint--off', off);
    refreshModel(form);
  };

  Drupal.behaviors.aieDecisionImages = {
    attach(context) {
      once('aie-decision-images', '[data-aie-decision-images-toggle]', context).forEach((toggle) => {
        const form = toggle.closest('form');
        const images = form.querySelector('[data-aie-decision-images]');
        const label = toggle.querySelector('.aie-btn__label');
        const addText = label.textContent;
        toggle.aieDecisionShow = (open) => {
          toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
          label.textContent = open ? toggle.dataset.aieHideText : addText;
          images.hidden = !open;
        };
        // Open when an image is picked, as when a run with images is edited.
        toggle.aieDecisionShow([...images.querySelectorAll('input[type="radio"]:checked')].some((radio) => radio.value !== 'none'));
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
          toggle.aieDecisionShow(toggle.getAttribute('aria-expanded') !== 'true');
        });
        // Picked images count for the model check.
        images.addEventListener('change', () => refreshModel(form));
        updateImages(form);
      });
      // An upload or a media item replaces part of a picker.
      once('aie-decision-image-value', '[data-aie-decision-images] input[name$="[upload][fids]"], [data-aie-decision-images] [data-aie-file-media-value]', context).forEach((field) => {
        refreshModel(field.form);
      });
      // The check below the model select is replaced when the model changes.
      once('aie-decision-image-support', '[data-aie-decision-image-support]', context).forEach((check) => {
        const form = check.closest('form');
        if (form) {
          updateImages(form);
        }
      });
    },
  };

  /**
   * Shows or hides the code of each run for the answer view.
   *
   * @param {HTMLElement} results
   *   The results.
   * @param {string} view
   *   The view: answers, json or code.
   */
  const showRunCode = (results, view) => {
    results.querySelectorAll('[data-aie-run-code]').forEach((code) => {
      code.hidden = view !== 'code';
      const button = results.querySelector(`[aria-controls="${code.id}"]`);
      if (button) {
        button.setAttribute('aria-expanded', view === 'code' ? 'true' : 'false');
      }
    });
  };

  // The answer view switch shows the panes; the code of a run is the
  // toggle of the run card, so it follows here. The switch fires again
  // for each new run.
  Drupal.behaviors.aieDecisionView = {
    attach(context) {
      once('aie-decision-view', '[data-aie-view-switch="decision-result"]', context).forEach((group) => {
        const results = group.closest('.aie-results');
        group.addEventListener('aie:view', (event) => showRunCode(results, event.detail.value));
        showRunCode(results, group.dataset.aieViewValue || 'answers');
      });
    },
  };

  Drupal.behaviors.aieDecisionThreshold = {
    attach(context) {
      once('aie-decision-threshold', '[data-aie-decision-threshold]', context).forEach((box) => {
        const probability = Number(box.dataset.aieDecisionThreshold);
        const range = box.querySelector('input[type="range"]');
        const output = box.querySelector('output');
        const outcome = box.querySelector('[data-aie-decision-outcome]');
        const card = box.closest('.aie-decision__answer');
        const mark = card ? card.querySelector('[data-aie-decision-mark]') : null;
        const update = () => {
          const threshold = Number(range.value) / 100;
          output.textContent = threshold.toFixed(2);
          outcome.textContent = probability >= threshold ? box.dataset.yes : box.dataset.no;
          if (mark) {
            mark.style.left = `${range.value}%`;
          }
        };
        range.addEventListener('input', update);
        box.hidden = false;
        update();
      });
    },
  };

  /**
   * The format of exported decisions; see DecisionGenerator::FORMAT.
   */
  const FORMAT = 'ai_api_explorer_decision';

  /**
   * Offers JSON as a file download.
   *
   * @param {object} data
   *   The data.
   * @param {string} name
   *   The file name.
   */
  const download = (data, name) => {
    const blob = new Blob([`${JSON.stringify(data, null, 2)}\n`], { type: 'application/json' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = name;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  };

  /**
   * Builds the export of what is in the form now.
   *
   * @param {HTMLFormElement} form
   *   The explorer form.
   *
   * @return {object|null}
   *   The export, or null when the questions are not valid JSON.
   */
  const exportForm = (form) => {
    const raw = form.querySelector('[data-aie-decision-state]').value;
    const parsed = parseState(raw);
    const state = parsed.kind === 'object' || parsed.kind === 'list' ? parsed.value : raw;
    const questionsRaw = form.querySelector('[data-aie-decision-questions]').value.trim();
    let questions = {};
    if (questionsRaw !== '') {
      try {
        questions = JSON.parse(questionsRaw);
      }
      catch (error) {
        return null;
      }
    }
    const data = {
      format: FORMAT,
      version: 1,
      // Like the run titles: the text, or the fields with their values.
      title: (typeof state === 'string' || Array.isArray(state) ? String(state) : (flatten(state) || []).map((row) => `${row.path}: ${row.value}`).join(' · '))
        .replace(/\s+/g, ' ').trim().slice(0, 80),
      input: { state, questions },
    };
    const select = form.querySelector('select[name="provider[provider_model]"]');
    if (select && select.value) {
      const config = {};
      form.querySelectorAll('[name^="provider[config]["]').forEach((field) => {
        const key = field.name.slice('provider[config]['.length, -1);
        if (field.type === 'checkbox') {
          config[key] = field.checked;
        }
        else if (field.value !== '') {
          config[key] = field.value;
        }
      });
      const [provider, model] = select.value.split('__');
      data.settings = {
        provider: select.value === '__default__'
          ? { use_default: true, provider: '', model: '', config: {} }
          : { use_default: false, provider, model, config },
      };
    }
    return data;
  };

  /**
   * Summarizes an import for the preview, or throws when it is not one.
   *
   * @param {string} text
   *   The JSON.
   *
   * @return {string}
   *   The summary.
   */
  const describeImport = (text) => {
    const data = JSON.parse(text);
    if (!data || typeof data !== 'object' || Array.isArray(data)) {
      throw new Error(Drupal.t('Use an object with "state" and "questions".'));
    }
    if (data.format !== undefined && data.format !== FORMAT) {
      throw new Error(Drupal.t('This is not a decision.'));
    }
    const input = data.format ? data.input || {} : data;
    if (!('state' in input)) {
      throw new Error(Drupal.t('There is no state.'));
    }
    const parts = [typeof input.state === 'string' ? Drupal.t('Text state') : Drupal.t('State with fields')];
    const count = input.questions && typeof input.questions === 'object' ? Object.keys(input.questions).length : 0;
    parts.push(Drupal.formatPlural(count, '1 question', '@count questions'));
    const files = Array.isArray(input.files) ? input.files : [];
    if (files.length) {
      const included = files.filter((file) => file && typeof file.base64 === 'string').length;
      parts.push(included === files.length
        ? Drupal.formatPlural(files.length, '1 image', '@count images')
        : Drupal.formatPlural(files.length, '1 image by name only', '@count images by name only'));
    }
    const provider = data.settings && data.settings.provider;
    if (provider && (provider.model || provider.use_default)) {
      parts.push(provider.use_default ? Drupal.t('default model') : `${provider.provider} · ${provider.model}`);
    }
    if (data.response) {
      parts.push(Drupal.t('with answers'));
    }
    return parts.join(' · ');
  };

  Drupal.behaviors.aieDecisionExport = {
    attach(context) {
      once('aie-decision-export-form', '[data-aie-decision-export-form]', context).forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
          const data = exportForm(button.closest('form'));
          if (!data) {
            Drupal.aieToast(Drupal.t('Fix the questions JSON first.'));
            return;
          }
          download(data, 'decision.json');
        });
      });
      // The export of a run card is the shared one, handled by
      // explorer-export.js, which every explorer uses.
      once('aie-decision-import', '[data-aie-decision-import-json]', context).forEach((json) => {
        const dialog = json.closest('dialog');
        const preview = dialog.querySelector('[data-aie-decision-import-preview]');
        const file = dialog.querySelector('[data-aie-decision-import-file]');
        const show = () => {
          preview.classList.remove('is-error');
          if (!json.value.trim()) {
            preview.textContent = '';
            return;
          }
          try {
            preview.textContent = describeImport(json.value);
          }
          catch (error) {
            preview.textContent = Drupal.t('Not a decision: @error', { '@error': error.message });
            preview.classList.add('is-error');
          }
        };
        json.addEventListener('input', show);
        if (file) {
          file.addEventListener('change', () => {
            if (file.files[0]) {
              file.files[0].text().then((text) => {
                json.value = text;
                show();
              });
            }
          });
        }
      });
    },
  };
})(Drupal, once);
