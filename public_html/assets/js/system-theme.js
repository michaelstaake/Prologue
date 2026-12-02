(() => {
    const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
    const root = document.documentElement;
    const applyTheme = () => {
        const preference = root.dataset.themePreference;
        if (!preference) return;
        const theme = preference === 'system' ? (systemTheme.matches ? 'dark' : 'light') : preference;
        root.dataset.theme = theme;
        root.classList.toggle('dark', theme !== 'light');
    };
    applyTheme(systemTheme);
    systemTheme.addEventListener('change', applyTheme);
    window.addEventListener('causette:theme-preference', applyTheme);
})();
