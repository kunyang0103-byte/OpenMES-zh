import React from 'react';
import { AnimatedModal } from '../MotionPrimitives.jsx';
import { useWorkbench } from './WorkbenchContext.jsx';

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform ?? '');
const mod = isMac ? '⌘' : 'Ctrl';

const globalKeys = [
    [[mod, 'K'], '打开命令面板（页面、视图、命令）'],
    [['/'], '快速搜索'],
    [['?'], '查看快捷键'],
    [['Alt', '1…9'], '切换当前页面的第 N 个视图'],
    [['Esc'], '关闭弹窗、抽屉或菜单'],
    [['Shift', 'F10'], '在选中的表格行上打开操作菜单'],
];

export default function ShortcutsDialog() {
    const { shortcutsOpen, closeShortcuts, commands } = useWorkbench();
    const pageKeys = commands.filter((command) => command.shortcut && !command.disabled);
    return (
        <AnimatedModal open={shortcutsOpen} title="键盘快捷键" onClose={closeShortcuts}>
            <div className="ws-shortcuts">
                {globalKeys.map(([keys, label]) => (
                    <div key={label}>
                        <span>{label}</span>
                        <span>{keys.map((key) => <kbd key={key} className="mes-kbd">{key}</kbd>)}</span>
                    </div>
                ))}
                {pageKeys.map((command) => (
                    <div key={command.id}>
                        <span>{command.title}</span>
                        <span><kbd className="mes-kbd">{command.shortcut.toUpperCase()}</kbd></span>
                    </div>
                ))}
            </div>
        </AnimatedModal>
    );
}
