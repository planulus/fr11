/**
 * @file
 * The image and audio to video explorer: the shape and length of the video
 * before running, and the facts of each video.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.aieIavPicker = {
    attach(context) {
      once('aie-iav-picker', '[data-aie-iav-out]', context).forEach((out) => {
        const form = out.closest('form');
        // Output reads the preview of the shared input picker, which shows
        // the picked file from an upload, a recent run or the media library,
        // so the two always agree. Its image is the original file.
        const lines = [
          {
            fieldset: form.querySelector('[data-aie-iav-input="image"]'),
            value: out.querySelector('[data-aie-iav-shape]'),
            read: (preview) => {
              const image = preview.querySelector('img');
              return image && !image.hidden && image.getAttribute('src') && image.complete && image.naturalWidth ? Drupal.aieFormatShape(image.naturalWidth, image.naturalHeight) : '';
            },
          },
          {
            fieldset: form.querySelector('[data-aie-iav-input="audio"]'),
            value: out.querySelector('[data-aie-iav-length]'),
            read: (preview) => {
              const audio = preview.querySelector('audio');
              return audio && !audio.hidden && audio.getAttribute('src') && audio.readyState > 0 ? Drupal.aieFormatLength(audio.duration) : '';
            },
          },
        ];
        lines.forEach(({ fieldset, value, read }) => {
          if (!fieldset || !value) {
            return;
          }
          const fallback = value.textContent;
          const update = () => {
            const preview = fieldset.querySelector('.aie-file__preview');
            value.textContent = (preview && !preview.hidden && read(preview)) || fallback;
          };
          // Media and image events do not bubble, so they are caught on the
          // way down. The picker shows, swaps and hides its preview by
          // attributes, also for a media library pick, which has no change
          // event.
          ['load', 'error', 'loadedmetadata', 'emptied'].forEach((type) => fieldset.addEventListener(type, update, true));
          new MutationObserver(update).observe(fieldset, { subtree: true, attributes: true, attributeFilter: ['hidden', 'src'] });
          update();
        });
      });
    },
  };
})(Drupal, once);
