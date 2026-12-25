/* js/logo-plate.js — Light logos need the dark plate. Dark logos sit straight on the paper. */
document.querySelectorAll('.plate img').forEach(img => {
  const plate = img.closest('.plate');
  const judge = () => {
    try {
      const c = document.createElement('canvas');
      c.width = c.height = 32;
      const g = c.getContext('2d', { willReadFrequently: true });
      g.drawImage(img, 0, 0, 32, 32);
      const d = g.getImageData(0, 0, 32, 32).data;
      let light = 0, n = 0;
      for (let i = 0; i < d.length; i += 4) {
        if (d[i + 3] < 128) continue;
        n++;
        light += 0.2126 * d[i] + 0.7152 * d[i + 1] + 0.0722 * d[i + 2];
      }
      const solid = n / 1024 > 0.92;
      plate.classList.toggle('on-paper', solid || (n > 0 && light / n < 130));
    } catch (e) { /* keeps the plate, which suits most logos */ }
  };
  if (img.complete && img.naturalWidth) judge(); else img.addEventListener('load', judge, { once: true });
});
