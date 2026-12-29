/*
 * Uguu
 *
 * @copyright Copyright (c) 2022-2025 Go Johansson (nekunekus) <neku@pomf.se> <github.com/nokonoko>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/* Shared color theme and mascot handling for every page, including paste.php. */
(() => {
    const root = document.documentElement;
    root.classList.add('js');

    const THEME_KEY = 'uguu-theme';
    const systemMedia = typeof window.matchMedia === 'function'
        ? window.matchMedia('(prefers-color-scheme: dark)')
        : null;

    let selectedTheme = null;
    try {
        const saved = window.localStorage.getItem(THEME_KEY);
        if (saved === 'light' || saved === 'dark') {
            selectedTheme = saved;
        }
    } catch (error) {
        // The system preference still works when storage is unavailable.
    }

    const systemTheme = () => (systemMedia && systemMedia.matches ? 'dark' : 'light');

    const applyTheme = (theme) => {
        root.dataset.theme = theme;
        const themeColor = document.querySelector('meta[name="theme-color"]');
        if (themeColor) {
            themeColor.content = theme === 'dark' ? '#1b1d22' : '#e7e5dd';
        }
        for (const id of ['theme-toggle', 'paste-theme-toggle']) {
            const toggle = document.getElementById(id);
            if (toggle) {
                toggle.textContent = theme === 'dark' ? 'light mode' : 'dark mode';
                toggle.setAttribute('aria-pressed', String(theme === 'dark'));
            }
        }
        const mascot = document.querySelector('.mascot') || document.getElementById('paste-mascot');
        if (mascot) {
            const isDark = theme === 'dark';
            const lightSrc = mascot.dataset.lightSrc || mascot.getAttribute('src') || '';
            const darkSrc = mascot.dataset.darkSrc || lightSrc;
            const source = isDark ? darkSrc : lightSrc;
            if (source && mascot.getAttribute('src') !== source) {
                mascot.setAttribute('src', source);
            }
            mascot.classList.toggle(
                'mascot-inverted',
                isDark && mascot.dataset.invertDark === 'true'
            );
        }
    };

    const followSystemTheme = () => {
        if (selectedTheme === null) {
            applyTheme(systemTheme());
        }
    };

    if (systemMedia) {
        if (typeof systemMedia.addEventListener === 'function') {
            systemMedia.addEventListener('change', followSystemTheme);
        } else if (typeof systemMedia.addListener === 'function') {
            systemMedia.addListener(followSystemTheme);
        }
    }

    const MASCOT_KEY = 'uguu-mascot-index';

    const readMascotList = () => {
        const host = document.getElementById('mascot-button') || document.getElementById('paste-mascot');
        if (!host) {
            return null;
        }
        try {
            const list = JSON.parse(host.dataset.mascots || '[]');
            return Array.isArray(list) && list.length
                ? { host, mascot: host.classList.contains('mascot') ? host : host.querySelector('.mascot'), list }
                : null;
        } catch (error) {
            return null;
        }
    };

    const setupMascotRotation = () => {
        const found = readMascotList();
        if (!found || !found.mascot) {
            return;
        }
        const { host, mascot, list } = found;
        let last = null;
        try {
            last = window.localStorage.getItem(MASCOT_KEY);
        } catch (error) {
            // Rotation still works within this page if storage is unavailable.
        }
        let index = last === null
            ? Math.floor(Math.random() * list.length)
            : ((Number.parseInt(last, 10) || 0) + 1) % list.length;

        const paint = (i) => {
            const next = list[i];
            mascot.dataset.lightSrc = next.light;
            mascot.dataset.darkSrc = next.dark;
            mascot.dataset.invertDark = String(next.invertDark === true);
            applyTheme(root.dataset.theme || systemTheme());
        };

        paint(index);
        try {
            window.localStorage.setItem(MASCOT_KEY, String(index));
        } catch (error) {
            // Ignore storage failures.
        }

        if (host.id === 'mascot-button' && host.dataset.uguuMascotBound !== 'true') {
            host.dataset.uguuMascotBound = 'true';
            host.addEventListener('click', () => {
                index = (index + 1) % list.length;
                paint(index);
                try {
                    window.localStorage.setItem(MASCOT_KEY, String(index));
                } catch (error) {
                    // Ignore storage failures.
                }
            });
        }
    };

    const setupThemeToggle = () => {
        for (const id of ['theme-toggle', 'paste-theme-toggle']) {
            const toggle = document.getElementById(id);
            if (!toggle || toggle.dataset.uguuThemeBound === 'true') {
                continue;
            }
            toggle.dataset.uguuThemeBound = 'true';
            toggle.addEventListener('click', () => {
                selectedTheme = (root.dataset.theme || 'light') === 'dark' ? 'light' : 'dark';
                applyTheme(selectedTheme);
                try {
                    window.localStorage.setItem(THEME_KEY, selectedTheme);
                } catch (error) {
                    // The selected theme remains active for this page.
                }
            });
        }
    };

    const init = () => {
        setupMascotRotation();
        setupThemeToggle();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
