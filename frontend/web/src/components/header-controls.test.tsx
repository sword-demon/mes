import { App } from 'antd';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import type { Root } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import HeaderControls from './header-controls';
import ThemeProvider from './theme-provider';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;

async function render() {
    const container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    await act(async () => root.render(<ThemeProvider><App><HeaderControls /></App></ThemeProvider>));
}

async function click(label: string) {
    const button = document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`);
    expect(button).not.toBeNull();
    await act(async () => button!.click());
}

afterEach(async () => {
    await act(async () => root?.unmount());
    localStorage.clear();
    document.body.innerHTML = '';
    document.documentElement.style.colorScheme = '';
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    for (const key of ['fullscreenElement', 'exitFullscreen', 'fullscreenEnabled']) {
        Reflect.deleteProperty(document, key);
    }
    Reflect.deleteProperty(document.documentElement, 'requestFullscreen');
});

it('switches themes and restores the saved choice after remounting', async () => {
    await render();
    await click('切换暗色主题');
    expect(document.documentElement.style.colorScheme).toBe('dark');
    expect(localStorage.getItem('mes.theme.v1')).toBe('dark');
    await act(async () => root.unmount());
    await render();
    expect(document.querySelector('[aria-label="切换浅色主题"]')).not.toBeNull();
    await click('切换浅色主题');
    expect(localStorage.getItem('mes.theme.v1')).toBe('light');
});

it('keeps theme switching usable when storage is blocked', async () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked'); });
    await render();
    await click('切换暗色主题');
    expect(document.documentElement.style.colorScheme).toBe('dark');
});

it('enters and exits fullscreen and responds to browser fullscreen changes', async () => {
    let element: Element | null = null;
    Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => element });
    const request = vi.fn(async () => { element = document.documentElement; document.dispatchEvent(new Event('fullscreenchange')); });
    const exit = vi.fn(async () => { element = null; document.dispatchEvent(new Event('fullscreenchange')); });
    Object.defineProperty(document.documentElement, 'requestFullscreen', { configurable: true, value: request });
    Object.defineProperty(document, 'exitFullscreen', { configurable: true, value: exit });
    await render();
    await click('进入全屏');
    expect(request).toHaveBeenCalledOnce();
    expect(document.querySelector('[aria-label="退出全屏"]')).not.toBeNull();
    await click('退出全屏');
    expect(exit).toHaveBeenCalledOnce();
    await click('进入全屏');
    await act(async () => { element = null; document.dispatchEvent(new Event('fullscreenchange')); });
    expect(document.querySelector('[aria-label="进入全屏"]')).not.toBeNull();
});

it('disables fullscreen when the API is unavailable', async () => {
    await render();
    expect(document.querySelector<HTMLButtonElement>('[aria-label="进入全屏"]')?.disabled).toBe(true);
});

it('shows a useful message when fullscreen is rejected', async () => {
    Object.defineProperty(document.documentElement, 'requestFullscreen', { configurable: true, value: vi.fn().mockRejectedValue(new Error('denied')) });
    Object.defineProperty(document, 'exitFullscreen', { configurable: true, value: vi.fn() });
    await render();
    await click('进入全屏');
    expect(document.body.textContent).toContain('无法切换全屏，请检查浏览器权限');
});

it('updates the theme inside a view transition when supported', async () => {
    const transition = vi.fn((update: () => void) => { update(); });
    Object.defineProperty(document, 'startViewTransition', { configurable: true, value: transition });
    try {
        await render();
        await click('切换暗色主题');
        expect(transition).toHaveBeenCalledOnce();
        expect(document.documentElement.style.colorScheme).toBe('dark');
    } finally {
        Reflect.deleteProperty(document, 'startViewTransition');
    }
});

it('skips the view transition when reduced motion is requested', async () => {
    const transition = vi.fn();
    Object.defineProperty(document, 'startViewTransition', { configurable: true, value: transition });
    vi.stubGlobal('matchMedia', vi.fn(() => ({ matches: true })));
    try {
        await render();
        await click('切换暗色主题');
        expect(transition).not.toHaveBeenCalled();
        expect(document.documentElement.style.colorScheme).toBe('dark');
    } finally {
        Reflect.deleteProperty(document, 'startViewTransition');
    }
});
