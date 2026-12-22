/**
 * @file
 * The chat explorer: panels, tabs, message actions, export and import.
 */

((Drupal, once) => {
  'use strict';

  // The settings tab stays the same across AJAX refreshes of the chat.
  let activeTab = 'model';

  /**
   * Shows one settings tab.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {string} tab
   *   The tab key.
   */
  const showTab = (root, tab) => {
    activeTab = tab;
    root.querySelectorAll('[data-aie-chat-tab]').forEach((button) => {
      const selected = button.dataset.aieChatTab === tab;
      button.setAttribute('aria-selected', selected ? 'true' : 'false');
      button.tabIndex = selected ? 0 : -1;
    });
    root.querySelectorAll('[data-aie-chat-panel-id]').forEach((panel) => {
      panel.hidden = panel.dataset.aieChatPanelId !== tab;
    });
  };

  /**
   * Moves between the settings tabs with the arrow keys.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {KeyboardEvent} event
   *   The key press on a tab.
   */
  const tabKeys = (root, event) => {
    const tabs = Array.from(root.querySelectorAll('[data-aie-chat-tab]'));
    const current = tabs.indexOf(event.target);
    const next = {
      ArrowRight: current + 1,
      ArrowLeft: current - 1,
      Home: 0,
      End: tabs.length - 1,
    }[event.key];
    if (current === -1 || next === undefined) {
      return;
    }
    event.preventDefault();
    const tab = tabs[(next + tabs.length) % tabs.length];
    showTab(root, tab.dataset.aieChatTab);
    tab.focus();
  };

  /**
   * Opens a drawer or sheet on narrow screens, or closes them.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {string} panel
   *   "chats", "settings" or "none".
   */
  const showPanel = (root, panel) => {
    root.classList.toggle('aie-chat--chats', panel === 'chats');
    root.classList.toggle('aie-chat--settings', panel === 'settings');
    root.querySelectorAll('[aria-controls][data-aie-chat-panel]').forEach((toggle) => {
      toggle.setAttribute('aria-expanded', toggle.dataset.aieChatPanel === panel ? 'true' : 'false');
    });
  };

  /**
   * Shows the key model settings in the panel, from the settings dialog.
   *
   * The dialog holds every field of the provider configuration; the panel
   * lists a few values and offers reasoning effort, when the model has it,
   * as its own select that changes the field in the dialog.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   */
  const syncConfig = (root) => {
    const dialog = root.querySelector('#aie-chat-config');
    const summary = root.querySelector('[data-aie-chat-config-summary]');
    if (!dialog || !summary) {
      return;
    }
    // The provider element builds a details box; in the dialog it is open.
    dialog.querySelectorAll('details').forEach((details) => {
      details.open = true;
    });
    const fields = Array.from(dialog.querySelectorAll('input[name^="provider[config]"], select[name^="provider[config]"], textarea[name^="provider[config]"]'))
      .filter((field) => field.type !== 'hidden');
    summary.hidden = !fields.length;
    const label = (field) => {
      const own = field.id ? dialog.querySelector(`label[for="${CSS.escape(field.id)}"]`) : null;
      return own ? own.textContent.trim() : field.name.replace(/^.*\[(\w+)\]$/, '$1');
    };
    const value = (field) => {
      if (field.type === 'checkbox') {
        return field.checked ? Drupal.t('On') : Drupal.t('Off');
      }
      if (field.tagName === 'SELECT') {
        return field.selectedIndex >= 0 ? field.options[field.selectedIndex].text : '';
      }
      return field.value;
    };

    const reasoning = fields.find((field) => field.tagName === 'SELECT' && /reasoning/.test(field.name));
    const proxy = summary.querySelector('[data-aie-chat-reasoning]');
    const select = proxy.querySelector('select');
    proxy.hidden = !reasoning;
    if (reasoning) {
      if (!select.id) {
        select.id = 'aie-chat-reasoning';
      }
      select.replaceChildren(...Array.from(reasoning.options, (option) => new Option(option.text, option.value)));
      select.value = reasoning.value;
      select.onchange = () => {
        reasoning.value = select.value;
        reasoning.dispatchEvent(new Event('change', { bubbles: true }));
      };
    }

    const rows = summary.querySelector('[data-aie-chat-config-rows]');
    rows.replaceChildren();
    fields.filter((field) => field !== reasoning && value(field) !== '').slice(0, 4).forEach((field) => {
      const term = document.createElement('dt');
      term.textContent = label(field);
      const detail = document.createElement('dd');
      detail.textContent = value(field);
      rows.append(term, detail);
    });
  };

  /**
   * Edits the system instructions in a dialog: Save keeps, Cancel undoes.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   */
  const systemDialog = (root) => {
    const dialog = root.querySelector('#aie-chat-system');
    const field = root.querySelector('[data-aie-chat-system]');
    const preview = root.querySelector('[data-aie-chat-system-preview]');
    if (!dialog || !field || !preview) {
      return;
    }
    let saved = field.value;
    let keep = false;
    const fill = (text) => {
      field.value = text;
      // The Markdown editor shows the text again.
      field.dispatchEvent(new CustomEvent('drupal:mdx-fill', { detail: { content: text } }));
    };
    root.querySelectorAll('[data-aie-dialog-open="aie-chat-system"]').forEach((button) => {
      button.addEventListener('click', () => {
        saved = field.value;
        keep = false;
      });
    });
    dialog.addEventListener('close', () => {
      if (!keep && field.value !== saved) {
        fill(saved);
      }
    });
    dialog.querySelectorAll('[data-aie-chat-system-cancel]').forEach((button) => {
      button.addEventListener('click', () => dialog.close());
    });
    dialog.querySelector('[data-aie-chat-system-save]').addEventListener('click', () => {
      keep = true;
      const text = field.value.trim();
      preview.classList.toggle('is-empty', !text);
      preview.querySelector('[data-aie-chat-system-text]').textContent = text
        ? (text.length > 280 ? `${text.slice(0, 279)}…` : text)
        : preview.dataset.aieChatPlaceholder;
      dialog.close();
    });
  };

  /**
   * Lets messages be dragged to another place in the history.
   *
   * A message moves only when dragged by its handle. The drop sends a
   * "move" action; Move up does the same from the keyboard.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {function} act
   *   Runs a message action.
   */
  const dragMessages = (root, act) => {
    let from = null;
    const clear = () => {
      root.querySelectorAll('.is-drop-before, .is-drop-after, .is-dragging').forEach((item) => {
        item.classList.remove('is-drop-before', 'is-drop-after', 'is-dragging');
      });
    };
    root.addEventListener('pointerdown', (event) => {
      const handle = event.target.closest('[data-aie-chat-drag]');
      const message = handle ? handle.closest('.aie-msg[data-aie-msg]') : null;
      if (message && message.dataset.aieMsg !== '') {
        message.draggable = true;
      }
    });
    // A press without a drag leaves the text selectable again.
    root.addEventListener('pointerup', () => {
      root.querySelectorAll('.aie-msg[draggable="true"]').forEach((message) => {
        message.draggable = false;
      });
    });
    root.addEventListener('dragstart', (event) => {
      const message = event.target.closest && event.target.closest('.aie-msg[draggable="true"]');
      if (!message) {
        return;
      }
      from = Number(message.dataset.aieMsg);
      message.classList.add('is-dragging');
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', String(from));
    });
    root.addEventListener('dragover', (event) => {
      const message = from === null ? null : event.target.closest('.aie-msg[data-aie-msg]');
      if (!message || message.dataset.aieMsg === '') {
        return;
      }
      event.preventDefault();
      const box = message.getBoundingClientRect();
      const after = event.clientY > box.top + box.height / 2;
      root.querySelectorAll('.is-drop-before, .is-drop-after').forEach((item) => {
        if (item !== message) {
          item.classList.remove('is-drop-before', 'is-drop-after');
        }
      });
      message.classList.toggle('is-drop-after', after);
      message.classList.toggle('is-drop-before', !after);
    });
    root.addEventListener('drop', (event) => {
      const message = from === null ? null : event.target.closest('.aie-msg[data-aie-msg]');
      if (!message || message.dataset.aieMsg === '') {
        return;
      }
      event.preventDefault();
      const over = Number(message.dataset.aieMsg);
      const after = message.classList.contains('is-drop-after');
      // The place in the history once the message is taken out.
      let to = after ? over + 1 : over;
      if (from < to) {
        to--;
      }
      clear();
      if (to !== from) {
        act(`move:${from}:${to}`);
      }
      from = null;
    });
    root.addEventListener('dragend', (event) => {
      if (event.target.draggable) {
        event.target.draggable = false;
      }
      clear();
      from = null;
    });
  };

  /**
   * Describes the chat in some JSON, for the import preview.
   *
   * @param {string} text
   *   The JSON.
   *
   * @return {string}
   *   A summary, or an error.
   */
  const describe = (text) => {
    const data = JSON.parse(text);
    const messages = Array.isArray(data) ? data : data.messages;
    if (!Array.isArray(messages)) {
      throw new Error(Drupal.t('The JSON has no list of messages.'));
    }
    const roles = {};
    let calls = 0;
    messages.forEach((message) => {
      roles[message.role] = (roles[message.role] || 0) + 1;
      calls += (message.tool_calls || []).length;
    });
    const parts = Object.keys(roles).map((role) => `${roles[role]} ${role}`);
    let summary = Drupal.formatPlural(messages.length, '1 message', '@count messages');
    if (parts.length) {
      summary += `: ${parts.join(', ')}`;
    }
    if (calls) {
      summary += ` · ${Drupal.formatPlural(calls, '1 tool call', '@count tool calls')}`;
    }
    const model = data.settings && data.settings.provider ? data.settings.provider.model : null;
    if (model) {
      summary += ` · ${model}`;
    }
    return summary;
  };

  // Whether the thread was scrolled to its end, so new messages keep it
  // there, and where it was otherwise. Kept across AJAX refreshes.
  let threadAtEnd = true;
  let threadTop = 0;
  let threadChat = null;

  /**
   * Whether a thread is scrolled to its end, give or take a line.
   *
   * @param {HTMLElement} messages
   *   The scrolling thread.
   *
   * @return {boolean}
   *   TRUE at the end.
   */
  const isAtEnd = (messages) => messages.scrollHeight - messages.scrollTop - messages.clientHeight < 48;

  /**
   * Scrolls the thread to its end, if it was there before.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   */
  const followThread = (root) => {
    const messages = root.querySelector('[data-aie-chat-messages]');
    if (messages && threadAtEnd) {
      messages.scrollTop = messages.scrollHeight;
    }
  };

  /**
   * Shows the sent message and a placeholder answer until the server replies.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   */
  const showSent = (root) => {
    const input = root.querySelector('[data-aie-chat-input]');
    const role = root.querySelector('[data-aie-chat-role]');
    const text = input ? input.value.trim() : '';
    // An edit changes its message in place, not as a new turn.
    if (!text || (role && role.value !== 'user') || root.querySelector('[data-aie-chat-editing]') || !root.querySelector('.aie-chat__inner')) {
      return;
    }
    addMessage(root, 'user', Drupal.t('User'), 'aie-chat__bubble').textContent = text;
    addMessage(root, 'assistant', Drupal.t('Assistant'), 'aie-chat__answer aie-chat__answer--streaming');
    followThread(root);
  };

  /**
   * Adds a message to the thread while its answer streams.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {string} role
   *   The role.
   * @param {string} label
   *   The role label.
   * @param {string} className
   *   The class of the message body.
   *
   * @return {HTMLElement}
   *   The message body.
   */
  const addMessage = (root, role, label, className) => {
    const inner = root.querySelector('.aie-chat__inner');
    const message = document.createElement('div');
    message.className = `aie-msg aie-msg--${role}`;
    const head = document.createElement('div');
    head.className = 'aie-chat__role';
    const dot = document.createElement('span');
    dot.className = `aie-chat__dot aie-chat__dot--${role}`;
    const name = document.createElement('span');
    name.textContent = label;
    head.append(dot, name);
    const body = document.createElement('div');
    body.className = className;
    message.append(head, body);
    inner.querySelectorAll('.aie-empty').forEach((empty) => empty.remove());
    inner.insertBefore(message, inner.querySelector('.aie-chat__pending'));
    return body;
  };

  /**
   * Whether Send should stream the answer into the thread as it comes.
   *
   * An edit replaces its message, which only a full request does.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   *
   * @return {boolean}
   *   TRUE to stream.
   */
  const shouldStream = (root) => {
    const stream = root.querySelector('input[name="stream"]');
    const role = root.querySelector('[data-aie-chat-role]');
    const files = Array.from(root.querySelectorAll('.aie-chat__composer input[type="file"]')).some((input) => input.files && input.files.length);
    const editing = root.querySelector('[data-aie-chat-editing]');
    return Boolean(stream && stream.checked && (!role || role.value === 'user') && !files && !editing && root.querySelector('[data-aie-chat-stream]'));
  };

  /**
   * Streams the answer, then has the server add it to the history.
   *
   * @param {HTMLElement} root
   *   The chat explorer.
   * @param {HTMLElement} send
   *   The Send button, pressed again when streaming is not possible.
   */
  const streamAnswer = async (root, send) => {
    const form = send.form;
    const input = root.querySelector('[data-aie-chat-input]');
    const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
    const marker = `\n${token}`;
    const data = new FormData(form);
    const button = root.querySelector('[data-aie-chat-stream]');
    data.append(button.name, button.value);
    data.append('aie_stream_token', token);

    root.dataset.aieStreaming = '';
    send.setAttribute('aria-disabled', 'true');
    const text = input ? input.value.trim() : '';
    if (text) {
      addMessage(root, 'user', Drupal.t('User'), 'aie-chat__bubble').textContent = text;
    }
    const answer = addMessage(root, 'assistant', Drupal.t('Assistant'), 'aie-chat__answer aie-chat__answer--streaming');
    followThread(root);

    const fallBack = () => {
      // Send it the usual way; the server answers when it is complete.
      delete root.dataset.aieStreaming;
      root.dataset.aieNoStream = '';
      send.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    };

    let body = '';
    try {
      const response = await fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' });
      if (!response.ok || !response.body || !(response.headers.get('Content-Type') || '').startsWith('text/plain')) {
        fallBack();
        return;
      }
      const reader = response.body.getReader();
      const decoder = new TextDecoder();
      // eslint-disable-next-line no-constant-condition
      while (true) {
        // eslint-disable-next-line no-await-in-loop
        const { done, value } = await reader.read();
        if (done) {
          break;
        }
        body += decoder.decode(value, { stream: true });
        const end = body.indexOf(marker);
        // Hold back what may be the start of the marker.
        answer.textContent = end === -1 ? body.slice(0, Math.max(0, body.length - marker.length)) : body.slice(0, end);
        followThread(root);
      }
    }
    catch (error) {
      body += `${marker}${JSON.stringify({ text: answer.textContent, error: error.message })}`;
    }
    const end = body.indexOf(marker);
    const done = root.querySelector('[data-aie-chat-stream-done]');
    const field = root.querySelector('[data-aie-chat-streamed]');
    if (end === -1 || !done || !field) {
      fallBack();
      return;
    }
    answer.textContent = body.slice(0, end);
    field.value = body.slice(end + marker.length);
    done.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
  };

  /**
   * The rows a long tool group shows before "Show more".
   */
  const TOOL_ROWS = 4;

  /**
   * Adds search, picked chips and "Show more" to the tool picker.
   *
   * It also keeps the count on the Tools tab in step with the picked tools.
   *
   * @param {HTMLElement} picker
   *   The tool picker.
   */
  const toolPicker = (picker) => {
    const search = picker.querySelector('[data-aie-chat-tools-search]');
    const pickedBox = picker.querySelector('.aie-chat__tools-picked');
    const chips = picker.querySelector('[data-aie-chat-tools-picked]');
    const groups = Array.from(picker.querySelectorAll('[data-aie-chat-tool-group]'));
    const rows = Array.from(picker.querySelectorAll('[data-aie-chat-tool-row]'));
    const box = (row) => row.querySelector('input[type="checkbox"]');
    const expanded = new Set();

    // The server renders the count once, so it is set here on every change,
    // and left out at 0 like the server does.
    const renderCount = (count) => {
      const settings = picker.closest('.aie-chat__settings');
      const tab = settings ? settings.querySelector('[data-aie-chat-tab="tools"]') : null;
      if (!tab) {
        return;
      }
      let badge = tab.querySelector('.aie-count');
      if (!count) {
        if (badge) {
          badge.remove();
        }
        return;
      }
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'aie-count';
        tab.append(badge);
      }
      badge.textContent = String(count);
    };

    const renderChips = () => {
      chips.textContent = '';
      const checked = rows.filter((row) => box(row).checked);
      checked.forEach((row) => {
        const name = row.dataset.aieChatToolFn;
        const chip = document.createElement('span');
        chip.className = 'aie-chat__tchip';
        const text = document.createElement('span');
        text.textContent = name;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'aie-chat__tchip-remove';
        remove.setAttribute('aria-label', Drupal.t('Remove @tool', { '@tool': name }));
        remove.innerHTML = Drupal.aieIcon('close', 12);
        remove.addEventListener('click', () => {
          box(row).checked = false;
          update();
        });
        chip.append(text, remove);
        chips.append(chip);
      });
      if (!checked.length) {
        const none = document.createElement('span');
        none.className = 'aie-chat__hint';
        none.textContent = pickedBox.dataset.aieChatToolsNone || '';
        chips.append(none);
      }
      pickedBox.querySelector('[data-aie-chat-tools-clear]').hidden = !checked.length;
      renderCount(checked.length);
    };

    // Filters by the search, and folds long groups unless searched,
    // expanded or holding a picked tool.
    const filter = () => {
      const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      groups.forEach((group, index) => {
        const groupRows = rows.filter((row) => group.contains(row));
        let shown = 0;
        groupRows.forEach((row) => {
          const match = words.every((word) => row.dataset.aieChatToolRow.includes(word));
          const fold = !words.length && !expanded.has(index) && shown >= TOOL_ROWS && !box(row).checked;
          row.hidden = !match || fold;
          if (match && !fold) {
            shown++;
          }
        });
        const matches = groupRows.filter((row) => words.every((word) => row.dataset.aieChatToolRow.includes(word))).length;
        group.hidden = words.length > 0 && !matches;
        if (words.length && matches) {
          group.open = true;
        }
        let more = group.querySelector('.aie-chat__tool-more');
        const hidden = groupRows.filter((row) => row.hidden).length;
        if (!words.length && hidden) {
          if (!more) {
            more = document.createElement('button');
            more.type = 'button';
            more.className = 'aie-chat__link aie-chat__tool-more';
            more.addEventListener('click', () => {
              expanded.add(index);
              filter();
            });
            group.append(more);
          }
          more.textContent = Drupal.t('Show @count more', { '@count': hidden });
          more.hidden = false;
        }
        else if (more) {
          more.hidden = true;
        }
      });
    };

    const update = () => {
      renderChips();
      filter();
    };

    rows.forEach((row) => box(row).addEventListener('change', renderChips));
    search.addEventListener('input', filter);
    pickedBox.querySelector('[data-aie-chat-tools-clear]').addEventListener('click', () => {
      rows.forEach((row) => {
        box(row).checked = false;
      });
      update();
    });
    search.hidden = false;
    pickedBox.hidden = false;
    update();
  };

  /**
   * Shows the file input of the composer as a small Attach button.
   *
   * The native input stays the real field, hidden but focusable, so its
   * "No file chosen" text does not share the button's hover.
   *
   * @param {HTMLInputElement} input
   *   The file input.
   */
  const attachButton = (input) => {
    if (!input.id) {
      return;
    }
    input.classList.add('aie-chat__file-input');
    const label = document.createElement('label');
    label.className = 'aie-chat__attach-btn';
    label.htmlFor = input.id;
    label.innerHTML = `${Drupal.aieIcon('paperclip', 16)}<span></span>`;
    label.querySelector('span').textContent = Drupal.t('Attach file');
    input.after(label);
  };

  // The width of the settings panel, kept across AJAX refreshes and visits.
  const WIDTH_KEY = 'aie-chat-settings-width';
  const MIN_WIDTH = 320;
  const MAX_WIDTH = 760;
  // What the thread keeps when the panel grows.
  const MIN_THREAD = 360;
  let settingsWidth = null;
  try {
    settingsWidth = Number(window.localStorage.getItem(WIDTH_KEY)) || null;
  }
  catch (error) {
    // Without storage the panel starts at its default width.
  }

  /**
   * Adds a handle that resizes the settings panel on wide screens.
   *
   * The width is a CSS variable on the workspace, so the narrow layouts,
   * where the panel is a drawer, ignore it.
   *
   * @param {HTMLElement} panel
   *   The settings panel.
   */
  const settingsResizer = (panel) => {
    const ws = panel.closest('.aie-chat__ws');
    if (!ws) {
      return;
    }
    const handle = document.createElement('div');
    handle.className = 'aie-chat__resize';
    handle.tabIndex = 0;
    handle.setAttribute('role', 'separator');
    handle.setAttribute('aria-orientation', 'vertical');
    handle.setAttribute('aria-label', Drupal.t('Resize the request settings'));
    handle.setAttribute('aria-valuemin', String(MIN_WIDTH));
    handle.setAttribute('aria-valuemax', String(MAX_WIDTH));
    handle.title = Drupal.t('Drag to resize, double-click to reset');
    panel.prepend(handle);

    // The widest the panel can be without squeezing the thread.
    const maxWidth = () => {
      const chats = ws.querySelector('.aie-chat__chats');
      const side = chats && chats.offsetParent && getComputedStyle(chats).position !== 'absolute' ? chats.offsetWidth : 0;
      return Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, ws.clientWidth - side - MIN_THREAD));
    };
    const apply = (width, save) => {
      if (width === null) {
        ws.style.removeProperty('--aie-chat-settings-width');
      }
      else {
        width = Math.round(Math.min(maxWidth(), Math.max(MIN_WIDTH, width)));
        ws.style.setProperty('--aie-chat-settings-width', `${width}px`);
      }
      settingsWidth = width;
      handle.setAttribute('aria-valuenow', String(Math.round(panel.offsetWidth)));
      if (save) {
        try {
          if (width === null) {
            window.localStorage.removeItem(WIDTH_KEY);
          }
          else {
            window.localStorage.setItem(WIDTH_KEY, String(width));
          }
        }
        catch (error) {
          // The width then lasts until the page is left.
        }
      }
    };
    apply(settingsWidth, false);

    handle.addEventListener('pointerdown', (event) => {
      if (event.button !== 0) {
        return;
      }
      event.preventDefault();
      handle.setPointerCapture(event.pointerId);
      ws.classList.add('aie-chat--resizing');
      // The panel is on the right, so it grows as the pointer moves left.
      const startX = event.clientX;
      const startWidth = panel.offsetWidth;
      const move = (moveEvent) => apply(startWidth + startX - moveEvent.clientX, false);
      const stop = () => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', stop);
        handle.removeEventListener('pointercancel', stop);
        ws.classList.remove('aie-chat--resizing');
        apply(settingsWidth, true);
      };
      handle.addEventListener('pointermove', move);
      handle.addEventListener('pointerup', stop);
      handle.addEventListener('pointercancel', stop);
    });
    handle.addEventListener('dblclick', () => apply(null, true));
    handle.addEventListener('keydown', (event) => {
      const step = event.shiftKey ? 64 : 16;
      const width = {
        ArrowLeft: panel.offsetWidth + step,
        ArrowRight: panel.offsetWidth - step,
        Home: MIN_WIDTH,
        End: maxWidth(),
      }[event.key];
      if (width !== undefined) {
        event.preventDefault();
        apply(width, true);
      }
    });
  };

  Drupal.behaviors.aieChat = {
    attach(context) {
      // The provider element replaces the model settings when the model
      // changes.
      document.querySelectorAll('.aie-chat').forEach(syncConfig);
      once('aie-chat-tools', '[data-aie-chat-tools]', context).forEach(toolPicker);
      once('aie-chat-resize', '.aie-chat__settings', context).forEach(settingsResizer);
      once('aie-chat-attach', '.aie-chat__composer input[type="file"]', context).forEach(attachButton);
      once('aie-chat', '.aie-chat', context).forEach((root) => {
        // With streaming on, Send shows the answer while it comes in.
        const intercept = (event) => {
          if (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') {
            return;
          }
          const send = event.target instanceof Element ? event.target.closest('[data-aie-chat-send]') : null;
          if (!send) {
            return;
          }
          if (root.dataset.aieNoStream !== undefined) {
            delete root.dataset.aieNoStream;
            return;
          }
          if (root.dataset.aieStreaming !== undefined) {
            event.preventDefault();
            event.stopPropagation();
            return;
          }
          if (!shouldStream(root)) {
            showSent(root);
            return;
          }
          event.preventDefault();
          event.stopPropagation();
          streamAnswer(root, send);
        };
        root.addEventListener('mousedown', intercept, true);
        root.addEventListener('keydown', intercept, true);

        // Keep the open chat in the address, so a reload opens it again.
        if (root.dataset.aieChatUrl && window.history.replaceState) {
          const url = new URL(root.dataset.aieChatUrl, window.location.href);
          if (url.href !== window.location.href) {
            window.history.replaceState(window.history.state, '', url);
          }
        }

        // Runs a message action on the server.
        const act = (name) => {
          const value = root.querySelector('[data-aie-chat-action-value]');
          const submit = root.querySelector('[data-aie-chat-action-submit]');
          if (value && submit) {
            value.value = name;
            submit.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
          }
        };
        dragMessages(root, act);
        systemDialog(root);

        // Drawers and sheets on narrow screens.
        root.addEventListener('click', (event) => {
          const toggle = event.target.closest('[data-aie-chat-panel]');
          if (toggle) {
            showPanel(root, toggle.dataset.aieChatPanel);
          }

          const action = event.target.closest('[data-aie-chat-action]');
          // Deleting a chat cannot be undone, so it asks first.
          if (action && action.dataset.aieChatConfirm && !window.confirm(action.dataset.aieChatConfirm)) {
            return;
          }
          if (action) {
            act(action.dataset.aieChatAction);
          }

          const tab = event.target.closest('[data-aie-chat-tab]');
          if (tab) {
            showTab(root, tab.dataset.aieChatTab);
          }

        });

        showTab(root, activeTab);
        root.querySelector('[role="tablist"]')?.addEventListener('keydown', (event) => tabKeys(root, event));
        root.addEventListener('keydown', (event) => {
          if (event.key === 'Escape' && root.matches('.aie-chat--chats, .aie-chat--settings')) {
            showPanel(root, 'none');
          }
        });

        // The key model settings follow the fields in the dialog.
        root.addEventListener('change', (event) => {
          if (event.target.closest('#aie-chat-config')) {
            syncConfig(root);
          }
        });

        // Search the chats.
        const search = root.querySelector('[data-aie-chat-search]');
        if (search) {
          search.addEventListener('input', () => {
            const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
            root.querySelectorAll('[data-aie-chat-item]').forEach((item) => {
              item.hidden = !words.every((word) => item.dataset.aieChatItem.includes(word));
            });
          });
        }

        // The placeholder follows the role, and Ctrl + Enter sends.
        const input = root.querySelector('[data-aie-chat-input]');
        const role = root.querySelector('[data-aie-chat-role]');
        const placeholders = {
          user: Drupal.t('Write a user message…'),
          assistant: Drupal.t('Write an assistant message to steer the model…'),
          tool: Drupal.t('Paste a tool result…'),
        };
        if (input && role) {
          const update = () => {
            input.placeholder = placeholders[role.value] || placeholders.user;
          };
          role.addEventListener('change', update);
          update();
          input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
              event.preventDefault();
              const send = root.querySelector('[data-aie-chat-send]');
              if (send) {
                send.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
              }
            }
          });
        }

        // Another chat opens at its newest message. The same chat stays at
        // its end if it was there, so new answers show; otherwise it keeps
        // its place.
        const messages = root.querySelector('[data-aie-chat-messages]');
        if (messages) {
          const chat = root.dataset.aieChatUrl || '';
          messages.scrollTop = threadChat !== chat || threadAtEnd ? messages.scrollHeight : threadTop;
          threadChat = chat;
          threadAtEnd = isAtEnd(messages);
          threadTop = messages.scrollTop;
          messages.addEventListener('scroll', () => {
            threadAtEnd = isAtEnd(messages);
            threadTop = messages.scrollTop;
          }, { passive: true });
          // Images grow the thread once they load.
          messages.querySelectorAll('img').forEach((image) => {
            if (!image.complete) {
              image.addEventListener('load', () => followThread(root), { once: true });
            }
          });
        }
        const focus = root.querySelector('[data-aie-chat-focus]');
        if (focus) {
          focus.focus();
        }

        // Import: read a file into the JSON field and preview it.
        const json = root.querySelector('[data-aie-chat-import-json]');
        const file = root.querySelector('[data-aie-chat-import-file]');
        const preview = root.querySelector('[data-aie-chat-import-preview]');
        if (json && preview) {
          const show = () => {
            preview.classList.remove('is-error');
            if (!json.value.trim()) {
              preview.textContent = '';
              return;
            }
            try {
              preview.textContent = describe(json.value);
            }
            catch (error) {
              preview.textContent = Drupal.t('Not valid JSON: @error', { '@error': error.message });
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
        }
      });
    },
  };
})(Drupal, once);
