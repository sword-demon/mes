import { FullscreenExitOutlined, FullscreenOutlined, MoonOutlined, SunOutlined } from '@ant-design/icons';
import { App, Button, Tooltip } from 'antd';
import { useEffect, useState } from 'react';
import { useTheme } from './theme-provider';

export default function HeaderControls() {
    const { mode, toggle } = useTheme();
    const { message } = App.useApp();
    const [fullscreen, setFullscreen] = useState(() => Boolean(document.fullscreenElement));
    const [pending, setPending] = useState(false);
    const supported = typeof document.documentElement.requestFullscreen === 'function'
        && typeof document.exitFullscreen === 'function' && document.fullscreenEnabled !== false;

    useEffect(() => {
        const update = () => setFullscreen(Boolean(document.fullscreenElement));
        document.addEventListener('fullscreenchange', update);
        return () => document.removeEventListener('fullscreenchange', update);
    }, []);

    async function toggleFullscreen() {
        setPending(true);
        try {
            if (document.fullscreenElement) {
                await document.exitFullscreen();
            } else {
                await document.documentElement.requestFullscreen();
            }
        } catch {
            message.error('无法切换全屏，请检查浏览器权限');
        } finally {
            setPending(false);
        }
    }

    const fullscreenLabel = fullscreen ? '退出全屏' : '进入全屏';
    const themeLabel = mode === 'dark' ? '切换浅色主题' : '切换暗色主题';

    return (
        <>
            <Tooltip title={supported ? fullscreenLabel : '当前浏览器不支持全屏'}>
                <Button type="text" aria-label={fullscreenLabel} aria-pressed={fullscreen} disabled={!supported || pending}
                    icon={fullscreen ? <FullscreenExitOutlined /> : <FullscreenOutlined />} onClick={toggleFullscreen} />
            </Tooltip>
            <Tooltip title={themeLabel}>
                <Button type="text" aria-label={themeLabel} aria-pressed={mode === 'dark'}
                    icon={mode === 'dark' ? <SunOutlined /> : <MoonOutlined />} onClick={toggle} />
            </Tooltip>
        </>
    );
}
