/**
 * Library Management System scripts
 */

// Ask before submitting any form marked with data-confirm="Question?"
document.addEventListener('submit', function (event) {
  var form = event.target;
  var question = form.getAttribute('data-confirm');
  if (question && !window.confirm(question)) {
    event.preventDefault();
  }
});
document.addEventListener('DOMContentLoaded', () => {
  const btn = document.getElementById('themeToggle');
  const label = document.getElementById('themeToggleLabel');
  if (!btn || !label) return;

  const root = document.documentElement;

  function syncButton(isDark) {
    btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
    label.textContent = isDark ? 'Light Mode' : 'Dark Mode';
    const icon = btn.querySelector('i');
    if (icon) {
      icon.className = isDark ? 'bi bi-sun me-1' : 'bi bi-moon-stars me-1';
    }
  }

  syncButton(root.getAttribute('data-bs-theme') === 'dark');

  btn.addEventListener('click', () => {
    const nextDark = root.getAttribute('data-bs-theme') !== 'dark';
    if (nextDark) {
      root.setAttribute('data-bs-theme', 'dark');
    } else {
      root.removeAttribute('data-bs-theme');
    }
    try {
      localStorage.setItem('lms_theme', nextDark ? 'dark' : 'light');
    } catch (e) {}
    syncButton(nextDark);
  });
});
