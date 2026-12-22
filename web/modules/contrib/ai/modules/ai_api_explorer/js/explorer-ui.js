/**
 * @file
 * Behaviours shared by the AI API Explorers.
 *
 * - Phone tabs between the Set up and Results panels.
 * - Toggle buttons that show and hide a panel (code, details).
 * - View switches: pressed buttons that show the panes of one view.
 * - The run count on the phone Results tab.
 * - Copy buttons and a short toast.
 * - Native dialogs opened by a button.
 * - A running card with Cancel while an explorer request is in flight.
 */

((Drupal, drupalSettings, once) => {
  'use strict';

  /**
   * Returns an icon of the ai_api_explorer icon pack.
   *
   * The icons are rendered on the server, see ExplorerUi::SCRIPT_ICONS.
   *
   * @param {string} name
   *   The icon name.
   * @param {number} size
   *   The size in pixels.
   *
   * @return {string}
   *   The SVG markup, or an empty string for an unknown icon.
   */
  Drupal.aieIcon = (name, size = 16) => {
    const template = document.createElement('template');
    template.innerHTML = drupalSettings.aiApiExplorer?.icons?.[name] || '';
    const svg = template.content.firstElementChild;
    if (!svg) {
      return '';
    }
    svg.setAttribute('width', size);
    svg.setAttribute('height', size);
    return svg.outerHTML;
  };

  /**
   * Formats a length in seconds, such as "0:08" or "1:04".
   *
   * Rounded first, so 119.6 is "2:00", not "1:60".
   *
   * @param {number} seconds
   *   The length.
   *
   * @return {string}
   *   The formatted length, or an empty string when it is not known.
   */
  Drupal.aieFormatLength = (seconds) => {
    if (!Number.isFinite(seconds) || seconds <= 0) {
      return '';
    }
    const total = Math.round(seconds);
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const rest = String(total % 60).padStart(2, '0');
    return hours ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`;
  };

  /**
   * Shows a short message at the bottom of the screen.
   *
   * @param {string} message
   *   The message.
   */
  Drupal.aieToast = (message) => {
    const toast = document.createElement('div');
    toast.className = 'aie-toast';
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    document.body.appendChild(toast);
    setTimeout(() => toast.remove(), 1800);
  };

  /**
   * Copies text to the clipboard.
   *
   * @param {string} text
   *   The text to copy.
   *
   * @return {Promise}
   *   Resolves when the text is copied.
   */
  Drupal.aieCopy = (text) => {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    document.execCommand('copy');
    area.remove();
    return Promise.resolve();
  };

  /**
   * Switches the phone tab of an explorer.
   *
   * @param {HTMLElement} root
   *   The .aie element.
   * @param {string} tab
   *   Either "setup" or "results".
   */
  Drupal.aieSetTab = (root, tab) => {
    root.classList.toggle('aie--tab-setup', tab === 'setup');
    root.classList.toggle('aie--tab-results', tab === 'results');
    root.querySelectorAll('[data-aie-tab]').forEach((button) => {
      button.setAttribute('aria-selected', button.dataset.aieTab === tab ? 'true' : 'false');
    });
  };

  Drupal.behaviors.aieTabs = {
    attach(context) {
      once('aie-tabs', '[data-aie-tab]', context).forEach((button) => {
        button.addEventListener('click', () => {
          Drupal.aieSetTab(button.closest('.aie'), button.dataset.aieTab);
        });
      });
      once('aie-root', '.aie', context).forEach((root) => {
        if (!root.classList.contains('aie--tab-results')) {
          root.classList.add('aie--tab-setup');
        }
      });
      // New results replace the region, with their run count.
      once('aie-run-count', '[data-aie-run-count]', context).forEach((results) => {
        const root = results.closest('.aie');
        const count = root ? root.querySelector('[data-aie-tab-count]') : null;
        if (count) {
          const runs = Number(results.dataset.aieRunCount);
          count.textContent = runs ? ` · ${runs}` : '';
        }
      });
    },
  };

  Drupal.behaviors.aieToggle = {
    attach(context) {
      once('aie-toggle', '[data-aie-toggle]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const target = document.getElementById(button.getAttribute('aria-controls'));
          if (!target) {
            return;
          }
          const open = button.getAttribute('aria-expanded') !== 'true';
          button.setAttribute('aria-expanded', open ? 'true' : 'false');
          target.hidden = !open;
        });
      });
    },
  };

  // The views picked on this page, by switch name, so they stay when the
  // results are replaced.
  const pickedViews = {};

  /**
   * Shows the panes of the pressed view of a switch.
   *
   * @param {HTMLElement} group
   *   The switch, built by ExplorerUi::viewSwitch().
   */
  const applyView = (group) => {
    const name = group.dataset.aieViewSwitch;
    const value = group.dataset.aieViewValue;
    group.querySelectorAll('[data-aie-view]').forEach((button) => {
      button.setAttribute('aria-pressed', button.dataset.aieView === value ? 'true' : 'false');
    });
    const scope = group.closest(group.dataset.aieViewScope || '.aie') || document.body;
    scope.setAttribute(`data-aie-view-${name}`, value);
    scope.querySelectorAll('[data-aie-view-pane]').forEach((pane) => {
      const pairs = pane.dataset.aieViewPane.split(/\s+/).filter((pair) => pair.startsWith(`${name}:`));
      if (pairs.length) {
        pane.hidden = !pairs.includes(`${name}:${value}`);
      }
    });
    group.dispatchEvent(new CustomEvent('aie:view', { bubbles: true, detail: { name, value } }));
  };

  /**
   * Presses a view of a switch.
   *
   * @param {HTMLElement} group
   *   The switch.
   * @param {string} value
   *   The view.
   */
  Drupal.aieSetView = (group, value) => {
    const { aieViewSwitch: name, aieViewRemember: remember } = group.dataset;
    group.dataset.aieViewValue = value;
    if (remember !== 'none') {
      pickedViews[name] = value;
    }
    if (remember === 'storage') {
      try {
        window.localStorage.setItem(`aie-view:${name}`, value);
      }
      catch (e) {
        // The view is only remembered across visits when storage works.
      }
    }
    applyView(group);
  };

  Drupal.behaviors.aieViewSwitch = {
    attach(context) {
      const added = once('aie-view-switch', '[data-aie-view-switch]', context);
      added.forEach((group) => {
        const { aieViewSwitch: name, aieViewRemember: remember } = group.dataset;
        const values = [...group.querySelectorAll('[data-aie-view]')].map((button) => button.dataset.aieView);
        let value = remember !== 'none' ? pickedViews[name] : undefined;
        if (value === undefined && remember === 'storage') {
          try {
            value = window.localStorage.getItem(`aie-view:${name}`) ?? undefined;
          }
          catch (e) {
            // Without storage the default view is used.
          }
        }
        group.dataset.aieViewValue = values.includes(value) ? value : group.dataset.aieViewDefault;
        group.querySelectorAll('[data-aie-view]').forEach((button) => {
          button.addEventListener('click', () => Drupal.aieSetView(group, button.dataset.aieView));
        });
        group.hidden = false;
        applyView(group);
      });
      // New panes, such as a new run, follow the switches around them.
      if (context !== document) {
        document.querySelectorAll('[data-aie-view-switch][data-aie-view-value]').forEach((group) => {
          const scope = group.closest(group.dataset.aieViewScope || '.aie');
          if (!added.includes(group) && scope && scope.contains(context)) {
            applyView(group);
          }
        });
      }
    },
  };

  Drupal.behaviors.aieCopy = {
    attach(context) {
      once('aie-copy', '[data-aie-copy]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const selector = button.dataset.aieCopy;
          let text = button.dataset.aieCopyText;
          if (text === undefined) {
            const target = selector ? document.querySelector(selector) : null;
            if (!target) {
              return;
            }
            text = target.value !== undefined ? target.value : target.textContent;
          }
          Drupal.aieCopy(text).then(() => {
            Drupal.aieToast(button.dataset.aieCopied || Drupal.t('Copied'));
          });
        });
      });
    },
  };

  // Copy PHP in the page actions copies the code of the newest run.
  Drupal.behaviors.aieCopyLatest = {
    attach(context) {
      once('aie-copy-latest', '[data-aie-copy-latest]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const root = button.closest('.aie');
          const code = root ? root.querySelector('[data-aie-runs] [data-aie-run-code] .aie-code__pre') : null;
          if (!code) {
            Drupal.aieToast(Drupal.t('Run the explorer first, then copy its PHP.'));
            return;
          }
          Drupal.aieCopy(code.textContent).then(() => {
            Drupal.aieToast(Drupal.t('PHP of the newest run copied'));
          });
        });
      });
    },
  };

  Drupal.behaviors.aieDialog = {
    attach(context) {
      once('aie-dialog-open', '[data-aie-dialog-open]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const dialog = document.getElementById(button.dataset.aieDialogOpen);
          if (dialog && typeof dialog.showModal === 'function') {
            dialog.showModal();
          }
        });
      });
      once('aie-dialog-close', '[data-aie-dialog-close]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const dialog = button.closest('dialog');
          if (dialog) {
            dialog.close();
          }
        });
      });
    },
  };

  // Retry presses the run button again with the current form values.
  Drupal.behaviors.aieRerun = {
    attach(context) {
      once('aie-rerun', '[data-aie-rerun]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const root = button.closest('.aie');
          const run = root ? root.querySelector('[data-aie-run-submit]') : null;
          if (run) {
            run.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
          }
        });
      });
    },
  };

  /**
   * Holds the run buttons of a form while another request of it is busy.
   *
   * Other AJAX in an explorer, such as picking a model, disables its field
   * until it is done. A run sent meanwhile would go without that field, so
   * a run pressed while held waits and is sent when the request is done.
   *
   * @param {Drupal.Ajax} ajax
   *   The AJAX object of the request.
   * @param {boolean} busy
   *   Whether the request starts or ends.
   */
  const holdRuns = (ajax, busy) => {
    const form = ajax.element ? ajax.element.form : null;
    if (!form || ajax.element.hasAttribute('data-aie-run-submit')) {
      return;
    }
    form.querySelectorAll('[data-aie-run-submit]').forEach((button) => {
      button.toggleAttribute('data-aie-held', busy);
      button.setAttribute('aria-disabled', busy ? 'true' : 'false');
      if (!busy && button.hasAttribute('data-aie-queued')) {
        button.removeAttribute('data-aie-queued');
        // Let the response replace the form first; the button may be new.
        setTimeout(() => {
          const run = button.isConnected ? button : document.querySelector(`[data-aie-run-submit][name="${button.name}"]`);
          if (run) {
            run.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
          }
        }, 0);
      }
    });
  };

  /**
   * Queues a run pressed while its form is busy, instead of sending it.
   *
   * @param {Event} event
   *   A mousedown or key event, caught before it reaches the button.
   */
  const queueHeldRun = (event) => {
    if (event.type !== 'mousedown' && event.key !== 'Enter' && event.key !== ' ') {
      return;
    }
    const button = event.target instanceof Element ? event.target.closest('[data-aie-run-submit][data-aie-held]') : null;
    if (!button) {
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    button.setAttribute('data-aie-queued', '');
  };
  document.addEventListener('mousedown', queueHeldRun, true);
  document.addEventListener('keydown', queueHeldRun, true);
  document.addEventListener('keypress', queueHeldRun, true);

  // Keep a handle on the request of explorer submits, so Cancel can abort it.
  if (Drupal.Ajax && !Drupal.Ajax.prototype.aieWrapped) {
    const beforeSend = Drupal.Ajax.prototype.beforeSend;
    const success = Drupal.Ajax.prototype.success;
    const error = Drupal.Ajax.prototype.error;
    Drupal.Ajax.prototype.beforeSend = function aieBeforeSend(xhr, options) {
      this.aieXhr = xhr;
      holdRuns(this, true);
      return beforeSend.call(this, xhr, options);
    };
    Drupal.Ajax.prototype.success = function aieSuccess(response, status) {
      holdRuns(this, false);
      return success.call(this, response, status);
    };
    Drupal.Ajax.prototype.error = function aieError(xhr, uri, customMessage) {
      holdRuns(this, false);
      return error.call(this, xhr, uri, customMessage);
    };
    Drupal.Ajax.prototype.aieWrapped = true;
  }

  /**
   * Builds the running card shown while a run is in flight.
   *
   * @param {string} label
   *   What is running.
   *
   * @return {HTMLElement}
   *   The card.
   */
  const runningCard = (label) => {
    const card = document.createElement('div');
    card.className = 'aie-progress';
    card.setAttribute('role', 'status');
    card.dataset.aieRunning = '';
    card.innerHTML = '<span class="aie-spin" aria-hidden="true"></span><span class="aie-progress__text"><strong></strong><span data-aie-elapsed></span></span><button type="button" class="aie-btn aie-btn--sm aie-btn--ghost" data-aie-cancel></button>';
    card.querySelector('strong').textContent = label;
    card.querySelector('[data-aie-cancel]').textContent = Drupal.t('Cancel');
    return card;
  };

  Drupal.behaviors.aieRunning = {
    attach(context) {
      once('aie-run-submit', '[data-aie-run-submit]', context).forEach((button) => {
        const start = () => {
          const root = button.closest('.aie');
          const list = root ? root.querySelector('[data-aie-runs]') : null;
          if (!list) {
            return;
          }
          list.querySelectorAll('[data-aie-running]').forEach((card) => card.remove());
          const empty = list.querySelector('[data-aie-runs-empty]');
          if (empty) {
            empty.hidden = true;
          }
          const card = runningCard(button.dataset.aieRunLabel || Drupal.t('Running'));
          list.prepend(card);
          Drupal.aieSetTab(root, 'results');
          // Bring the results into view: after a long set up panel the new
          // run would start out of sight.
          const region = list.closest('.aie-results') || list;
          const top = region.getBoundingClientRect().top;
          if (top < 0 || top > window.innerHeight * 0.6) {
            region.scrollIntoView({
              block: 'start',
              behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
            });
          }
          const started = Date.now();
          const elapsed = card.querySelector('[data-aie-elapsed]');
          const timer = setInterval(() => {
            if (!card.isConnected) {
              clearInterval(timer);
              return;
            }
            elapsed.textContent = Drupal.t('@seconds s', { '@seconds': Math.round((Date.now() - started) / 1000) });
          }, 1000);
          // Cleared on detach, when the response replaces the results.
          card.aieTimer = timer;
          card.querySelector('[data-aie-cancel]').addEventListener('click', () => {
            const ajax = (Drupal.ajax.instances || []).find((instance) => instance && instance.element === button);
            if (ajax && ajax.aieXhr) {
              ajax.aieXhr.abort();
              // jQuery reports an abort as neither success nor error, so
              // core would keep the request "in progress" and ignore every
              // later press of the button until the page is reloaded. Run
              // the error clean-up (progress, disabled state, held runs) and
              // swallow the AjaxError it throws for the aborted request.
              try {
                ajax.error(ajax.aieXhr, ajax.url);
              } catch (e) {
                // The AjaxError describes the abort; nothing to report.
              }
              ajax.ajaxing = false;
            }
            clearInterval(timer);
            card.remove();
            if (empty) {
              empty.hidden = false;
            }
            Drupal.aieToast(Drupal.t('Cancelled. The provider may still finish the request.'));
          });
        };
        // Drupal AJAX submits on mousedown, and on Enter or Space.
        button.addEventListener('mousedown', start);
        button.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' || event.key === ' ') {
            start();
          }
        });
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      const cards = context.matches && context.matches('[data-aie-running]') ? [context] : Array.from(context.querySelectorAll('[data-aie-running]'));
      cards.forEach((card) => clearInterval(card.aieTimer));
    },
  };
})(Drupal, drupalSettings, once);
