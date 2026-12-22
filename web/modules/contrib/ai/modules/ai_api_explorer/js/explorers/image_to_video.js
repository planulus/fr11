/**
 * @file
 * The image to video explorer: see the shape of the video before running,
 * and the facts of each video.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieI2vPicker = {
    attach(context) {
      once('aie-i2v-picker', '[data-aie-i2v-out]', context).forEach((out) => {
        const fieldset = out.closest('form').querySelector('[data-aie-i2v-input="image"]');
        const value = out.querySelector('[data-aie-i2v-shape]');
        if (!fieldset || !value) {
          return;
        }
        const fallback = value.textContent;
        // Output reads the preview of the shared input picker, which shows
        // the picked image from an upload, a recent run or the media library,
        // so the two always agree. Its image is the original file.
        const update = () => {
          const preview = fieldset.querySelector('.aie-file__preview');
          const image = preview && !preview.hidden ? preview.querySelector('img') : null;
          value.textContent = image && !image.hidden && image.getAttribute('src') && image.complete && image.naturalWidth ? Drupal.aieFormatShape(image.naturalWidth, image.naturalHeight) : fallback;
        };
        // Image events do not bubble, so they are caught on the way down.
        // The picker shows, swaps and hides its preview by attributes, also
        // for a media library pick, which has no change event.
        ['load', 'error'].forEach((type) => fieldset.addEventListener(type, update, true));
        new MutationObserver(update).observe(fieldset, { subtree: true, attributes: true, attributeFilter: ['hidden', 'src'] });
        update();
      });
    },
  };
})(Drupal, once);
