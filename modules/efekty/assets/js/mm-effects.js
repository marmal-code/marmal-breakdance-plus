/*!
 * MarMal Effects – JS část (animace při scrollu, počítadla, 3D náklon, reflektor,
 * magnetická tlačítka, parallax, psaný podpis, putující linka, automatické
 * přepínání záložek). Bez závislostí.
 */
(function () {
  'use strict';

  var doc = document;
  var html = doc.documentElement;
  var force = window.MM_EFFECTS_FORCE === true;

  // V editoru Breakdance nic neschováváme, aby prvky nebyly neviditelné při úpravách.
  var inBuilder = !force && (
    /[?&](breakdance|breakdance_iframe)=/.test(location.search) ||
    (window.self !== window.top && /breakdance/.test(document.referrer + location.href))
  );

  var reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var finePointer = window.matchMedia && matchMedia('(hover: hover) and (pointer: fine)').matches;

  var REVEAL = '.mm-fade-up,.mm-fade-in,.mm-fade-left,.mm-fade-right,.mm-zoom-in,.mm-blur-in,' +
               '.mm-stagger,.mm-img-reveal,.mm-text-highlight,.mm-text-underline,.mm-counter,.mm-podpis';
  var POINTER = '.mm-card-tilt,.mm-card-spotlight,.mm-btn-magnetic';
  var ANIM_BG = '.mm-anim-gradient,.mm-anim-orb,.mm-anim-orbs,.mm-anim-aurora,.mm-anim-mesh,.mm-anim-conic,' +
                '.mm-anim-waves,.mm-anim-beam,.mm-anim-glow,.mm-anim-dots,.mm-anim-lines,.mm-anim-grain';

  // Animovaná pozadí mimo obrazovku pozastavíme (šetří procesor a baterii).
  var pauseIo = ('IntersectionObserver' in window) ? new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      entry.target.classList.toggle('mm-paused', !entry.isIntersecting);
    });
  }, { rootMargin: '100px 0px' }) : null;

  if (!inBuilder) html.classList.add('mm-js');

  /* ---------- Počítadlo ---------- */
  function runCounter(el) {
    var original = el.getAttribute('data-mm-final');
    if (original === null) {
      original = el.textContent;
      el.setAttribute('data-mm-final', original);
    }
    var m = original.match(/^(\D*?)(\d[\d\s .,]*)(.*)$/);
    if (!m) return;
    var numStr = m[2].trim();
    var grouped = /[\s ]/.test(numStr);
    var normalized = numStr.replace(/[\s ]/g, '').replace(',', '.');
    var decimals = (normalized.split('.')[1] || '').length;
    var target = parseFloat(normalized);
    if (isNaN(target)) return;
    if (reduced) { el.textContent = original; return; }

    var duration = parseFloat(el.getAttribute('data-mm-duration')) || 1600;
    var start = null;
    function fmt(v) {
      return v.toLocaleString('cs-CZ', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
        useGrouping: grouped
      });
    }
    function step(t) {
      if (start === null) start = t;
      var p = Math.min((t - start) / duration, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      el.textContent = m[1] + fmt(target * eased) + m[3];
      if (p < 1) requestAnimationFrame(step);
      else el.textContent = original;
    }
    requestAnimationFrame(step);
  }

  /* ---------- Odkrývání při scrollu ---------- */
  var io = null;
  if ('IntersectionObserver' in window) {
    io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        show(entry.target);
        io.unobserve(entry.target);
      });
    }, { threshold: 0.15, rootMargin: '0px 0px -8% 0px' });
  }

  function msVar(el, name, fallback) {
    var v = (getComputedStyle(el).getPropertyValue(name) || '').trim();
    if (!v) return fallback;
    var n = parseFloat(v);
    if (isNaN(n)) return fallback;
    return /ms$/.test(v) ? n : n * 1000;
  }

  /* Po doběhnutí odkrývací animace přidá .mm-hotovo – skryté a „odkryté“ stavy pak
     přestanou platit a prvek se vrátí ke svým vlastním transformacím (hover, náklon). */
  function finish(el) {
    var dur = msVar(el, '--mm-reveal-dur', 800);
    var delay = msVar(el, '--mm-delay', 0);
    if (el.classList.contains('mm-stagger')) delay += el.children.length * 90;
    clearTimeout(el._mmHotovo);
    el._mmHotovo = setTimeout(function () { el.classList.add('mm-hotovo'); if (linkaLater) linkaLater(); }, dur + delay + 150);
  }

  function show(el) {
    el.classList.add('mm-in');
    finish(el);
    if (el.classList.contains('mm-counter')) runCounter(el);
    if (el.classList.contains('mm-podpis')) {
      // Podpis, ke kterému vede putující linka, se začne psát až ve chvíli, kdy k němu linka dojede.
      if (el.classList.contains('mm-linka-cil') && linka && linka.total > 0) el._mmCeka = true;
      else playSignature(el);
    }
  }

  /* ---------- Psaný podpis (.mm-podpis na SVG nebo na prvku se SVG uvnitř) ----------
     Tahy (cesty s obrysem) se postupně dokreslí v pořadí, v jakém jsou v SVG.
     Vyplněné cesty (tečky, čárky) se na konci jemně objeví. */
  function signatureParts(el) {
    var svg = el.tagName && el.tagName.toLowerCase() === 'svg' ? el : el.querySelector('svg');
    if (!svg) return null;
    var strokes = [], fills = [];
    Array.prototype.forEach.call(svg.querySelectorAll('path,line,polyline,circle,ellipse'), function (p) {
      var cs = getComputedStyle(p);
      var hasStroke = cs.stroke && cs.stroke !== 'none' && parseFloat(cs.strokeWidth) > 0;
      var hasFill = cs.fill && cs.fill !== 'none' && !/rgba\(.*,\s*0\)$/.test(cs.fill);
      if (hasStroke && !hasFill && typeof p.getTotalLength === 'function') strokes.push(p);
      else fills.push(p);
    });
    return { strokes: strokes, fills: fills };
  }

  function prepareSignature(el) {
    var parts = signatureParts(el);
    if (!parts) return;
    var speed = parseFloat(el.getAttribute('data-mm-rychlost')) || 1;
    var t = 0, timing = [];
    parts.strokes.forEach(function (p) {
      var len = p.getTotalLength();
      var dur = Math.max(0.12, len / 1100) / speed;
      p.style.transition = 'none';
      p.style.strokeDasharray = len + ' ' + len;
      p.style.strokeDashoffset = len;
      timing.push([p, 'stroke-dashoffset ' + dur.toFixed(2) + 's cubic-bezier(.45,.05,.55,.95) ' + t.toFixed(2) + 's']);
      t += dur * 0.92;
    });
    parts.fills.forEach(function (p) {
      p.style.transition = 'none';
      p.style.opacity = '0';
      timing.push([p, 'opacity .35s ease ' + t.toFixed(2) + 's']);
    });
    void el.getBoundingClientRect();
    timing.forEach(function (x) { x[0].style.transition = x[1]; });
    el.setAttribute('data-mm-podpis', '');
  }

  function playSignature(el) {
    if (!el.hasAttribute('data-mm-podpis')) return;
    var parts = signatureParts(el);
    if (!parts) return;
    void el.getBoundingClientRect();
    requestAnimationFrame(function () {
      parts.strokes.forEach(function (p) { p.style.strokeDashoffset = '0'; });
      parts.fills.forEach(function (p) { p.style.opacity = '1'; });
    });
  }

  function prepare(el) {
    if (el.classList.contains('mm-podpis') && !inBuilder && !reduced && io) prepareSignature(el);
    if (el.classList.contains('mm-stagger')) {
      Array.prototype.forEach.call(el.children, function (child, i) {
        child.style.setProperty('--mm-i', i);
      });
    }
  }

  /* ---------- Parallax ---------- */
  var parallaxEls = [];
  var ticking = false;
  function updateParallax() {
    ticking = false;
    var vh = window.innerHeight;
    parallaxEls.forEach(function (el) {
      var r = el.getBoundingClientRect();
      if (r.bottom < -100 || r.top > vh + 100) return;
      var offset = (r.top + r.height / 2 - vh / 2) * -0.12;
      offset = Math.max(-60, Math.min(60, offset));
      el.style.setProperty('--mm-py', offset.toFixed(1) + 'px');
    });
  }
  function requestParallax() {
    if (!ticking) { ticking = true; requestAnimationFrame(updateParallax); }
  }

  /* ---------- Inicializace (lze volat znovu na nový obsah) ---------- */
  function init(root) {
    root = root || doc;
    initAutoplay(root);
    root.querySelectorAll(REVEAL).forEach(function (el) {
      if (el.hasAttribute('data-mm-ready')) return;
      el.setAttribute('data-mm-ready', '');
      prepare(el);
      if (inBuilder || !io || reduced) show(el);
      else io.observe(el);
    });
    if (pauseIo) {
      root.querySelectorAll(ANIM_BG).forEach(function (el) {
        if (el.hasAttribute('data-mm-anim')) return;
        el.setAttribute('data-mm-anim', '');
        pauseIo.observe(el);
      });
    }
    if (!reduced) {
      root.querySelectorAll('.mm-img-parallax').forEach(function (el) {
        if (parallaxEls.indexOf(el) === -1) parallaxEls.push(el);
      });
      if (parallaxEls.length) requestParallax();
    }
  }

  /* Přehraje animaci znovu (používá galerie náhledů). */
  function replay(el) {
    var targets = el.matches(REVEAL) ? [el] : Array.prototype.slice.call(el.querySelectorAll(REVEAL));
    targets.forEach(function (t) {
      t.classList.remove('mm-in', 'mm-hotovo');
      clearTimeout(t._mmHotovo);
      if (t.classList.contains('mm-podpis') && !reduced) prepareSignature(t);
      if (t.classList.contains('mm-counter') && t.hasAttribute('data-mm-final')) t.textContent = '0';
    });
    void el.offsetWidth;
    setTimeout(function () { targets.forEach(show); }, 60);
  }

  /* ---------- Efekty podle kurzoru (delegované, fungují i na obsah přidaný později) ---------- */
  var current = null;
  function reset(el) {
    ['--mm-rx', '--mm-ry', '--mm-mx', '--mm-my', '--mm-ts'].forEach(function (p) { el.style.removeProperty(p); });
  }
  if (finePointer && !reduced) {
    doc.addEventListener('pointermove', function (e) {
      var t = e.target && e.target.closest ? e.target.closest(POINTER) : null;
      if (current && current !== t) reset(current);
      current = t;
      if (!t) return;
      var r = t.getBoundingClientRect();
      var x = e.clientX - r.left;
      var y = e.clientY - r.top;
      var cl = t.classList;
      if (cl.contains('mm-card-tilt')) {
        var sila = parseFloat(t.getAttribute('data-mm-naklon')) || 10;
        t.style.setProperty('--mm-ry', ((x / r.width - 0.5) * sila).toFixed(2) + 'deg');
        t.style.setProperty('--mm-rx', ((0.5 - y / r.height) * sila).toFixed(2) + 'deg');
        t.style.setProperty('--mm-ts', '1.015');
      }
      if (cl.contains('mm-card-spotlight')) {
        t.style.setProperty('--mm-x', x.toFixed(0) + 'px');
        t.style.setProperty('--mm-y', y.toFixed(0) + 'px');
      }
      if (cl.contains('mm-btn-magnetic')) {
        var clamp = function (v) { return Math.max(-12, Math.min(12, v)); };
        t.style.setProperty('--mm-mx', clamp((x - r.width / 2) * 0.3).toFixed(1) + 'px');
        t.style.setProperty('--mm-my', clamp((y - r.height / 2) * 0.3).toFixed(1) + 'px');
      }
    }, { passive: true });
    doc.addEventListener('mouseout', function (e) {
      if (!e.relatedTarget && current) { reset(current); current = null; }
    });
  }

  if (!reduced) {
    window.addEventListener('scroll', requestParallax, { passive: true });
    window.addEventListener('resize', requestParallax, { passive: true });
  }


  /* ---------- Automatické přepínání záložek (.mm-autoplay) ----------
     Kontejner s přepínači <input type="radio"> a popisky <label for>.
     Po data-mm-interval ms (výchozí 5000) se vybere další záložka.
     Najetí myší / fokus = pauza, kliknutí na záložku = konec přepínání.
     Volitelný pruh .mm-autoplay-cas v popisku ukazuje, kdy přijde další. */
  function initAutoplay(root) {
    if (inBuilder || reduced) return;
    root.querySelectorAll('.mm-autoplay').forEach(function (w) {
      if (w.hasAttribute('data-mm-autoplay')) return;
      var radios = Array.prototype.slice.call(w.querySelectorAll('input[type="radio"]'));
      if (radios.length < 2) return;
      w.setAttribute('data-mm-autoplay', '');
      var interval = parseFloat(w.getAttribute('data-mm-interval')) || 5000;
      w.style.setProperty('--mm-autoplay', interval + 'ms');
      var labels = radios.map(function (r) { return r.id ? w.querySelector('label[for="' + r.id + '"]') : null; });
      var elapsed = 0, prev = Date.now(), hover = false, stop = false, visible = true;
      function cur() { for (var i = 0; i < radios.length; i++) if (radios[i].checked) return i; return 0; }
      function mark() {
        var c = cur();
        labels.forEach(function (l, i) {
          if (!l) return;
          l.classList.toggle('mm-akt', i === c);
          var bar = l.querySelector('.mm-autoplay-cas');
          if (bar) { bar.style.animation = 'none'; void bar.offsetWidth; bar.style.animation = ''; }
        });
      }
      function state() {
        w.classList.toggle('mm-hraje', !stop);
        w.classList.toggle('mm-pauza', !stop && (hover || !visible));
      }
      w.addEventListener('mouseenter', function () { hover = true; state(); });
      w.addEventListener('mouseleave', function () { hover = false; state(); });
      w.addEventListener('focusin', function () { hover = true; state(); });
      w.addEventListener('focusout', function () { hover = false; state(); });
      labels.forEach(function (l) {
        if (l) l.addEventListener('click', function () { stop = true; state(); setTimeout(mark, 0); });
      });
      radios.forEach(function (r) { r.addEventListener('change', function () { elapsed = 0; mark(); }); });
      if ('IntersectionObserver' in window) {
        new IntersectionObserver(function (en) { visible = en[0].isIntersecting; state(); }).observe(w);
      }
      mark(); state();
      setInterval(function () {
        var now = Date.now(), dt = Math.min(now - prev, 400); prev = now;
        if (stop || hover || !visible) return;
        elapsed += dt;
        if (elapsed < interval) return;
        elapsed = 0;
        radios[(cur() + 1) % radios.length].checked = true;
        mark();
      }, 100);
    });
  }

  /* ---------- Putující linka (.mm-linka-…) ----------
     Body linky se vyznačí třídami v pořadí, v jakém jsou na stránce:
       .mm-linka-start  linka začne pod prvkem
       .mm-linka-vlevo  projde vlevo podél prvku (mimo text)
       .mm-linka-vpravo projde vpravo podél prvku
       .mm-linka-skrz   projde šikmo za prvkem (karta, obrázek – prvek je nad linkou)
       .mm-linka-bod    projde středem prvku (prvek je nad linkou, např. číslo kroku)
       .mm-linka-cil    linka skončí na prvku (např. začátek podpisu)
     Linka se kreslí podle toho, kam návštěvník doscrolloval. Barvy:
     --mm-linka-barva, --mm-linka-tecka. */
  var LINKA = '.mm-linka-start,.mm-linka-vlevo,.mm-linka-vpravo,.mm-linka-skrz,.mm-linka-bod,.mm-linka-cil';
  var linka = null;
  var linkaLater = null; // přepočet linky, když se prvek dokončí odkrývání (do té doby je posunutý)

  function linkaPoints() {
    var els = Array.prototype.slice.call(doc.querySelectorAll(LINKA)).filter(function (el) {
      return el.offsetParent !== null || el.getClientRects().length;
    });
    if (els.length < 2) return null;
    var W = html.clientWidth, narrow = W < 760, M = 12, sx = window.scrollX, sy = window.scrollY;
    var P = [], dives = 0, lastSide = null;
    function box(el) {
      var r = el.getBoundingClientRect();
      return { l: r.left + sx, t: r.top + sy, r: r.right + sx, b: r.bottom + sy, w: r.width, h: r.height,
               cx: (r.left + r.right) / 2 + sx, cy: (r.top + r.bottom) / 2 + sy };
    }
    function clampX(x) { return Math.max(M, Math.min(W - M, x)); }
    function last() { return P[P.length - 1]; }
    function edge(side) { return side === 'L' ? M : W - M; }
    function sideOf(x) { return x < W / 2 ? 'L' : 'R'; }
    els.forEach(function (el, idx) {
      var b = box(el), cl = el.classList, L = last();
      if (b.w === 0 && b.h === 0) return;
      if (narrow) {
        // Mobil: linka vede po okrajích stránky, napříč jen za kartami a čísly kroků.
        var cur = L ? sideOf(L[0]) : 'R', other = cur === 'L' ? 'R' : 'L';
        if (cl.contains('mm-linka-start')) {
          P.push([edge('R'), b.t]); P.push([edge('R'), b.b + 10]);
        } else if (cl.contains('mm-linka-vlevo') || cl.contains('mm-linka-vpravo')) {
          var sd = cl.contains('mm-linka-vlevo') ? 'L' : 'R';
          if (L && sd !== cur) { P.push([edge(cur), b.t - 10]); P.push([edge(sd), b.t - 10]); }
          P.push([edge(sd), b.t]); P.push([edge(sd), b.b + 6]);
        } else if (cl.contains('mm-linka-skrz')) {
          var dyn = Math.min(70, b.h * 0.3);
          P.push([edge(cur), b.t + dyn]); P.push([edge(other), b.b - dyn]);
        } else if (cl.contains('mm-linka-bod')) {
          P.push([edge(cur), b.cy]); P.push([b.cx, b.cy, 'bod']); P.push([edge(other), b.cy]);
        } else if (cl.contains('mm-linka-cil')) {
          var fxn = parseFloat(el.getAttribute('data-mm-linka-x')), fyn = parseFloat(el.getAttribute('data-mm-linka-y'));
          var txn = b.l + b.w * (isNaN(fxn) ? 0.02 : fxn), tyn = b.t + b.h * (isNaN(fyn) ? 0.77 : fyn);
          var ex = edge(cur);
          P.push([ex, b.b + 40]); P.push([txn, b.b + 40]); P.push([txn, tyn]);
        }
        return;
      }
      if (cl.contains('mm-linka-start')) {
        P.push([b.cx, b.b + 10]);
      } else if (cl.contains('mm-linka-vlevo') || cl.contains('mm-linka-vpravo')) {
        var left = cl.contains('mm-linka-vlevo');
        var x = narrow ? (left ? M : W - M) : clampX(left ? b.l - 32 : b.r + 32);
        if (L && L[2] === 'bod') {
          P.push([x, L[1]]); // z řady bodů (kroků) nejdřív vodorovně ven, ať linka nejde přes text pod nimi
        } else if (L && Math.abs(L[0] - x) > 40) {
          var my = L[1] + Math.max(20, (b.t - L[1]) / 2);
          if (my > b.t - 4) my = b.t - 4;
          P.push([L[0], my]); P.push([x, my]);
        }
        P.push([x, b.t + 10]); P.push([x, b.b + 6]);
        lastSide = left ? 'L' : 'R';
      } else if (cl.contains('mm-linka-skrz')) {
        var off = (dives++ % 2 ? 1 : -1) * Math.min(80, b.w * 0.22);
        var dy = Math.min(70, b.h * 0.3);
        P.push([b.cx + off, b.t + dy]); P.push([b.cx - off, b.b - dy]);
      } else if (cl.contains('mm-linka-bod')) {
        if (L && L[2] === 'bod') P.push([(L[0] + b.cx) / 2, (L[1] + b.cy) / 2 + (idx % 2 ? -12 : 12)]);
        P.push([b.cx, b.cy, 'bod']);
      } else if (cl.contains('mm-linka-cil')) {
        var fx = parseFloat(el.getAttribute('data-mm-linka-x')), fy = parseFloat(el.getAttribute('data-mm-linka-y'));
        var tx = b.l + b.w * (isNaN(fx) ? 0.02 : fx), ty = b.t + b.h * (isNaN(fy) ? 0.77 : fy);
        var lx = L ? L[0] : tx - 50;
        P.push([lx, b.b + 64]); P.push([tx, b.b + 64]); P.push([tx, ty]);
      }
    });
    return P.length > 1 ? P : null;
  }

  function linkaPath(P) {
    var d = 'M' + P[0][0].toFixed(1) + ' ' + P[0][1].toFixed(1);
    for (var j = 1; j < P.length; j++) {
      var p0 = P[j - 1], p1 = P[j], p2 = P[j + 1];
      if (!p2) { d += 'L' + p1[0].toFixed(1) + ' ' + p1[1].toFixed(1); break; }
      var d1 = Math.hypot(p1[0] - p0[0], p1[1] - p0[1]) || 1, d2 = Math.hypot(p2[0] - p1[0], p2[1] - p1[1]) || 1;
      var rr = Math.min(60, d1 / 2, d2 / 2);
      var ax = p1[0] - (p1[0] - p0[0]) / d1 * rr, ay = p1[1] - (p1[1] - p0[1]) / d1 * rr;
      var bx = p1[0] + (p2[0] - p1[0]) / d2 * rr, by = p1[1] + (p2[1] - p1[1]) / d2 * rr;
      d += 'L' + ax.toFixed(1) + ' ' + ay.toFixed(1) + 'Q' + p1[0].toFixed(1) + ' ' + p1[1].toFixed(1) + ' ' + bx.toFixed(1) + ' ' + by.toFixed(1);
    }
    return d;
  }

  function initLinka() {
    if (inBuilder || reduced || linka || !doc.querySelector(LINKA)) return;
    var NS = 'http://www.w3.org/2000/svg';
    var svg = doc.createElementNS(NS, 'svg');
    svg.setAttribute('class', 'mm-linka-svg');
    svg.setAttribute('aria-hidden', 'true');
    var path = doc.createElementNS(NS, 'path');
    path.setAttribute('class', 'mm-linka-cesta');
    var g = doc.createElementNS(NS, 'g');
    g.setAttribute('class', 'mm-linka-hlava');
    var ring = doc.createElementNS(NS, 'circle'); ring.setAttribute('r', '9'); ring.setAttribute('class', 'mm-linka-kruh');
    var dot = doc.createElementNS(NS, 'circle'); dot.setAttribute('r', '4.5'); dot.setAttribute('class', 'mm-linka-tecka');
    g.appendChild(ring); g.appendChild(dot);
    svg.appendChild(path); svg.appendChild(g);
    doc.body.appendChild(svg);
    linka = { svg: svg, path: path, head: g, samples: [], total: 0, cur: 0, target: 0, raf: null, sig: '' };

    function measure() {
      var P = linkaPoints();
      if (!P) { svg.style.display = 'none'; return; }
      svg.style.display = '';
      svg.style.height = Math.max(doc.body.scrollHeight, html.scrollHeight) + 'px';
      var d = linkaPath(P);
      if (d === linka.sig) { update(); return; }
      linka.sig = d;
      path.setAttribute('d', d);
      var tot = path.getTotalLength(), smp = [];
      for (var l = 0; l <= tot; l += 6) { var q = path.getPointAtLength(l); smp.push({ l: l, x: q.x, y: q.y }); }
      var q2 = path.getPointAtLength(tot); smp.push({ l: tot, x: q2.x, y: q2.y });
      linka.samples = smp; linka.total = tot;
      path.style.strokeDasharray = Math.ceil(tot) + ' 100000';
      update();
    }
    function pointAt(L) {
      var smp = linka.samples; if (!smp.length) return { x: 0, y: 0 };
      return smp[Math.max(0, Math.min(smp.length - 1, Math.round(L / 6)))];
    }
    function render() {
      path.style.strokeDashoffset = Math.max(0, linka.total - linka.cur).toFixed(1);
      var pt = pointAt(linka.cur);
      g.setAttribute('transform', 'translate(' + pt.x.toFixed(1) + ' ' + pt.y.toFixed(1) + ')');
      svg.classList.toggle('mm-linka-konec', linka.cur >= linka.total - 12);
      if (linka.total > 0 && linka.cur >= linka.total - 3) {
        doc.querySelectorAll('.mm-podpis.mm-linka-cil').forEach(function (el) {
          if (el._mmHotovo2) return;
          el._mmHotovo2 = true;
          el._mmCeka = false;
          el.classList.add('mm-in');
          playSignature(el);
        });
      }
    }
    function update() {
      var smp = linka.samples; if (!smp.length) return;
      var vh = window.innerHeight || 800, target = window.scrollY + vh * 0.7, L = smp[smp.length - 1].l;
      for (var i = 0; i < smp.length; i++) { if (smp[i].y > target) { L = smp[Math.max(0, i - 1)].l; break; } }
      var se = doc.scrollingElement || html;
      if (window.scrollY + vh >= se.scrollHeight - 6) L = linka.total;
      linka.target = L;
      if (linka.raf) return;
      var step = function () {
        var diff = linka.target - linka.cur;
        if (Math.abs(diff) < 0.6) { linka.cur = linka.target; linka.raf = null; }
        else { linka.cur += diff * 0.07; linka.raf = requestAnimationFrame(step); }
        render();
      };
      linka.raf = requestAnimationFrame(step);
    }
    var t = null;
    function later() { clearTimeout(t); t = setTimeout(measure, 120); }
    linkaLater = later;
    window.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', later, { passive: true });
    window.addEventListener('load', measure);
    if (doc.fonts && doc.fonts.ready) doc.fonts.ready.then(measure);
    if ('ResizeObserver' in window) { try { new ResizeObserver(later).observe(doc.body); } catch (e) {} }
    [300, 1500, 4000].forEach(function (ms) { setTimeout(measure, ms); });
    measure();
  }

  window.MMEffects = { init: init, replay: replay };

  function start() { init(); initLinka(); }
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', start);
  else start();
})();
