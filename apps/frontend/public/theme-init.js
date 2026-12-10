(function () {
  let theme = 'system';
  try {
    const stored = localStorage.getItem('platform.theme');
    if (stored === 'dark' || stored === 'light') theme = stored;
  } catch {
    // Use the system preference when storage is unavailable.
  }
  const dark = theme === 'dark' ||
    (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
