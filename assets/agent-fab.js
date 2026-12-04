(function () {
  var fab = document.querySelector('.agent-fab');
  if (!fab) return;

  var section = document.querySelector('#rec4237721701 .vb-k3p')
    || document.querySelector('[data-section-name="О компании"]');

  // On pages without the "О компании" section the agent is always visible.
  if (!section) {
    fab.classList.remove('agent-fab--pending');
    fab.classList.add('is-visible');
    return;
  }

  var shown = false;

  function update() {
    var rect = section.getBoundingClientRect();
    var vh = window.innerHeight || document.documentElement.clientHeight;

    // Section covers the viewport, or the visitor has already scrolled past it.
    if ((rect.top <= 4 && rect.bottom >= vh - 4) || rect.bottom <= 0) {
      shown = true;
    }

    if (shown) {
      fab.classList.remove('agent-fab--pending');
      fab.classList.add('is-visible');
    }

    // User has scrolled below the section: show the comic bubble.
    if (shown && rect.bottom <= 0) {
      fab.classList.add('has-bubble');
    } else {
      fab.classList.remove('has-bubble');
    }
  }

  window.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
  update();
})();
