/**
 * @file
 * The explorer input picker: preview of the picked file.
 */

((Drupal, once) => {
  'use strict';

  /**
   * Formats a size in bytes, such as "1.2 MB".
   */
  const formatSize = (bytes) => {
    if (!bytes && bytes !== 0) {
      return '';
    }
    const units = ['B', 'KB', 'MB', 'GB'];
    let size = bytes;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
      size /= 1024;
      unit += 1;
    }
    return `${unit ? size.toFixed(size < 10 ? 1 : 0) : size} ${units[unit]}`;
  };

  /**
   * Returns the type of a file to show, such as "PNG".
   */
  const formatType = (data) => {
    const extension = (data.name || '').includes('.') ? data.name.split('.').pop() : '';
    const subtype = (data.mime || '').split('/')[1] || '';
    return (extension || subtype).toUpperCase();
  };

  Drupal.behaviors.aieFile = {
    attach(context) {
      once('aie-file', '[data-aie-file]', context).forEach((element) => {
        const preview = document.createElement('div');
        preview.className = 'aie-file__preview';
        preview.setAttribute('aria-live', 'polite');
        preview.hidden = true;
        preview.innerHTML = '<img class="aie-file__thumb" alt=""><video class="aie-file__thumb" muted preload="metadata"></video><span class="aie-file__preview-body"><span class="aie-file__preview-name"></span><span class="aie-file__preview-meta"></span><span class="aie-file__preview-from"></span><audio controls preload="metadata"></audio></span><button type="button" class="aie-file__preview-remove" hidden></button>';
        (element.querySelector('.fieldset__wrapper') || element).prepend(preview);
        const image = preview.querySelector('img');
        const video = preview.querySelector('video');
        const audio = preview.querySelector('audio');
        const remove = preview.querySelector('.aie-file__preview-remove');
        remove.textContent = Drupal.t('Remove');
        // A file chosen for upload, until the server has it.
        let local = null;
        let shown = '';

        const own = (selector) => Array.from(element.querySelectorAll(selector)).filter((item) => item.closest('[data-aie-file]') === element);

        // The Remove button of the managed file element. Its upload is
        // replaced after each AJAX request, so it is looked up each time.
        const coreRemove = () => own('[data-aie-file-part="upload"] input[data-drupal-selector$="-remove-button"]')[0];

        // The card names the uploaded file, so its Remove sits on the card.
        // The core button stays the real one: the card's button presses it,
        // and without this script it shows on its own.
        remove.addEventListener('click', () => {
          const button = coreRemove();
          if (button) {
            element.aieFileRefocus = true;
            // Drupal binds the AJAX of a submit button to mousedown.
            button.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
          }
        });

        // Returns what to preview for the chosen source.
        const current = () => {
          const checked = own('.aie-file__choices input:checked')[0];
          const choice = checked ? checked.value : '';
          if (choice.startsWith('recent:')) {
            const wrapper = checked.closest('[data-aie-file-preview]');
            return wrapper ? JSON.parse(wrapper.dataset.aieFilePreview || '{}') : null;
          }
          const part = own(`[data-aie-file-part="${choice}"]`)[0];
          if (part && part.dataset.aieFilePreview) {
            return JSON.parse(part.dataset.aieFilePreview);
          }
          const input = part ? part.querySelector('input[type="file"]') : null;
          return choice === 'upload' && local && input && input.files.length ? local : null;
        };

        const show = () => {
          const checked = own('.aie-file__choices input:checked')[0];
          // Only the part of the chosen source shows.
          const choice = checked ? checked.value : '';
          own('[data-aie-file-part]').forEach((part) => {
            part.hidden = part.dataset.aieFilePart !== choice;
          });
          const data = current();
          // Only a file the server has can be removed from the card.
          const upload = own('[data-aie-file-part="upload"]')[0];
          const button = choice === 'upload' && upload && upload.dataset.aieFilePreview ? coreRemove() : null;
          if (button) {
            button.classList.add('aie-file__core-remove');
          }
          remove.hidden = !button;
          if (button && data) {
            remove.setAttribute('aria-label', Drupal.t('Remove @name', { '@name': data.name || '' }));
          }
          if (!data || !data.url) {
            preview.hidden = true;
            shown = '';
            audio.pause();
            return;
          }
          if (shown === data.url) {
            preview.hidden = false;
            return;
          }
          shown = data.url;
          const kind = (data.mime || '').split('/')[0];
          const meta = preview.querySelector('.aie-file__preview-meta');
          const parts = [formatType(data), '', formatSize(data.size)];
          const render = () => {
            meta.textContent = parts.filter(Boolean).join(' · ');
          };
          if (data.width && data.height) {
            parts[1] = `${data.width} × ${data.height}`;
          }
          render();
          image.hidden = kind !== 'image';
          video.hidden = kind !== 'video';
          audio.hidden = kind !== 'audio';
          image.onload = null;
          video.onloadedmetadata = null;
          audio.onloadedmetadata = null;
          image.removeAttribute('src');
          video.removeAttribute('src');
          audio.removeAttribute('src');
          if (kind === 'image') {
            image.onload = () => {
              if (!parts[1] && image.naturalWidth) {
                parts[1] = `${image.naturalWidth} × ${image.naturalHeight}`;
                render();
              }
            };
            image.src = data.url;
          }
          else if (kind === 'video' || kind === 'audio') {
            const player = kind === 'video' ? video : audio;
            player.onloadedmetadata = () => {
              if (Number.isFinite(player.duration)) {
                parts[1] = Drupal.aieFormatLength(player.duration);
                render();
              }
            };
            player.src = data.url;
          }
          preview.querySelector('.aie-file__preview-name').textContent = data.name || '';
          preview.querySelector('.aie-file__preview-from').textContent = data.meta ? Drupal.t('From @source', { '@source': data.meta }) : '';
          preview.hidden = false;
        };
        element.aieFileShow = show;

        element.addEventListener('change', (event) => {
          // Choosing a file to upload also picks the upload.
          if (event.target.type === 'file') {
            const file = event.target.files[0];
            if (local) {
              URL.revokeObjectURL(local.url);
            }
            local = file ? { url: URL.createObjectURL(file), name: file.name, mime: file.type, size: file.size } : null;
            const upload = own('.aie-file__choices input[value="upload"]')[0];
            if (upload && !upload.checked) {
              upload.checked = true;
              upload.dispatchEvent(new Event('change', { bubbles: true }));
            }
          }
          show();
        });
        // The media library sets the preview of the picked item.
        own('[data-aie-file-part="media"]').forEach((part) => {
          new MutationObserver(show).observe(part, { attributes: true, attributeFilter: ['data-aie-file-preview'] });
        });
        // A media library pick can be cleared, as an upload can be removed.
        own('[data-aie-file-media]').forEach((part) => {
          const clear = document.createElement('button');
          clear.type = 'button';
          clear.className = 'aie-file__clear';
          clear.textContent = Drupal.t('Clear');
          const toggle = () => {
            clear.hidden = !part.dataset.aieFilePreview;
          };
          clear.addEventListener('click', () => {
            const value = own(`[data-aie-file-media-value="${part.dataset.aieFileMedia}"]`)[0];
            if (value) {
              value.value = '';
            }
            part.removeAttribute('data-aie-file-preview');
          });
          part.append(clear);
          new MutationObserver(toggle).observe(part, { attributes: true, attributeFilter: ['data-aie-file-preview'] });
          toggle();
        });
        show();
      });

      // An upload that finished, or was removed, replaces its part.
      const owner = context instanceof Element ? context.closest('[data-aie-file]') : null;
      if (owner && owner.aieFileShow) {
        owner.aieFileShow();
        // After a Remove from the card, focus goes to the new file field
        // rather than to the top of the page.
        if (owner.aieFileRefocus) {
          owner.aieFileRefocus = false;
          const input = owner.querySelector('[data-aie-file-part="upload"] input[type="file"]');
          if (input) {
            input.focus();
          }
        }
      }
    },
  };

  // The upload field as one "Choose a file" button. The native input stays
  // the real field, hidden but focusable, so its "No file chosen" text does
  // not share the button's hover and border.
  Drupal.behaviors.aieFileUpload = {
    attach(context) {
      once('aie-file-upload', '.aie-file input[type="file"]', context).forEach((input) => {
        if (!input.id) {
          return;
        }
        input.classList.add('aie-file__input');
        const label = document.createElement('label');
        label.className = 'aie-file__choose';
        label.htmlFor = input.id;
        label.innerHTML = `${Drupal.aieIcon('upload', 16)}<span></span>`;
        label.querySelector('span').textContent = Drupal.t('Choose a file');
        input.after(label);
      });
    },
  };

  // Each recent file can be taken out of the recent files.
  Drupal.behaviors.aieFileForget = {
    attach(context) {
      once('aie-file-forget', '.aie-file__recent[data-aie-file-forget]', context).forEach((item) => {
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'aie-file__forget';
        remove.setAttribute('aria-label', Drupal.t('Remove from recent files'));
        remove.title = Drupal.t('Remove from recent files');
        remove.innerHTML = Drupal.aieIcon('close', 12);
        remove.addEventListener('click', (event) => {
          event.preventDefault();
          event.stopPropagation();
          if (!window.confirm(Drupal.t('Remove this file? Runs that used it will no longer show it.'))) {
            return;
          }
          const body = new FormData();
          body.append('token', item.dataset.aieFileToken || '');
          fetch(item.dataset.aieFileForget, { method: 'POST', body, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : { removed: false }))
            .then((result) => {
              if (!result.removed) {
                Drupal.aieToast(Drupal.t('The file could not be removed.'));
                return;
              }
              // Other pickers on the page offer the same file.
              document.querySelectorAll('.aie-file__recent[data-aie-file-forget]').forEach((other) => {
                if (other.dataset.aieFileForget !== item.dataset.aieFileForget) {
                  return;
                }
                const radio = other.querySelector('input[type="radio"]');
                const group = other.closest('.aie-file');
                other.remove();
                // A removed pick falls back to the first choice left.
                if (radio && radio.checked && group) {
                  const next = group.querySelector('.aie-file__choices input[type="radio"]');
                  if (next) {
                    next.checked = true;
                    next.dispatchEvent(new Event('change', { bubbles: true }));
                  }
                }
              });
              Drupal.aieToast(Drupal.t('File removed'));
            });
        });
        item.append(remove);
      });
    },
  };
})(Drupal, once);
