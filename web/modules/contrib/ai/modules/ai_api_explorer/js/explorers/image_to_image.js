/**
 * @file
 * The image to image explorer: task settings, mask editor and compare view.
 */

((Drupal, once) => {
  'use strict';

  // The provider settings each task sets, as in the plugin.
  const taskSettings = {
    edit: ['input_fidelity'],
    nobg: ['background', 'output_format'],
    fill: [],
    upscale: ['scale', 'creativity'],
  };

  // The tint of painted areas; the overlay shows it at half opacity.
  const paintColor = '#0550e6';

  /**
   * Returns the picked task.
   *
   * @param {HTMLElement} root
   *   The explorer.
   *
   * @return {string}
   *   The task.
   */
  const currentTask = (root) => {
    const checked = root.querySelector('input[name="task"]:checked');
    return checked ? checked.value : 'edit';
  };

  /**
   * Returns the URL of the picked source image, when the browser has it.
   *
   * @param {HTMLElement} root
   *   The explorer.
   *
   * @return {string|null}
   *   The URL, or null for a media item or nothing picked.
   */
  const sourceUrl = (root) => {
    const field = root.querySelector('[data-aie-i2i-source]');
    const checked = field ? field.querySelector('.aie-file__choices input:checked') : null;
    if (!checked) {
      return null;
    }
    if (checked.value.startsWith('recent:')) {
      const wrapper = checked.closest('[data-aie-file-preview]');
      const data = wrapper ? JSON.parse(wrapper.dataset.aieFilePreview || '{}') : {};
      return data.url || null;
    }
    if (checked.value === 'upload') {
      const part = field.querySelector('[data-aie-file-part="upload"]');
      const link = part ? part.querySelector('a[href]') : null;
      if (link) {
        return link.href;
      }
      const input = part ? part.querySelector('input[type="file"]') : null;
      if (input && input.files && input.files[0]) {
        // Picked but not uploaded yet: show the file from the browser.
        if (input.aieObjectFile !== input.files[0]) {
          input.aieObjectFile = input.files[0];
          input.aieObjectUrl = URL.createObjectURL(input.files[0]);
        }
        return input.aieObjectUrl;
      }
    }
    return null;
  };

  /**
   * Loads an image.
   *
   * @param {string} url
   *   The URL.
   *
   * @return {Promise<HTMLImageElement>}
   *   Resolves with the loaded image.
   */
  const loadImage = (url) =>
    new Promise((resolve, reject) => {
      const image = new Image();
      image.onload = () => resolve(image);
      image.onerror = reject;
      image.src = url;
    });

  /**
   * Counts the painted areas and how much of the image they cover.
   *
   * @param {HTMLCanvasElement} paint
   *   The paint layer.
   *
   * @return {{areas: number, percent: number}}
   *   The number of separate areas and the covered share, in percent.
   */
  const measure = (paint) => {
    const scale = Math.min(1, 96 / Math.max(paint.width, paint.height));
    const width = Math.max(1, Math.round(paint.width * scale));
    const height = Math.max(1, Math.round(paint.height * scale));
    const small = document.createElement('canvas');
    small.width = width;
    small.height = height;
    const context = small.getContext('2d');
    context.drawImage(paint, 0, 0, width, height);
    const { data } = context.getImageData(0, 0, width, height);
    const on = new Uint8Array(width * height);
    let count = 0;
    for (let i = 0; i < on.length; i++) {
      on[i] = data[i * 4 + 3] > 32 ? 1 : 0;
      count += on[i];
    }
    let areas = 0;
    const stack = [];
    for (let start = 0; start < on.length; start++) {
      if (on[start] !== 1) {
        continue;
      }
      areas++;
      on[start] = 2;
      stack.push(start);
      while (stack.length) {
        const index = stack.pop();
        const x = index % width;
        const neighbours = [x > 0 ? index - 1 : -1, x < width - 1 ? index + 1 : -1, index - width, index + width];
        neighbours.forEach((next) => {
          if (next >= 0 && next < on.length && on[next] === 1) {
            on[next] = 2;
            stack.push(next);
          }
        });
      }
    }
    return { areas, percent: (count / on.length) * 100 };
  };

  /**
   * Builds the mask editor dialog.
   *
   * @return {HTMLDialogElement}
   *   The dialog.
   */
  const buildEditor = () => {
    const dialog = document.createElement('dialog');
    dialog.className = 'aie-image-to-image__editor';
    dialog.setAttribute('aria-labelledby', 'aie-i2i-editor-title');
    dialog.innerHTML = `
      <div class="aie-image-to-image__editor-top">
        <div class="aie-image-to-image__editor-head">
          <h2 class="aie-image-to-image__editor-title" id="aie-i2i-editor-title"></h2>
          <p class="aie-image-to-image__editor-sub"></p>
        </div>
        <span class="aie-grow"></span>
        <button type="button" class="aie-btn aie-image-to-image__editor-cancel" data-editor-cancel></button>
        <button type="button" class="aie-btn aie-btn--primary" data-editor-done></button>
      </div>
      <div class="aie-image-to-image__editor-stage" data-editor-stage>
        <div class="aie-image-to-image__editor-canvas" data-editor-canvas>
          <img alt="" data-editor-image>
          <canvas data-editor-paint></canvas>
          <span class="aie-image-to-image__editor-brush" data-editor-brush hidden></span>
        </div>
      </div>
      <div class="aie-image-to-image__editor-tools">
        <div class="aie-image-to-image__editor-seg" role="group" data-editor-tools>
          <button type="button" aria-pressed="true" data-editor-tool="brush"></button>
          <button type="button" aria-pressed="false" data-editor-tool="eraser"></button>
        </div>
        <label class="aie-image-to-image__editor-size"><span data-editor-size-label></span><input type="range" min="8" max="400" step="4" value="120" data-editor-size><output data-editor-size-value></output></label>
        <button type="button" class="aie-image-to-image__editor-btn" data-editor-undo></button>
        <button type="button" class="aie-image-to-image__editor-btn" data-editor-invert></button>
        <button type="button" class="aie-image-to-image__editor-btn" data-editor-clear></button>
      </div>`;
    const text = (selector, value) => {
      dialog.querySelector(selector).textContent = value;
    };
    text('.aie-image-to-image__editor-title', Drupal.t('Paint the area to fill'));
    text('.aie-image-to-image__editor-sub', Drupal.t('Everything you paint can change. The rest stays as it is.'));
    text('[data-editor-cancel]', Drupal.t('Cancel'));
    text('[data-editor-done]', Drupal.t('Done'));
    text('[data-editor-tool="brush"]', Drupal.t('Brush'));
    text('[data-editor-tool="eraser"]', Drupal.t('Eraser'));
    text('[data-editor-size-label]', Drupal.t('Size'));
    text('[data-editor-undo]', Drupal.t('Undo'));
    text('[data-editor-invert]', Drupal.t('Invert'));
    text('[data-editor-clear]', Drupal.t('Clear'));
    dialog.querySelector('[data-editor-tools]').setAttribute('aria-label', Drupal.t('Tool'));
    dialog.querySelector('[data-editor-image]').alt = Drupal.t('The source image');
    dialog.querySelector('[data-editor-paint]').setAttribute('role', 'img');
    dialog.querySelector('[data-editor-paint]').setAttribute('aria-label', Drupal.t('The painted mask. Paint with a mouse, pen or finger, or upload a mask instead.'));
    return dialog;
  };

  /**
   * Sets up the mask card, its editor and the painted mask field.
   *
   * @param {HTMLElement} root
   *   The explorer.
   * @param {HTMLElement} card
   *   The mask card.
   */
  const setUpMask = (root, card) => {
    const field = root.querySelector('[data-aie-i2i-mask-data]');
    const paintButton = card.querySelector('[data-aie-i2i-paint]');
    const preview = card.querySelector('[data-aie-i2i-mask-preview]');
    const title = card.querySelector('[data-aie-i2i-mask-title]');
    const summary = card.querySelector('[data-aie-i2i-mask-text]');
    if (!field || !paintButton) {
      return;
    }
    paintButton.hidden = false;

    const dialog = buildEditor();
    root.appendChild(dialog);
    const stage = dialog.querySelector('[data-editor-stage]');
    const holder = dialog.querySelector('[data-editor-canvas]');
    const image = dialog.querySelector('[data-editor-image]');
    const paint = dialog.querySelector('[data-editor-paint]');
    const brush = dialog.querySelector('[data-editor-brush]');
    const size = dialog.querySelector('[data-editor-size]');
    const sizeValue = dialog.querySelector('[data-editor-size-value]');
    const context = paint.getContext('2d');

    // Painting is kept as a list of steps, so undo replays all but the last.
    let steps = [];
    let saved = [];
    let tool = 'brush';
    let maskSource = field.value ? sourceUrl(root) : null;
    let base = null;
    let stroke = null;

    /**
     * Draws a stroke, or only its part from one point on.
     */
    const drawStroke = (step, from = 0) => {
      context.globalCompositeOperation = step.tool === 'eraser' ? 'destination-out' : 'source-over';
      context.strokeStyle = paintColor;
      context.fillStyle = paintColor;
      context.lineWidth = step.size;
      context.lineCap = 'round';
      context.lineJoin = 'round';
      if (from === 0) {
        context.beginPath();
        context.arc(step.points[0][0], step.points[0][1], step.size / 2, 0, Math.PI * 2);
        context.fill();
      }
      if (step.points.length > Math.max(1, from)) {
        const start = Math.max(0, from - 1);
        context.beginPath();
        context.moveTo(step.points[start][0], step.points[start][1]);
        step.points.slice(start + 1).forEach(([x, y]) => context.lineTo(x, y));
        context.stroke();
      }
      context.globalCompositeOperation = 'source-over';
    };

    const replay = () => {
      context.globalCompositeOperation = 'source-over';
      context.clearRect(0, 0, paint.width, paint.height);
      steps.forEach((step) => {
        if (step.type === 'load') {
          context.globalCompositeOperation = 'source-over';
          context.drawImage(step.layer, 0, 0);
        }
        else if (step.type === 'clear') {
          context.clearRect(0, 0, paint.width, paint.height);
        }
        else if (step.type === 'invert') {
          context.globalCompositeOperation = 'xor';
          context.fillStyle = paintColor;
          context.fillRect(0, 0, paint.width, paint.height);
        }
        else {
          drawStroke(step);
        }
      });
      context.globalCompositeOperation = 'source-over';
    };

    /**
     * Turns a mask PNG into a paint layer: its transparent pixels are painted.
     */
    const layerFromMask = (mask) => {
      const layer = document.createElement('canvas');
      layer.width = paint.width;
      layer.height = paint.height;
      const layerContext = layer.getContext('2d');
      layerContext.fillStyle = paintColor;
      layerContext.fillRect(0, 0, layer.width, layer.height);
      layerContext.globalCompositeOperation = 'destination-out';
      layerContext.drawImage(mask, 0, 0);
      return layer;
    };

    const fit = () => {
      const style = getComputedStyle(stage);
      const width = stage.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
      const height = stage.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
      if (!paint.width || width <= 0 || height <= 0) {
        return;
      }
      const scale = Math.min(width / paint.width, height / paint.height);
      holder.style.width = `${Math.floor(paint.width * scale)}px`;
      holder.style.height = `${Math.floor(paint.height * scale)}px`;
    };

    const showSize = () => {
      sizeValue.textContent = Drupal.t('@size px', { '@size': size.value });
    };

    const updateCard = () => {
      if (!field.value || !paint.width) {
        title.textContent = Drupal.t('Nothing painted yet');
        summary.textContent = Drupal.t('Paint over the part you want to change.');
        paintButton.querySelector('[data-aie-i2i-paint-label]').textContent = Drupal.t('Paint mask');
        preview.hidden = true;
        return;
      }
      const { areas, percent } = measure(paint);
      title.textContent = Drupal.formatPlural(areas, '1 painted area', '@count painted areas');
      summary.textContent = percent < 1
        ? Drupal.t('Less than 1% of the image')
        : Drupal.t('About @percent% of the image', { '@percent': Math.round(percent) });
      paintButton.querySelector('[data-aie-i2i-paint-label]').textContent = Drupal.t('Edit mask');
      preview.innerHTML = '';
      const thumbnail = document.createElement('canvas');
      const scale = Math.min(1, 128 / Math.max(paint.width, paint.height));
      thumbnail.width = Math.max(1, Math.round(paint.width * scale));
      thumbnail.height = Math.max(1, Math.round(paint.height * scale));
      const thumb = thumbnail.getContext('2d');
      if (base) {
        thumb.drawImage(base, 0, 0, thumbnail.width, thumbnail.height);
      }
      thumb.globalAlpha = 0.55;
      thumb.drawImage(paint, 0, 0, thumbnail.width, thumbnail.height);
      thumbnail.setAttribute('role', 'img');
      thumbnail.setAttribute('aria-label', Drupal.t('Mask preview'));
      preview.appendChild(thumbnail);
      preview.style.aspectRatio = `${paint.width} / ${paint.height}`;
      preview.hidden = false;
    };

    /**
     * Writes the mask: opaque black, with the painted areas transparent.
     */
    const exportMask = () => {
      const { percent } = measure(paint);
      if (percent === 0) {
        field.value = '';
        return;
      }
      const out = document.createElement('canvas');
      out.width = paint.width;
      out.height = paint.height;
      const outContext = out.getContext('2d');
      outContext.fillStyle = '#000';
      outContext.fillRect(0, 0, out.width, out.height);
      outContext.globalCompositeOperation = 'destination-out';
      outContext.drawImage(paint, 0, 0);
      field.value = out.toDataURL('image/png');
    };

    /**
     * Loads the source image, and the stored mask when it fits.
     *
     * @return {Promise<boolean>}
     *   Resolves with whether the source could be loaded.
     */
    const prepare = async () => {
      const url = sourceUrl(root);
      if (!url) {
        return false;
      }
      if (base && base.aieUrl === url) {
        return true;
      }
      try {
        base = await loadImage(url);
      }
      catch (error) {
        return false;
      }
      base.aieUrl = url;
      image.src = url;
      paint.width = base.naturalWidth;
      paint.height = base.naturalHeight;
      steps = [];
      if (field.value && maskSource === url) {
        try {
          const mask = await loadImage(field.value);
          if (mask.naturalWidth === paint.width && mask.naturalHeight === paint.height) {
            steps = [{ type: 'load', layer: layerFromMask(mask) }];
          }
        }
        catch (error) {
          steps = [];
        }
      }
      replay();
      return true;
    };

    const point = (event) => {
      const rect = paint.getBoundingClientRect();
      return [
        ((event.clientX - rect.left) * paint.width) / rect.width,
        ((event.clientY - rect.top) * paint.height) / rect.height,
      ];
    };

    const moveBrush = (event) => {
      const rect = paint.getBoundingClientRect();
      const diameter = (Number(size.value) * rect.width) / paint.width;
      brush.style.width = `${diameter}px`;
      brush.style.height = `${diameter}px`;
      brush.style.left = `${event.clientX - rect.left}px`;
      brush.style.top = `${event.clientY - rect.top}px`;
      brush.hidden = false;
    };

    paint.addEventListener('pointerdown', (event) => {
      event.preventDefault();
      paint.setPointerCapture(event.pointerId);
      stroke = { type: 'stroke', tool, size: Number(size.value), points: [point(event)] };
      steps.push(stroke);
      drawStroke(stroke);
    });
    paint.addEventListener('pointermove', (event) => {
      moveBrush(event);
      if (!stroke) {
        return;
      }
      stroke.points.push(point(event));
      drawStroke(stroke, stroke.points.length - 1);
    });
    const endStroke = () => {
      stroke = null;
    };
    paint.addEventListener('pointerup', endStroke);
    paint.addEventListener('pointercancel', endStroke);
    paint.addEventListener('pointerleave', () => {
      brush.hidden = true;
    });

    dialog.querySelectorAll('[data-editor-tool]').forEach((button) => {
      button.addEventListener('click', () => {
        tool = button.dataset.editorTool;
        dialog.querySelectorAll('[data-editor-tool]').forEach((other) => {
          other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
        });
      });
    });
    size.addEventListener('input', showSize);
    dialog.querySelector('[data-editor-undo]').addEventListener('click', () => {
      steps.pop();
      replay();
    });
    dialog.querySelector('[data-editor-invert]').addEventListener('click', () => {
      steps.push({ type: 'invert' });
      replay();
    });
    dialog.querySelector('[data-editor-clear]').addEventListener('click', () => {
      steps.push({ type: 'clear' });
      replay();
    });
    dialog.querySelector('[data-editor-cancel]').addEventListener('click', () => {
      dialog.close();
    });
    // Closing without Done, also with Escape, keeps the mask as it was.
    dialog.addEventListener('close', () => {
      if (dialog.returnValue !== 'done') {
        steps = saved;
        replay();
      }
      dialog.returnValue = '';
    });
    dialog.querySelector('[data-editor-done]').addEventListener('click', () => {
      exportMask();
      maskSource = base ? base.aieUrl : null;
      // A painted mask replaces an uploaded one.
      const none = root.querySelector('[data-aie-i2i-mask-file] .aie-file__choices input[value="none"]');
      if (field.value && none && !none.checked) {
        none.checked = true;
        none.dispatchEvent(new Event('change', { bubbles: true }));
      }
      updateCard();
      dialog.close('done');
    });
    window.addEventListener('resize', () => {
      if (dialog.open) {
        fit();
      }
    });

    paintButton.addEventListener('click', async () => {
      if (!(await prepare())) {
        Drupal.aieToast(Drupal.t('Pick a recent image or upload one first. To use a media item, upload a mask.'));
        return;
      }
      saved = steps.slice();
      showSize();
      dialog.showModal();
      fit();
    });

    // An uploaded mask replaces a painted one.
    const maskFile = root.querySelector('[data-aie-i2i-mask-file]');
    if (maskFile) {
      maskFile.addEventListener('change', (event) => {
        if (event.target.type === 'file' && field.value) {
          field.value = '';
          steps = [];
          replay();
          updateCard();
        }
      });
    }

    // A mask only fits the image it was painted on.
    root.querySelector('[data-aie-i2i-source]').addEventListener('change', () => {
      setTimeout(() => {
        const url = sourceUrl(root);
        if (field.value && url !== maskSource) {
          field.value = '';
          steps = [];
          updateCard();
          Drupal.aieToast(Drupal.t('The image changed, so the painted mask was cleared.'));
        }
      }, 0);
    });

    if (field.value) {
      prepare().then((ready) => {
        if (!ready || !steps.length) {
          field.value = '';
        }
        updateCard();
      });
    }
  };

  /**
   * Shows the settings the model has and the dimensions after upscaling.
   *
   * @param {HTMLElement} root
   *   The explorer.
   */
  const syncSettings = (root) => {
    const task = currentTask(root);
    const caps = root.querySelector('[data-aie-i2i-caps]');
    const info = caps ? JSON.parse(caps.dataset.aieI2iCaps || '{}') : null;
    const supported = info ? info.settings || [] : null;
    if (caps) {
      let warning = caps.parentNode.querySelector('[data-aie-i2i-task-warning]');
      if (!warning) {
        warning = document.createElement('p');
        warning.className = 'aie-image-to-image__caps aie-image-to-image__caps--warning';
        warning.dataset.aieI2iTaskWarning = '';
        caps.after(warning);
      }
      const messages = {
        nobg: Drupal.t('This model does not list background removal. It may still try.'),
        fill: Drupal.t('This model does not list inpainting. It may still try.'),
        upscale: Drupal.t('This model does not list upscaling. It may still try.'),
      };
      const missing = info.tasks && info.tasks[task] === false;
      warning.textContent = missing ? messages[task] : '';
      warning.hidden = !missing;
    }
    root.querySelectorAll('[data-aie-i2i-setting]').forEach((wrapper) => {
      wrapper.hidden = supported !== null && !supported.includes(wrapper.dataset.aieI2iSetting);
    });
    // The task sets these, so the same field in the model configuration
    // would only compete with it.
    root.querySelectorAll('[name^="provider[config]["]').forEach((input) => {
      const key = input.name.slice('provider[config]['.length, -1);
      const item = input.closest('.js-form-item, .form-item');
      if (item) {
        item.hidden = taskSettings[task].includes(key) && (supported === null || supported.includes(key));
      }
    });
    root.querySelectorAll('[name^="provider[config]["]').forEach((input) => {
      const config = input.closest('details');
      if (config) {
        config.hidden = ![...config.querySelectorAll('.js-form-item, .form-item')].some((item) => !item.hidden);
      }
    });
    // An optional prompt is left out for a model that takes none.
    root.querySelectorAll('[data-aie-i2i-optional-prompt]').forEach((item) => {
      item.hidden = Boolean(info) && info.prompt === 'none';
    });

    const background = root.querySelector('input[name="background"]:checked');
    const jpeg = root.querySelector('input[name="format"][value="jpeg"]');
    if (background && jpeg) {
      const transparent = background.value === 'transparent';
      jpeg.disabled = transparent;
      if (transparent && jpeg.checked) {
        const png = root.querySelector('input[name="format"][value="png"]');
        if (png) {
          png.checked = true;
        }
      }
    }

    const dims = root.querySelector('[data-aie-i2i-dims]');
    const scale = root.querySelector('input[name="scale"]:checked');
    const url = sourceUrl(root);
    if (!dims || !scale || !url) {
      if (dims) {
        dims.hidden = true;
      }
      return;
    }
    loadImage(url).then((image) => {
      const factor = Number(scale.value);
      const width = image.naturalWidth * factor;
      const height = image.naturalHeight * factor;
      dims.textContent = Drupal.t('@before → @after', {
        '@before': `${image.naturalWidth} × ${image.naturalHeight}`,
        '@after': `${width} × ${height}`,
      });
      dims.hidden = false;
    }, () => {
      dims.hidden = true;
    });
  };

  Drupal.behaviors.aieImageToImage = {
    attach(context) {
      once('aie-i2i', '[data-aie-explorer="image_to_image_generator"]', context).forEach((root) => {
        root.addEventListener('change', (event) => {
          if (event.target.matches('input[name="task"], input[name="background"], input[name="scale"], [data-aie-i2i-source] input')) {
            setTimeout(() => syncSettings(root), 0);
          }
        });
        // Retry presses the first run button of an explorer. Here every task
        // has its own, so the one of the picked task is pressed instead and
        // the running card says what runs.
        root.addEventListener(
          'click',
          (event) => {
            const retry = event.target.closest('[data-aie-rerun]');
            const run = retry ? root.querySelector(`[data-aie-i2i-run="${currentTask(root)}"]`) : null;
            if (run) {
              event.stopPropagation();
              run.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
            }
          },
          true,
        );
        const card = root.querySelector('[data-aie-i2i-mask]');
        if (card) {
          setUpMask(root, card);
        }
        syncSettings(root);
      });
      // The model summary is replaced when another model is picked.
      once('aie-i2i-caps', '[data-aie-i2i-caps]', context).forEach((caps) => {
        const root = caps.closest('[data-aie-explorer="image_to_image_generator"]');
        if (root) {
          syncSettings(root);
        }
      });
      // An upload replaces part of the picker.
      once('aie-i2i-upload', '[data-aie-i2i-source] [data-aie-file-part="upload"] a[href]', context).forEach((link) => {
        const root = link.closest('[data-aie-explorer="image_to_image_generator"]');
        if (root) {
          syncSettings(root);
        }
      });
    },
  };

  Drupal.behaviors.aieImageToImageView = {
    attach(context) {
      // New results come without the setup panel, so its hint is updated.
      once('aie-i2i-results', '[data-aie-explorer="image_to_image_generator"] .aie-results', context).forEach((results) => {
        const run = results.querySelector('[data-aie-runs] > .aie-run');
        const newest = run ? run.querySelector('[data-aie-i2i-duration]') : null;
        const hint = results.closest('.aie').querySelector('[data-aie-i2i-last]');
        if (newest && hint && newest.dataset.aieI2iDuration) {
          hint.textContent = Drupal.t('The last run took @duration.', { '@duration': newest.dataset.aieI2iDuration });
          hint.hidden = false;
        }
      });
    },
  };

  // The compare view switch of the results head sets the view of each
  // result, new results included.
  Drupal.behaviors.aieImageToImageCompareView = {
    attach(context) {
      once('aie-i2i-compare-view', '[data-aie-view-switch="i2i-compare"]', context).forEach((group) => {
        group.addEventListener('aie:view', (event) => {
          const results = group.closest('.aie-results');
          if (!results || event.detail.name !== 'i2i-compare') {
            return;
          }
          results.querySelectorAll(`[data-aie-compare-mode="${event.detail.value}"]`).forEach((mode) => {
            if (mode.getAttribute('aria-pressed') !== 'true') {
              mode.click();
            }
          });
        });
        Drupal.aieSetView(group, group.dataset.aieViewValue || group.dataset.aieViewDefault);
      });
    },
  };
})(Drupal, once);
