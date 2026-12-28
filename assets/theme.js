try {
  document.documentElement.dataset.theme = localStorage.getItem('doska.theme') === 'dark' ? 'dark' : 'light'
} catch { /* The light theme also works without storage. */ }
