import { ConfigProvider, theme } from 'antd';
import zhCN from 'antd/locale/zh_CN';
import { createContext, useContext, useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { flushSync } from 'react-dom';

type ThemeMode = 'light' | 'dark';
const storageKey = 'mes.theme.v1';
const ThemeContext = createContext<{ mode: ThemeMode; toggle: () => void }>({ mode: 'light', toggle: () => {} });

function initialMode(): ThemeMode {
    try {
        return localStorage.getItem(storageKey) === 'dark' ? 'dark' : 'light';
    } catch {
        return 'light';
    }
}

export const useTheme = () => useContext(ThemeContext);

export default function ThemeProvider({ children }: { children: ReactNode }) {
    const [mode, setMode] = useState(initialMode);

    function toggle() {
        const update = () => setMode((current) => current === 'light' ? 'dark' : 'light');
        const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

        if (reducedMotion || !document.startViewTransition) {
            update();
            return;
        }

        document.startViewTransition(() => {
            flushSync(update);
        });
    }

    useEffect(() => {
        document.documentElement.style.colorScheme = mode;
        try {
            localStorage.setItem(storageKey, mode);
        } catch {
            // Storage may be unavailable; switching still works for this session.
        }
    }, [mode]);

    return (
        <ThemeContext value={{ mode, toggle }}>
            <ConfigProvider locale={zhCN} theme={{ algorithm: mode === 'dark' ? theme.darkAlgorithm : theme.defaultAlgorithm }}>
                {children}
            </ConfigProvider>
        </ThemeContext>
    );
}
