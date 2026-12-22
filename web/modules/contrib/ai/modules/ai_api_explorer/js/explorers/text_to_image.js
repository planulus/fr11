/**
 * @file
 * Behaviours of the text to image explorer.
 *
 * - A stepper for the number of images.
 * - Ctrl + Enter in the prompt generates, and Clear empties it.
 * - The Grid view of the results only with images.
 * - "Save to media" on each image.
 * - Image placeholders in the running card.
 * - On phones, a settings summary, with the settings in a bottom sheet.
 */

((Drupal, once) => {
  'use strict';

  const EXPLORER = 'text_to_image_generator';
  const VIEW = 't2i-results';
  /**
   * Returns the explorer root of an element, if it is this explorer.
   *
   * @param {HTMLElement} element
   *   An element in the explorer.
   *
   * @return {HTMLElement|null}
   *   The .aie element.
   */
  const explorerRoot = (element) => {
    const root = element.closest('.aie');
    return root && root.dataset.aieExplorer === EXPLORER ? root : null;
  };

  /**
   * Returns the text of the label of a checked radio.
   *
   * @param {HTMLElement} root
   *   The explorer root.
   * @param {string} name
   *   The radio name.
   * @param {string} selector
   *   An element in the label to read instead of the whole label.
   *
   * @return {string}
   *   The text, or an empty string.
   */
  const checkedLabel = (root, name, selector = '') => {
    const radio = root.querySelector(`input[name="${name}"]:checked`);
    const label = radio ? root.querySelector(`label[for="${radio.id}"]`) : null;
    const part = label && selector ? label.querySelector(selector) : label;
    return part ? part.textContent.trim() : '';
  };

  /**
   * Returns the aspect ratio of a size option, such as "1024 / 1536".
   *
   * @param {string} size
   *   The size option.
   *
   * @return {string}
   *   The ratio for CSS.
   */
  const ratioOf = (size) => {
    const match = /^(\d+)\s*[x×*:]\s*(\d+)$/i.exec(size || '');
    return match ? `${match[1]} / ${match[2]}` : '1 / 1';
  };

  Drupal.behaviors.aieTextToImageView = {
    attach(context) {
      // Without images there is no view switch, and no grid.
      once('aie-t2i-results', '[data-aie-runs]', context).forEach((runs) => {
        const root = explorerRoot(runs);
        if (root && !root.querySelector(`[data-aie-view-switch="${VIEW}"]`)) {
          root.removeAttribute(`data-aie-view-${VIEW}`);
        }
      });
    },
  };

  // The image whose "Save to media" was pressed, to show again when the
  // results come back.
  let savingMedia = null;

  Drupal.behaviors.aieTextToImageMedia = {
    attach(context) {
      once('aie-t2i-media', '[data-aie-t2i-media]', context).forEach((button) => {
        const root = explorerRoot(button);
        const save = root ? root.querySelector('[data-aie-t2i-media-save]') : null;
        if (!save) {
          return;
        }
        const fid = button.dataset.aieT2iMedia;
        const select = root.querySelector(`[data-aie-t2i-media-type-for="${fid}"]`);
        button.hidden = false;
        if (select) {
          select.hidden = false;
        }
        button.addEventListener('click', () => {
          root.querySelector('[data-aie-t2i-media-fid]').value = fid;
          root.querySelector('[data-aie-t2i-media-type]').value = select ? select.value : '';
          button.disabled = true;
          button.querySelector('.aie-btn__label').textContent = Drupal.t('Saving…');
          savingMedia = fid;
          // Drupal AJAX submits buttons on mousedown.
          save.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        });
      });
      // The results were replaced: open the image again, with the link to
      // the media or the error.
      if (savingMedia === null) {
        return;
      }
      const done = context.querySelector && context.querySelector(`[data-aie-t2i-media-saved="${savingMedia}"], [data-aie-t2i-media-failed="${savingMedia}"]`);
      const dialog = done ? done.closest('dialog') : null;
      if (!done) {
        return;
      }
      savingMedia = null;
      if (dialog && typeof dialog.showModal === 'function') {
        dialog.showModal();
      }
      if (done.hasAttribute('data-aie-t2i-media-saved')) {
        done.focus();
        Drupal.aieToast(Drupal.t('Saved to the media library'));
        return;
      }
      // The error was added while the preview was closed, so its alert is
      // not read out. Read it out, and put focus on the button to try again.
      Drupal.announce(done.textContent.replace(/\s+/g, ' ').trim(), 'assertive');
      const retry = dialog ? dialog.querySelector(`[data-aie-t2i-media="${done.dataset.aieT2iMediaFailed}"]`) : null;
      if (retry) {
        retry.focus();
      }
    },
  };

  Drupal.behaviors.aieTextToImageCount = {
    attach(context) {
      once('aie-t2i-count', '[data-aie-t2i-count]', context).forEach((input) => {
        const min = () => parseInt(input.min, 10) || 1;
        const max = () => parseInt(input.max, 10) || 10;
        const stepper = document.createElement('div');
        stepper.className = 'aie-text-to-image__stepper';
        const update = () => {
          const value = parseInt(input.value, 10) || min();
          stepper.querySelector('[data-step="-1"]').disabled = value <= min();
          stepper.querySelector('[data-step="1"]').disabled = value >= max();
        };
        const button = (step, label) => {
          const element = document.createElement('button');
          element.type = 'button';
          element.className = 'aie-text-to-image__step';
          element.dataset.step = String(step);
          element.setAttribute('aria-label', label);
          element.innerHTML = Drupal.aieIcon(step < 0 ? 'minus' : 'plus', 16);
          element.addEventListener('click', () => {
            const value = (parseInt(input.value, 10) || min()) + step;
            input.value = String(Math.min(max(), Math.max(min(), value)));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            update();
          });
          return element;
        };
        input.before(stepper);
        stepper.append(button(-1, Drupal.t('Fewer images')), input, button(1, Drupal.t('More images')));
        input.addEventListener('input', update);
        update();
      });
    },
  };

  Drupal.behaviors.aieTextToImagePrompt = {
    attach(context) {
      once('aie-t2i-prompt', '[data-aie-t2i-prompt]', context).forEach((prompt) => {
        const root = explorerRoot(prompt);
        if (!root) {
          return;
        }
        prompt.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            const run = root.querySelector('[data-aie-run-submit]');
            if (run) {
              run.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
            }
          }
        });
        const foot = document.createElement('div');
        foot.className = 'aie-text-to-image__prompt-foot';
        foot.innerHTML = '<span class="aie-text-to-image__keys"></span><span class="aie-grow"></span><button type="button" class="aie-text-to-image__clear"></button>';
        foot.querySelector('.aie-text-to-image__keys').textContent = Drupal.t('Ctrl + Enter to generate');
        const clear = foot.querySelector('button');
        clear.textContent = Drupal.t('Clear');
        clear.setAttribute('aria-label', Drupal.t('Clear the prompt'));
        clear.addEventListener('click', () => {
          prompt.value = '';
          prompt.dispatchEvent(new Event('input', { bubbles: true }));
          prompt.focus();
        });
        const wrapper = prompt.closest('.form-textarea-wrapper');
        (wrapper || prompt).after(foot);
      });
    },
  };

  /**
   * Adds a placeholder per image to the running card.
   *
   * @param {HTMLElement} root
   *   The explorer root.
   */
  const addPlaceholders = (root) => {
    const card = root.querySelector('[data-aie-running]');
    if (!card || card.querySelector('.aie-text-to-image__skeletons')) {
      return;
    }
    const countInput = root.querySelector('[data-aie-t2i-count]');
    const count = Math.max(1, Math.min(10, parseInt(countInput ? countInput.value : '1', 10) || 1));
    const size = root.querySelector('input[name="size"]:checked');
    const last = root.querySelector('[data-aie-t2i-last]');
    if (last) {
      const hint = document.createElement('span');
      hint.className = 'aie-text-to-image__took';
      hint.textContent = last.textContent;
      card.querySelector('.aie-progress__text').append(hint);
    }
    const wrap = document.createElement('div');
    wrap.className = 'aie-text-to-image__skeletons';
    wrap.setAttribute('aria-hidden', 'true');
    for (let number = 1; number <= count; number++) {
      const tile = document.createElement('div');
      tile.className = 'aie-text-to-image__skeleton';
      tile.style.aspectRatio = ratioOf(size ? size.value : '');
      tile.innerHTML = '<span class="aie-spin"></span><span></span>';
      tile.lastChild.textContent = Drupal.t('Image @number of @count', { '@number': number, '@count': count });
      wrap.append(tile);
    }
    card.append(wrap);
  };

  Drupal.behaviors.aieTextToImageRunning = {
    attach(context) {
      once('aie-t2i-run', '[data-aie-run-submit]', context).forEach((button) => {
        const root = explorerRoot(button);
        if (!root) {
          return;
        }
        // The shared behaviour adds the running card on the same events.
        const start = () => {
          // The running card shows in the runs view; the remembered view
          // comes back with the results.
          root.setAttribute(`data-aie-view-${VIEW}`, 'runs');
          setTimeout(() => addPlaceholders(root), 0);
        };
        button.addEventListener('mousedown', start);
        button.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' || event.key === ' ') {
            start();
          }
        });
      });
    },
  };

  Drupal.behaviors.aieTextToImageSheet = {
    attach(context) {
      once('aie-t2i-sheet', '[data-aie-t2i-settings]', context).forEach((settings) => {
        const root = explorerRoot(settings);
        if (!root || typeof HTMLDialogElement !== 'function') {
          return;
        }
        root.classList.add('aie-text-to-image--sheet');

        const summary = document.createElement('div');
        summary.className = 'aie-text-to-image__summary';
        summary.innerHTML = `<span class="aie-text-to-image__chips"></span><button type="button" class="aie-btn aie-btn--sm" aria-haspopup="dialog">${Drupal.aieIcon('settings', 14)}<span class="aie-btn__label"></span></button>`;
        summary.querySelector('.aie-btn__label').textContent = Drupal.t('Settings');
        const chips = summary.querySelector('.aie-text-to-image__chips');
        settings.before(summary);

        // Where the settings go back to when the sheet closes.
        const marker = document.createElement('span');
        marker.hidden = true;
        settings.before(marker);

        const sheet = document.createElement('dialog');
        sheet.className = 'aie-text-to-image__sheet';
        sheet.setAttribute('aria-label', Drupal.t('Image settings'));
        sheet.innerHTML = `<div class="aie-text-to-image__sheet-head"><span class="aie-text-to-image__grab" aria-hidden="true"></span><div class="aie-text-to-image__sheet-row"><strong></strong><button type="button" class="aie-icon-btn">${Drupal.aieIcon('close', 18)}</button></div></div>`;
        sheet.querySelector('strong').textContent = Drupal.t('Image settings');
        const close = sheet.querySelector('.aie-icon-btn');
        close.setAttribute('aria-label', Drupal.t('Close settings'));
        // Inside the form, so the settings in the sheet are still submitted.
        root.append(sheet);

        const summarize = () => {
          const image = root.querySelector('[data-aie-t2i-model]');
          const count = root.querySelector('[data-aie-t2i-count]');
          const parts = [
            image ? image.dataset.aieT2iModel : '',
            checkedLabel(root, 'size', '.aie-text-to-image__size-label'),
            checkedLabel(root, 'quality'),
            checkedLabel(root, 'format'),
            count ? Drupal.formatPlural(parseInt(count.value, 10) || 1, '1 image', '@count images') : '',
          ];
          chips.textContent = '';
          parts.filter((part) => part).forEach((part) => {
            const chip = document.createElement('span');
            chip.className = 'aie-chip';
            chip.textContent = part;
            chips.append(chip);
          });
        };

        summary.querySelector('button').addEventListener('click', () => {
          sheet.append(settings);
          sheet.showModal();
        });
        close.addEventListener('click', () => sheet.close());
        // A click on the backdrop closes the sheet.
        sheet.addEventListener('click', (event) => {
          if (event.target === sheet) {
            sheet.close();
          }
        });
        sheet.addEventListener('close', () => {
          marker.after(settings);
          summarize();
        });
        root.addEventListener('change', summarize);
        summarize();
      });
      // The image settings are replaced when the model changes.
      once('aie-t2i-summary', '[data-aie-t2i-model]', context).forEach((image) => {
        const root = explorerRoot(image);
        if (root) {
          root.dispatchEvent(new Event('change'));
        }
      });
    },
  };
})(Drupal, once);
