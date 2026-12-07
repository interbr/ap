/* Smartphone portrait: the fixed 600px .page becomes the layout viewport,
 * so the phone zooms the page to the screen exactly — .page snaps to the
 * whole width WITH its background, the 540px .textdivs stay centered on
 * it and keep their absolute size. Desktop windows are never switched:
 * there screen.width/height report the MONITOR size, so plain desktop
 * mode keeps its centered fixed page. Landscape phones get the natural
 * device width (reading width, no over-zoom). */
(function () {
  var m = document.querySelector('meta[name="viewport"]');
  if (!m) { return; }
  function upd() {
    var sw = parseInt(screen.width, 10) || 0;
    var sh = parseInt(screen.height, 10) || 0;
    var shortSide = Math.min(sw, sh);
    var portrait = sh >= sw;
    if (portrait && shortSide > 0 && shortSide <= 560) {
      m.setAttribute('content', 'width=600');
    } else {
      m.setAttribute('content', 'width=device-width, initial-scale=1');
    }
  }
  upd();
  window.addEventListener('orientationchange', upd);
  window.addEventListener('resize', upd);
})();
