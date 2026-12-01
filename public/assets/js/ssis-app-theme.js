/* ==========================================================================
   SSIS — Tema Layout Aplikasi (Dashboard / Sidebar / Navbar / Footer)
   --------------------------------------------------------------------------
   Menyelaraskan tombol tema di navbar (Light/Dark/System) dengan tema yang
   dipakai halaman publik (`welcome`, `search`, `login`) supaya preferensi
   pengguna konsisten dan halaman tidak "berkedip" terang setelah login.

   - Sumber kebenaran tema: localStorage `ssis-theme` ('light' | 'dark').
   - Tema diterapkan dengan class `dark-mode` pada <html> (lihat
     assets/css/ssis-theme.css).
   - Konfigurasi dimensi objek diambil dari atribut `data-*` pada <html>:
       data-ssis-app-theme-script   → URL script ini (untuk dipakai ulang)
       data-ssis-theme-base         → path dasar asset (mis. "/" atau "/sub/")
       data-ssis-theme-version      → versi cache-busting stylesheet
       data-ssis-theme-css          → stylesheet dark mode layout aplikasi
       data-ssis-theme-template     → nama template (kunci localStorage)
   ========================================================================== */
(function () {
  'use strict';

  var THEME_KEY = 'ssis-theme';
  var html = document.documentElement;

  var base = html.getAttribute('data-ssis-theme-base') || '/';
  if (base.slice(-1) !== '/') base += '/';

  var themeVersion = html.getAttribute('data-ssis-theme-version') || '1';
  var themeCssPath = html.getAttribute('data-ssis-theme-css') || 'assets/css/ssis-app-dark.css';
  var template = html.getAttribute('data-ssis-theme-template') || 'vertical-menu-template';
  var styleKey = 'templateCustomizer-' + template + '--Style';

  function storedTheme() {
    try {
      var value = localStorage.getItem(THEME_KEY);
      return value === 'dark' || value === 'light' ? value : null;
    } catch (e) {
      return null;
    }
  }

  function isDark() {
    return html.classList.contains('dark-mode');
  }

  /* ------------------------------------------------------------------
     1. GANTI TEMA
     Aktif/nonaktif class `dark-mode`, simpan ke localStorage, dan
     selaraskan tombol toggle (ikon) di navbar.
     ------------------------------------------------------------------ */
  function applyTheme(theme) {
    html.classList.toggle('dark-mode', theme === 'dark');

    document.querySelectorAll('#ssis-theme-toggle i').forEach(function (icon) {
      icon.className = theme === 'dark' ? 'bx bx-sun' : 'bx bx-moon';
    });

    // Simpan juga dalam format template customizer agar dropdown bawaan
    // menampilkan mode yang sama, lalu beri tahu main.js (bila ada).
    try {
      localStorage.setItem(styleKey, theme);
      localStorage.setItem(THEME_KEY, theme);
    } catch (e) { /* localStorage bisa diblokir; tema tetap berlaku di tab ini. */ }

    if (window.templateCustomizer && window.templateCustomizer.settings) {
      window.templateCustomizer.settings.style = theme;
    }
  }

  /* ------------------------------------------------------------------
     2. MEMUAT STYLESHEET DARK MODE LAYOUT APLIKASI
     Dimuat lewat JS (bukan tag <link> statis) agar tidak menambah request
     pada pemuatan awal; style hanya relevan setelah class `dark-mode` ada.
     ------------------------------------------------------------------ */
  if (!html.hasAttribute('data-ssis-app-theme-loaded')) {
    html.setAttribute('data-ssis-app-theme-loaded', '1');

    var themeLink = document.createElement('link');
    themeLink.rel = 'stylesheet';
    themeLink.href = base + themeCssPath + '?v=' + themeVersion;
    themeLink.id = 'ssis-app-dark-css';
    document.head.appendChild(themeLink);
  }

  /* ------------------------------------------------------------------
     3. PASANG DROPDOWN TEMA
     3a. BUKA/TUTUP DROPDOWN TEMA
     Vendor JS template (bootstrap.js/jquery) tidak selalu termuat di
     produksi; kalau `bootstrap` tidak tersedia, buka dropdown sendiri agar
     tombol tema tetap bisa dipakai.
     ------------------------------------------------------------------ */
  function initDropdownToggle() {
    var switcher = document.querySelector('.dropdown-style-switcher');
    if (!switcher) return;

    var toggle = switcher.querySelector('.nav-link.dropdown-toggle') || switcher.querySelector('.nav-link');
    var menu = switcher.querySelector('.dropdown-menu');
    if (!toggle || !menu) return;

    toggle.addEventListener('click', function (event) {
      // Bila Bootstrap tersedia, biarkan perilaku bawaannya.
      if (window.bootstrap && window.bootstrap.Dropdown) return;

      event.preventDefault();
      event.stopPropagation();
      var open = menu.classList.toggle('show');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      switcher.classList.toggle('show', open);
    });

    document.addEventListener('click', function (event) {
      if (window.bootstrap && window.bootstrap.Dropdown) return;
      if (switcher.contains(event.target)) return;
      menu.classList.remove('show');
      switcher.classList.remove('show');
      toggle.setAttribute('aria-expanded', 'false');
    });
  }

  function initThemeDropdown() {
    var items = document.querySelectorAll('.dropdown-style-switcher .dropdown-item');
    if (!items.length) return;

    function updateActive() {
      var active = isDark() ? 'dark' : 'light';
      items.forEach(function (item) {
        item.classList.toggle('active', item.getAttribute('data-theme') === active);
      });
    }

    items.forEach(function (item) {
      item.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();

        var choice = item.getAttribute('data-theme');
        if (choice === 'system') {
          var prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
          applyTheme(prefersDark ? 'dark' : 'light');
        } else {
          applyTheme(choice === 'dark' ? 'dark' : 'light');
        }

        // Mode "system" dianggap belum memilih eksplisit.
        if (choice === 'system') {
          try { localStorage.removeItem(THEME_KEY); } catch (e) { }
        }

        updateActive();

        var menu = item.closest('.dropdown-menu');
        if (menu && !(window.bootstrap && window.bootstrap.Dropdown)) {
          menu.classList.remove('show');
          var switcher = menu.closest('.dropdown-style-switcher');
          if (switcher) switcher.classList.remove('show');
          var themeToggle = menu.closest('.dropdown-style-switcher .nav-link');
          if (themeToggle) themeToggle.setAttribute('aria-expanded', 'false');
        }
      });
    });

    updateActive();
  }

  /* ------------------------------------------------------------------
     4. INISIALISASI
     `dom-ready`: tema sudah diterapkan lebih awal oleh script inline di
     <head>; di sini cukup menyiapkan dropdown + ikon.
     `storage`: sinkronkan tema antar tab.
     ------------------------------------------------------------------ */
  function init() {
    applyTheme(isDark() ? 'dark' : 'light');
    initDropdownToggle();
    initThemeDropdown();
  }

  // Helpers utama template bisa mengganti class tema saat runtime; pastikan
  // class `dark-mode` tetap mengikuti preferensi SSIS.
  window.addEventListener('load', init);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  window.addEventListener('storage', function (event) {
    if (event.key !== THEME_KEY) return;
    var theme = event.newValue === 'dark' ? 'dark' : 'light';
    applyTheme(theme);
    initThemeDropdown();
  });

  // Bila mode "system" dan pengguna mengganti tema OS, ikuti perubahan.
  if (window.matchMedia) {
    var media = window.matchMedia('(prefers-color-scheme: dark)');
    var onSystemChange = function (event) {
      if (storedTheme()) return; // Preferensi eksplisit pengguna lebih diutamakan.
      applyTheme(event.matches ? 'dark' : 'light');
    };
    if (media.addEventListener) media.addEventListener('change', onSystemChange);
    else if (media.addListener) media.addListener(onSystemChange);
  }
})();
