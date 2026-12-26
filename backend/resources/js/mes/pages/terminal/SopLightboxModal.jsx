import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { appPath } from '../../lib/appPath.js';
import { useSopPhoto } from './sopMediaCache.js';

const initialView = { scale: 1, x: 0, y: 0 };
const clamp = (scale) => Math.max(0.5, Math.min(6, scale));
const distance = ([a, b]) => Math.hypot(a.x - b.x, a.y - b.y);

function Viewer({ items, index, sessionId, release, onSelect, onClose, title = '作业指导大图' }) {
    const dialog = useRef(null);
    const previousFocusRef = useRef(null);
    const pointers = useRef(new Map());
    const [view, setView] = useState(initialView);
    const item = items[index];
    const stationImage = useSopPhoto(sessionId ? item : null, sessionId, release);
    useSopPhoto(items[index - 1], sessionId, release);
    useSopPhoto(items[index + 1], sessionId, release);
    const [failed, setFailed] = useState(null);
    const image = sessionId ? stationImage : {
        src: appPath(item.url), error: failed === item.url,
        onError: () => setFailed(item.url), retry: () => setFailed(null),
    };

    useLayoutEffect(() => {
        const node = dialog.current;
        previousFocusRef.current = document.activeElement;
        node.showModal();
        return () => {
            node.close();
            previousFocusRef.current?.focus({ preventScroll: true });
        };
    }, []);
    useLayoutEffect(() => {
        pointers.current.clear();
        setView(initialView);
    }, [index, item.url]);
    useEffect(() => {
        const keydown = (event) => {
            if (event.key === 'Escape') onClose();
            else if (event.key === 'ArrowLeft' && index > 0) onSelect(index - 1);
            else if (event.key === 'ArrowRight' && index + 1 < items.length) onSelect(index + 1);
            else return;
            event.preventDefault();
        };
        window.addEventListener('keydown', keydown);
        return () => window.removeEventListener('keydown', keydown);
    }, [index, items.length, onClose, onSelect]);

    function zoom(factor) {
        setView((prev) => ({ ...prev, scale: clamp(prev.scale * factor) }));
    }
    function move(event) {
        const points = pointers.current;
        const old = points.get(event.pointerId);
        if (!old) return;
        const before = [...points.values()];
        const point = { x: event.clientX, y: event.clientY };
        points.set(event.pointerId, point);
        if (points.size === 2) {
            zoom(distance([...points.values()]) / Math.max(1, distance(before)));
        } else {
            setView((prev) => ({ ...prev, x: prev.x + point.x - old.x, y: prev.y + point.y - old.y }));
        }
    }
    const end = (event) => pointers.current.delete(event.pointerId);

    return <dialog className="st-lightbox" ref={dialog} aria-label={title}
        onCancel={(event) => { event.preventDefault(); onClose(); }}>
        <div className="st-heading">
            <strong>第 {index + 1} / {items.length} 张</strong>
            <button className="mes-button mes-button--secondary" type="button" onClick={onClose}>关闭大图</button>
        </div>
        <div className="st-lightbox-canvas" onWheel={(event) => zoom(event.deltaY < 0 ? 1.2 : 1 / 1.2)}
            onPointerDown={(event) => {
                if (!image.src || image.error || pointers.current.size >= 2) return;
                event.currentTarget.setPointerCapture?.(event.pointerId);
                pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
            }} onPointerMove={move} onPointerUp={end} onPointerCancel={end} onLostPointerCapture={end}>
            {image.error ? <button className="mes-button mes-button--secondary" type="button" onClick={image.retry}>原图加载失败，重试</button>
                : image.src ? <img key={item.url} draggable={false} src={image.src} referrerPolicy="no-referrer"
                    onError={image.onError} alt={item.caption || '作业参考图'}
                    style={{ transform: `translate(${view.x}px, ${view.y}px) scale(${view.scale})` }} />
                    : <span role="status">正在加载原图…</span>}
        </div>
        <p>{item.caption || '作业参考图'}</p>
        <div className="mes-button-row">
            <button className="mes-button mes-button--secondary" type="button" disabled={!index} onClick={() => onSelect(index - 1)}>上一张</button>
            <button className="mes-button mes-button--secondary" type="button" disabled={view.scale <= 0.5} onClick={() => zoom(1 / 1.25)}>缩小</button>
            <button className="mes-button mes-button--secondary" type="button" onClick={() => setView(initialView)}>重置为 100%</button>
            <output>{Math.round(view.scale * 100)}%</output>
            <button className="mes-button mes-button--secondary" type="button" disabled={view.scale >= 6} onClick={() => zoom(1.25)}>放大</button>
            <button className="mes-button mes-button--secondary" type="button" disabled={index === items.length - 1} onClick={() => onSelect(index + 1)}>下一张</button>
        </div>
    </dialog>;
}

export default function SopLightboxModal({ open, ...props }) {
    return open && props.items[props.index] ? <Viewer {...props} /> : null;
}
