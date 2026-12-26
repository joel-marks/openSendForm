/*
 * OpenSendForm - confetti (public/embed/confetti.js).
 *
 * One burst of about 1.5 seconds, for forms with "Celebrate with confetti when a
 * message is sent". osf.js loads this file and decides when to call it:
 *   openSendForm.confetti(button)
 * It draws on one canvas above everything, takes no clicks, and removes itself.
 */
(function () {
  'use strict';

  var api = window.openSendForm = window.openSendForm || {};
  var MS = 1500;
  var PIECES = 110;
  var FESTIVE = ['#ffc83d', '#ff5d8f', '#3ec9a7', '#7c5cff', '#ff8a3d'];

  function pick(from, to) { return from + Math.random() * (to - from); }

  api.confetti = function (button) {
    var canvas = document.createElement('canvas');
    var pen = canvas.getContext('2d');
    if (!pen) { return; }

    var width = document.documentElement.clientWidth, height = window.innerHeight;
    var scale = Math.min(window.devicePixelRatio || 1, 2);
    var from = button.getBoundingClientRect();
    var x = Math.max(0, Math.min(width, from.left + from.width / 2));
    var y = Math.max(0, Math.min(height, from.top + from.height / 2));
    // The page's own accent, twice, so that it stands out among the others.
    var accent = getComputedStyle(button).getPropertyValue('--osf-accent').trim() || '#2563eb';
    var colours = FESTIVE.concat(accent, accent);
    // Smaller screens get a smaller burst.
    var power = Math.max(0.6, Math.min(1, width / 800));

    canvas.className = 'osf-confetti';
    canvas.setAttribute('aria-hidden', 'true');
    canvas.width = width * scale;
    canvas.height = height * scale;
    canvas.style.cssText = 'position:fixed;inset:0;margin:0;padding:0;border:0;background:none;max-width:none;'
      + 'max-height:none;pointer-events:none;z-index:2147483647;width:' + width + 'px;height:' + height + 'px';
    document.body.appendChild(canvas);
    // The top layer, so that it is also above a <dialog> of the website.
    if (canvas.showPopover) {
      canvas.popover = 'manual';
      canvas.showPopover();
    }

    var pieces = [];
    for (var i = 0; i < PIECES; i++) {
      var angle = pick(-Math.PI * 0.92, -Math.PI * 0.08), speed = pick(300, 1500) * power;
      pieces.push({
        vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, size: pick(5, 10), round: Math.random() < 0.25,
        turn: pick(0, 6), spin: pick(-9, 9), flip: pick(6, 16), colour: colours[i % colours.length]
      });
    }

    var start = performance.now();
    function draw(now) {
      var t = Math.max(0, now - start) / 1000;
      if (t * 1000 >= MS || !canvas.isConnected) { canvas.remove(); return; }
      // Air slows the pieces down while gravity pulls them.
      var reach = (1 - Math.exp(-3 * t)) / 3, drop = 420 * t * t;
      pen.setTransform(scale, 0, 0, scale, 0, 0);
      pen.clearRect(0, 0, width, height);
      pen.globalAlpha = Math.min(1, (MS / 1000 - t) / 0.45);
      pieces.forEach(function (p) {
        pen.save();
        pen.translate(x + p.vx * reach, y + p.vy * reach + drop);
        pen.rotate(p.turn + p.spin * t);
        pen.scale(1, Math.cos(p.turn + p.flip * t));
        pen.fillStyle = p.colour;
        pen.beginPath();
        if (p.round) { pen.arc(0, 0, p.size / 2, 0, 7); } else { pen.rect(-p.size / 2, -p.size / 3, p.size, p.size / 1.5); }
        pen.fill();
        pen.restore();
      });
      requestAnimationFrame(draw);
    }
    requestAnimationFrame(draw);
    // A tab that is hidden meanwhile gets no more frames.
    setTimeout(function () { canvas.remove(); }, MS + 200);
  };
})();
