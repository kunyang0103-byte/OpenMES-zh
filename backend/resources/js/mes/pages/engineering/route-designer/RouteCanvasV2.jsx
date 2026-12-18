import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    AlertCircle, AlertTriangle, ChevronDown, ClipboardCheck, Copy, FileSpreadsheet,
    GitBranch, Image, Info, Layers, LayoutGrid, MapPin, Maximize2, Minus, Package,
    Plus, Redo2, RotateCcw, SlidersHorizontal, Trash2, Undo2, X,
} from 'lucide-react';
import { ContextMenu, rectFromElement, rectFromPoint } from './RoutePopovers.jsx';
import {
    ACTION_GROUPS, canRouteFailure, resolveActionKind, resolveActionMeta, resolvedBomRows, validNgTargets,
} from './routeCatalog.js';
import { connectionProblem, edgeKey } from '../routeGraphHelper.js';

export const NODE_W = 236;
export const COL_GAP = 285;
const DEFAULT_NODE_H = 138;
const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

export function layoutRouteV2(steps, edges) {
    const ids = steps.map((s) => s.id);
    const deg = Object.fromEntries(ids.map((id) => [id, 0]));
    const level = Object.fromEntries(ids.map((id) => [id, 0]));
    const outgoing = new Map(ids.map((id) => [id, []]));
    for (const edge of edges ?? []) {
        if (outgoing.has(edge.from) && deg[edge.to] !== undefined) {
            outgoing.get(edge.from).push(edge.to);
            deg[edge.to]++;
        }
    }
    const queue = ids.filter((id) => deg[id] === 0);
    const visited = new Set();
    while (queue.length) {
        const curr = queue.shift();
        visited.add(curr);
        for (const next of outgoing.get(curr) ?? []) {
            level[next] = Math.max(level[next], level[curr] + 1);
            if (--deg[next] === 0) queue.push(next);
        }
    }
    const cols = {};
    const sorted = [...steps].sort((a, b) => (a.number ?? 9999) - (b.number ?? 9999));
    for (const s of sorted) {
        const lv = level[s.id] ?? 0;
        (cols[lv] ||= []).push(s);
    }
    const positions = {};
    Object.entries(cols).forEach(([lv, arr]) => {
        const gap = 200;
        const total = (arr.length - 1) * gap;
        arr.forEach((s, i) => {
            positions[s.id] = {
                x: Math.round(40 + Number(lv) * COL_GAP),
                y: Math.round(280 - total / 2 + i * gap),
            };
        });
    });
    return positions;
}

function flowPath(a, b) {
    const dx = Math.max(50, Math.abs(b.x - a.x) / 2);
    return `M${a.x} ${a.y} C${a.x + dx} ${a.y}, ${b.x - dx} ${b.y}, ${b.x} ${b.y}`;
}

function ngPath(a, b, dip) {
    const d = dip ?? Math.max(a.y, b.y) + 60;
    return `M${a.x} ${a.y} C${a.x} ${d}, ${b.x} ${d}, ${b.x} ${b.y}`;
}

function cubicMid(a, c1, c2, b) {
    return {
        x: (a.x + 3 * c1.x + 3 * c2.x + b.x) / 8,
        y: (a.y + 3 * c1.y + 3 * c2.y + b.y) / 8,
    };
}

function reaches(edges, from, to) {
    const seen = new Set([from]);
    const q = [from];
    while (q.length) {
        const n = q.shift();
        if (n === to) return true;
        for (const e of edges) {
            if (e.from === n && !seen.has(e.to)) {
                seen.add(e.to);
                q.push(e.to);
            }
        }
    }
    return false;
}

export default function RouteCanvasV2({
    design,
    data,
    issues = [],
    selectedStepId,
    selectedEdge,
    readOnly,
    canUndo,
    canRedo,
    focusRequest,
    onSelectStep,
    onSelectEdge,
    onMoveStep,
    onConnectEdge,
    onRemoveEdge,
    onSetNgTarget,
    onAddStepAfter,
    onAddBranchStep,
    onAddStandaloneStep,
    onInsertOnEdge,
    onCopyStep,
    onRequestDeleteStep,
    onAutoLayout,
    onOpenExcel,
    onSaveTemplate,
    onDeleteTemplate,
    onUndo,
    onRedo,
    onToast,
    canvasActionsRef,
}) {
    const canvasRef = useRef(null);
    const mmSvgRef = useRef(null);
    const nodeRefs = useRef(new Map());
    const [viewState, setViewState] = useState({ x: 30, y: 20, zoom: 0.85 });
    const viewRef = useRef(viewState);
    viewRef.current = viewState;

    const [spaceDown, setSpaceDown] = useState(false);
    const [panning, setPanning] = useState(false);
    const [animPositions, setAnimPositions] = useState(null);
    const [hideHint, setHideHint] = useState(false);
    const [draggingNode, setDraggingNode] = useState(null); // { id, x, y }
    const [connPreview, setConnPreview] = useState(null); // { sid, kind, end, target, why, clientX, clientY }
    const [menu, setMenu] = useState(null);
    const [nodeHeights, setNodeHeights] = useState({});

    const dragRef = useRef(null);
    const panRef = useRef(null);
    const connRef = useRef(null);
    const mmDragRef = useRef(false);
    const rafAnimRef = useRef(null);
    const layoutAnimRef = useRef(null);
    const fittedOnceRef = useRef(false);

    const steps = design?.steps ?? [];
    const edges = design?.graph?.edges ?? [];
    const catalogMap = useMemo(() => new Map((data?.actions ?? []).map((a) => [a.id, a])), [data?.actions]);
    const bomRows = useMemo(() => resolvedBomRows(design, data), [design, data]);
    const defaultPositions = useMemo(() => layoutRouteV2(steps, edges), [steps, edges]);

    const positions = useMemo(() => {
        const map = {};
        for (const s of steps) {
            const basePos = design?.graph?.positions?.[s.id] ?? defaultPositions[s.id] ?? { x: 40, y: 200 };
            map[s.id] = draggingNode?.id === s.id
                ? { x: draggingNode.x, y: draggingNode.y }
                : animPositions?.[s.id] ?? basePos;
        }
        return map;
    }, [steps, design?.graph?.positions, defaultPositions, draggingNode, animPositions]);
    const positionsRef = useRef(positions);
    positionsRef.current = positions;

    // Measure actual node heights for crisp edge anchor points
    useEffect(() => {
        const next = {};
        let changed = false;
        for (const s of steps) {
            const h = nodeRefs.current.get(s.id)?.offsetHeight || DEFAULT_NODE_H;
            next[s.id] = h;
            if (nodeHeights[s.id] !== h) changed = true;
        }
        if (changed) setNodeHeights(next);
    }, [steps, design?.bom, data?.stations, data?.capabilities]);

    const nodeBox = useCallback((id) => {
        const pos = positions[id] ?? { x: 40, y: 200 };
        const h = nodeRefs.current.get(id)?.offsetHeight || nodeHeights[id] || DEFAULT_NODE_H;
        return { x: pos.x, y: pos.y, w: NODE_W, h };
    }, [positions, nodeHeights]);

    const toStage = useCallback((clientX, clientY) => {
        const rect = canvasRef.current?.getBoundingClientRect() ?? { left: 0, top: 0 };
        const v = viewRef.current;
        return {
            x: (clientX - rect.left - v.x) / v.zoom,
            y: (clientY - rect.top - v.y) / v.zoom,
        };
    }, []);

    const bbox = useCallback(() => {
        if (!steps.length) return { x: 0, y: 0, w: 600, h: 320 };
        const boxes = steps.map((s) => nodeBox(s.id));
        const minX = Math.min(...boxes.map((b) => b.x));
        const minY = Math.min(...boxes.map((b) => b.y));
        const maxX = Math.max(...boxes.map((b) => b.x + b.w));
        const maxY = Math.max(...boxes.map((b) => b.y + b.h));
        return { x: minX, y: minY, w: Math.max(240, maxX - minX), h: Math.max(160, maxY - minY + 70) };
    }, [steps, nodeBox]);

    const animateView = useCallback((tx, ty, tz, animate = true) => {
        cancelAnimationFrame(rafAnimRef.current);
        if (!animate || typeof window === 'undefined' || window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches) {
            setViewState({ x: tx, y: ty, zoom: tz });
            return;
        }
        const from = viewRef.current;
        const t0 = performance.now();
        const dur = 320;
        const tick = (now) => {
            const p = Math.min(1, (now - t0) / dur);
            const e = 1 - Math.pow(1 - p, 3);
            setViewState({
                x: from.x + (tx - from.x) * e,
                y: from.y + (ty - from.y) * e,
                zoom: from.zoom + (tz - from.zoom) * e,
            });
            if (p < 1) rafAnimRef.current = requestAnimationFrame(tick);
        };
        rafAnimRef.current = requestAnimationFrame(tick);
    }, []);

    const fitView = useCallback((animate = true) => {
        const el = canvasRef.current;
        if (!el || !el.clientWidth || !el.clientHeight) return;
        const b = bbox();
        const pad = 64;
        const z = clamp(Math.min((el.clientWidth - pad * 2) / b.w, (el.clientHeight - pad * 2) / b.h, 1.05), 0.3, 1.6);
        const tx = (el.clientWidth - b.w * z) / 2 - b.x * z;
        const ty = (el.clientHeight - b.h * z) / 2 - b.y * z;
        animateView(tx, ty, z, animate);
    }, [bbox, animateView]);

    const centerOn = useCallback((x, y, animate = true) => {
        const el = canvasRef.current;
        if (!el) return;
        const z = viewRef.current.zoom;
        animateView(el.clientWidth / 2 - x * z, el.clientHeight / 2 - y * z, z, animate);
    }, [animateView]);

    const ensureVisible = useCallback((id) => {
        const el = canvasRef.current;
        if (!el || !id || !positions[id]) return;
        const b = nodeBox(id);
        const v = viewRef.current;
        const l = b.x * v.zoom + v.x;
        const r = (b.x + b.w) * v.zoom + v.x;
        const t = b.y * v.zoom + v.y;
        const btm = (b.y + b.h) * v.zoom + v.y;
        if (l < 24 || r > el.clientWidth - 24 || t < 70 || btm > el.clientHeight - 24) {
            centerOn(b.x + b.w / 2, b.y + b.h / 2, true);
        }
    }, [nodeBox, positions, centerOn]);

    const setZoom = useCallback((nextZ, cx, cy) => {
        const el = canvasRef.current;
        const v = viewRef.current;
        const centerX = cx ?? (el?.clientWidth ?? 800) / 2;
        const centerY = cy ?? (el?.clientHeight ?? 600) / 2;
        const nz = clamp(nextZ, 0.3, 1.6);
        const k = nz / v.zoom;
        setViewState({
            x: centerX - (centerX - v.x) * k,
            y: centerY - (centerY - v.y) * k,
            zoom: nz,
        });
    }, []);

    // Cleanup animation frames on unmount
    useEffect(() => () => {
        cancelAnimationFrame(rafAnimRef.current);
        cancelAnimationFrame(layoutAnimRef.current);
    }, []);

    // Expose fitView & triggerLayout to parent via ref
    useEffect(() => {
        if (!canvasActionsRef) return;
        canvasActionsRef.current = {
            fitView,
            triggerAnimatedLayout: () => {
                cancelAnimationFrame(layoutAnimRef.current);
                const fromPos = { ...positionsRef.current };
                const toPos = layoutRouteV2(steps, edges);
                onAutoLayout?.();
                const reduced = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
                if (reduced || !steps.length) {
                    setAnimPositions(null);
                    requestAnimationFrame(() => fitView(true));
                    return;
                }
                const t0 = performance.now();
                const dur = 400;
                const tick = (now) => {
                    const p = Math.min(1, (now - t0) / dur);
                    const e = 1 - Math.pow(1 - p, 3);
                    const frame = {};
                    for (const s of steps) {
                        const a = fromPos[s.id] ?? toPos[s.id] ?? { x: 40, y: 200 };
                        const b = toPos[s.id] ?? a;
                        frame[s.id] = { x: a.x + (b.x - a.x) * e, y: a.y + (b.y - a.y) * e };
                    }
                    setAnimPositions(frame);
                    if (p < 1) {
                        layoutAnimRef.current = requestAnimationFrame(tick);
                    } else {
                        setAnimPositions(null);
                        requestAnimationFrame(() => fitView(true));
                    }
                };
                layoutAnimRef.current = requestAnimationFrame(tick);
            },
        };
    }, [canvasActionsRef, fitView, onAutoLayout, steps, edges]);

    // Toggle .connecting classes on .rd2-studio for port highlight & crosshair cursor
    useEffect(() => {
        const studio = canvasRef.current?.closest?.('.rd2-studio');
        if (!studio) return;
        const kind = connPreview?.kind;
        studio.classList.toggle('connecting', Boolean(kind));
        studio.classList.toggle('connecting-flow', kind === 'out');
        studio.classList.toggle('connecting-ng', kind === 'ng');
        return () => {
            studio.classList.remove('connecting', 'connecting-flow', 'connecting-ng');
        };
    }, [connPreview?.kind]);

    // Smoothly pan selected node into view after drawer slides open (matches prototype 300ms)
    useEffect(() => {
        if (!selectedStepId) return;
        const timer = setTimeout(() => ensureVisible(selectedStepId), 300);
        return () => clearTimeout(timer);
    }, [selectedStepId, ensureVisible]);

    // Initial fitView on first render with steps
    useEffect(() => {
        if (!fittedOnceRef.current && steps.length > 0) {
            fittedOnceRef.current = true;
            const frame = requestAnimationFrame(() => fitView(false));
            return () => cancelAnimationFrame(frame);
        }
    }, [steps.length, fitView]);

    // Respond to focusRequest
    useEffect(() => {
        if (!focusRequest) return;
        const timer = setTimeout(() => {
            if (focusRequest.id) ensureVisible(focusRequest.id);
            else fitView(true);
        }, 260);
        return () => clearTimeout(timer);
    }, [focusRequest, ensureVisible, fitView]);

    // Spacebar pan cursor
    useEffect(() => {
        function onKeyDown(e) {
            const typing = /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName);
            if (!typing && e.code === 'Space') {
                e.preventDefault();
                setSpaceDown(true);
            }
        }
        function onKeyUp(e) {
            if (e.code === 'Space') setSpaceDown(false);
        }
        const onBlur = () => setSpaceDown(false);
        window.addEventListener('keydown', onKeyDown);
        window.addEventListener('keyup', onKeyUp);
        window.addEventListener('blur', onBlur);
        return () => {
            window.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('keyup', onKeyUp);
            window.removeEventListener('blur', onBlur);
        };
    }, []);

    const connWhy = useCallback((fromId, toId, kind) => {
        if (fromId === toId) return '不能连接到自己';
        const fromStep = steps.find((s) => s.id === fromId);
        const toStep = steps.find((s) => s.id === toId);
        if (!fromStep || !toStep) return '目标工序不存在';
        if (kind === 'ng') {
            if (!canRouteFailure(fromStep.actions ?? [], catalogMap)) return '该工序未配置检验或测试动作，无法设置 NG 返修';
            const allowed = validNgTargets(design, fromId, catalogMap);
            return allowed.some((s) => s.id === toId)
                ? ''
                : `NG 只能返回有效上游工序（${toStep.number ?? toStep.id} 不在 ${fromStep.number ?? fromStep.id} 的可返修上游）`;
        }
        const err = connectionProblem(steps, edges, { from: fromId, to: toId });
        if (err) return err;
        if (reaches(edges, fromId, toId)) return `${toStep.number ?? toStep.id} 已在下游，无需重复连线`;
        return '';
    }, [steps, edges, design, catalogMap]);

    // Global mousemove / mouseup for drag, pan, connect, minimap
    useEffect(() => {
        function onMouseMove(e) {
            if (connRef.current) {
                const c = connRef.current;
                if (!c.moved) {
                    if (Math.hypot(e.clientX - c.sx, e.clientY - c.sy) < 5) return;
                    c.moved = true;
                    setMenu(null);
                }
                const p = toStage(e.clientX, e.clientY);
                const hit = document.elementFromPoint?.(e.clientX, e.clientY);
                const nodeEl = hit?.closest?.('.rd2-node');
                let target = null;
                let why = '';
                let end = p;
                if (nodeEl && nodeEl.dataset.id !== c.sid) {
                    target = nodeEl.dataset.id;
                    why = connWhy(c.sid, target, c.kind);
                    if (!why) {
                        const b = nodeBox(target);
                        end = c.kind === 'ng'
                            ? { x: b.x + b.w / 2 + 30, y: b.y + b.h + 4 }
                            : { x: b.x - 4, y: b.y + b.h / 2 };
                    }
                }
                c.target = target;
                c.why = why;
                setConnPreview({ sid: c.sid, kind: c.kind, end, target, why, clientX: e.clientX, clientY: e.clientY });
                return;
            }
            if (dragRef.current) {
                const d = dragRef.current;
                const z = viewRef.current.zoom;
                const dx = (e.clientX - d.sx) / z;
                const dy = (e.clientY - d.sy) / z;
                if (!d.moved && Math.hypot(dx, dy) * z > 4) {
                    d.moved = true;
                }
                if (d.moved) {
                    const nx = Math.round((d.ox + dx) / 5) * 5;
                    const ny = Math.round((d.oy + dy) / 5) * 5;
                    d.nx = nx;
                    d.ny = ny;
                    setDraggingNode({ id: d.id, x: nx, y: ny });
                }
                return;
            }
            if (panRef.current) {
                const p = panRef.current;
                const dx = e.clientX - p.sx;
                const dy = e.clientY - p.sy;
                if (Math.hypot(dx, dy) > 3) p.moved = true;
                setViewState((curr) => ({ ...curr, x: p.vx + dx, y: p.vy + dy }));
                return;
            }
            if (mmDragRef.current && mmSvgRef.current) {
                const svg = mmSvgRef.current;
                const pt = svg.createSVGPoint?.();
                const ctm = svg.getScreenCTM?.();
                if (pt && ctm) {
                    pt.x = e.clientX;
                    pt.y = e.clientY;
                    const mapped = pt.matrixTransform(ctm.inverse());
                    centerOn(mapped.x, mapped.y, false);
                }
            }
        }

        function onMouseUp(e) {
            if (connRef.current) {
                const c = connRef.current;
                connRef.current = null;
                setConnPreview(null);
                if (!c.moved) {
                    if (c.kind === 'out') onAddStepAfter?.(c.sid);
                    else onToast?.('按住红点拖到上游工序，即可设置 NG 返修流向', 'info');
                    return;
                }
                if (c.target) {
                    if (c.why) onToast?.(c.why, 'warn');
                    else if (c.kind === 'out') onConnectEdge?.(c.sid, c.target);
                    else onSetNgTarget?.(c.sid, c.target);
                    return;
                }
                const rect = canvasRef.current?.getBoundingClientRect();
                if (c.kind === 'out' && rect && e.clientX >= rect.left && e.clientX <= rect.right && e.clientY >= rect.top && e.clientY <= rect.bottom) {
                    const p = toStage(e.clientX, e.clientY);
                    onAddBranchStep?.(c.sid, Math.round((p.x - 10) / 5) * 5, Math.round((p.y - 60) / 5) * 5);
                }
                return;
            }
            if (dragRef.current) {
                const d = dragRef.current;
                dragRef.current = null;
                setDraggingNode(null);
                if (d.moved) {
                    onMoveStep?.(d.id, { x: d.nx, y: d.ny });
                } else {
                    onSelectEdge?.(null);
                    onSelectStep?.(d.id);
                }
                return;
            }
            if (panRef.current) {
                const p = panRef.current;
                panRef.current = null;
                setPanning(false);
                if (!p.moved) {
                    if (selectedEdge) onSelectEdge?.(null);
                }
                return;
            }
            if (mmDragRef.current) {
                mmDragRef.current = false;
            }
        }

        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup', onMouseUp);
        return () => {
            document.removeEventListener('mousemove', onMouseMove);
            document.removeEventListener('mouseup', onMouseUp);
        };
    }, [toStage, connWhy, nodeBox, centerOn, onAddStepAfter, onConnectEdge, onSetNgTarget, onAddBranchStep, onMoveStep, onSelectEdge, onSelectStep, onToast, selectedEdge]);

    // Wheel zoom / shift horizontal pan
    useEffect(() => {
        const el = canvasRef.current;
        if (!el) return;
        function onWheel(e) {
            e.preventDefault();
            const rect = el.getBoundingClientRect();
            if (e.shiftKey) {
                setViewState((curr) => ({ ...curr, x: curr.x - (e.deltaY || e.deltaX) }));
                return;
            }
            setZoom(viewRef.current.zoom * Math.exp(-e.deltaY * 0.0018), e.clientX - rect.left, e.clientY - rect.top);
        }
        el.addEventListener('wheel', onWheel, { passive: false });
        return () => el.removeEventListener('wheel', onWheel);
    }, [setZoom]);

    const nameOf = (rows, id) => rows?.find((r) => Number(r.id) === Number(id))?.name ?? `#${id}`;
    const stepById = useMemo(() => new Map(steps.map((s) => [s.id, s])), [steps]);

    const defaultAnchor = useCallback(() => {
        if (!steps.length) return null;
        const sorted = [...steps].sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
        const sinks = sorted.filter((s) => !edges.some((e) => e.from === s.id));
        const pack = sinks.find((s) => (s.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === 'pack_to_stock'));
        const pre = pack ? edges.find((e) => e.to === pack.id)?.from : null;
        return pre || sorted.at(-1)?.id || null;
    }, [steps, edges, catalogMap]);

    function handleCanvasMouseDown(e) {
        const onItem = e.target.closest?.('.rd2-node, .rd2-port, .rd2-edge-hit, .rd2-edge-tools');
        if (e.button === 1 || (e.button === 0 && (spaceDown || !onItem))) {
            e.preventDefault();
            panRef.current = { sx: e.clientX, sy: e.clientY, vx: viewRef.current.x, vy: viewRef.current.y, moved: false };
            setPanning(true);
            setMenu(null);
        }
    }

    function handleCanvasContextMenu(e) {
        if (e.target.closest?.('.rd2-node, .rd2-edge-hit, .rd2-edge-tools')) return;
        e.preventDefault();
        const p = toStage(e.clientX, e.clientY);
        setMenu({
            anchorRect: rectFromPoint(e.clientX, e.clientY),
            items: [
                ...(!readOnly ? [{
                    t: '在此处新建工序', Icon: Plus,
                    onClick: () => onAddStandaloneStep?.(Math.round((p.x - NODE_W / 2) / 5) * 5, Math.round((p.y - 50) / 5) * 5),
                }, '-'] : []),
                ...(!readOnly ? [{
                    t: '自动排布', Icon: LayoutGrid,
                    onClick: () => canvasActionsRef?.current?.triggerAnimatedLayout?.(),
                }] : []),
                { t: '适应画布', Icon: Maximize2, r: 'Ctrl 0', onClick: () => fitView(true) },
            ],
        });
    }

    function openTemplateMenu(el) {
        const base = selectedStepId || defaultAnchor();
        const baseStep = base ? stepById.get(base) : null;
        const templates = data?.operation_templates ?? [];
        setMenu({
            anchorRect: rectFromElement(el),
            width: 260,
            items: [
                { label: baseStep ? `插入到工序 ${baseStep.number ?? baseStep.id} 之后` : '插入工序模板' },
                ...(templates.length === 0 ? [{ label: '暂无可复用工序模板（可在工序菜单中保存）' }] : templates.map((tpl) => ({
                    t: tpl.name,
                    Icon: Layers,
                    onClick: () => onAddStepAfter?.(base, tpl),
                    extraAction: !readOnly ? {
                        Icon: Trash2,
                        title: `删除工序模板「${tpl.name}」`,
                        ariaLabel: `删除工序模板 ${tpl.name}`,
                        onClick: () => onDeleteTemplate?.(tpl),
                    } : null,
                }))),
            ],
        });
    }

    function openNodeMenu(e, s) {
        e.preventDefault();
        e.stopPropagation();
        const pos = positions[s.id] ?? { x: 40, y: 200 };
        setMenu({
            anchorRect: rectFromPoint(e.clientX, e.clientY),
            items: [
                { label: `工序 ${s.number ?? '—'} · ${s.name || '未命名工序'}` },
                { t: '打开编辑', Icon: SlidersHorizontal, onClick: () => onSelectStep?.(s.id) },
                ...(!readOnly ? [
                    { t: '在其后串行插入工序', Icon: Plus, onClick: () => onAddStepAfter?.(s.id) },
                    { t: '拉出并行分支', Icon: GitBranch, onClick: () => onAddBranchStep?.(s.id, pos.x + COL_GAP, pos.y + 200) },
                    { t: '复制此工序', Icon: Copy, onClick: () => onCopyStep?.(s.id) },
                    { t: '保存为工序模板', Icon: Layers, disabled: !(s.actions?.length) || !s.name?.trim(), onClick: () => onSaveTemplate?.(s) },
                    ...(s.failure_routing?.mode === 'route_back' && s.failure_routing?.target_step_id ? [{
                        t: '取消 NG 返修流向', Icon: RotateCcw,
                        onClick: () => onSetNgTarget?.(s.id, null),
                    }] : []),
                    '-',
                    { t: '删除工序', Icon: Trash2, danger: true, r: 'Delete', onClick: () => onRequestDeleteStep?.(s.id) },
                ] : []),
            ],
        });
    }

    function openEdgeMenu(e, type, f, t) {
        e.preventDefault();
        e.stopPropagation();
        if (readOnly) return;
        onSelectEdge?.({ type, f, t });
        const F = stepById.get(f);
        const T = stepById.get(t);
        setMenu({
            anchorRect: rectFromPoint(e.clientX, e.clientY),
            items: type === 'flow' ? [
                { label: `连线 ${F?.number ?? f} → ${T?.number ?? t}` },
                { t: '在中间插入工序', Icon: Plus, onClick: () => onInsertOnEdge?.(f, t) },
                '-',
                { t: '删除连线', Icon: Trash2, danger: true, r: 'Delete', onClick: () => onRemoveEdge?.(f, t) },
            ] : [
                { label: `NG：${F?.number ?? f} → ${T?.number ?? t}` },
                { t: '取消返修流向', Icon: Trash2, danger: true, onClick: () => onSetNgTarget?.(f, null) },
            ],
        });
    }

    // Minimap viewBox calculation
    const minimap = useMemo(() => {
        const el = canvasRef.current;
        const vw = (el?.clientWidth || 960) / viewState.zoom;
        const vh = (el?.clientHeight || 560) / viewState.zoom;
        const vp = { x: -viewState.x / viewState.zoom, y: -viewState.y / viewState.zoom, w: vw, h: vh };
        const b = bbox();
        const x0 = Math.min(b.x, vp.x) - 40;
        const y0 = Math.min(b.y, vp.y) - 40;
        const x1 = Math.max(b.x + b.w, vp.x + vp.w) + 40;
        const y1 = Math.max(b.y + b.h, vp.y + vp.h) + 40;
        const sw = Math.max(2, (x1 - x0) / 120);
        return { vp, x0, y0, w: Math.max(100, x1 - x0), h: Math.max(100, y1 - y0), sw };
    }, [viewState, bbox]);

    // Selected edge toolbar position
    const edgeToolsData = useMemo(() => {
        if (!selectedEdge || readOnly) return null;
        if (selectedEdge.type === 'flow') {
            const F = stepById.get(selectedEdge.f);
            const T = stepById.get(selectedEdge.t);
            if (!F || !T) return null;
            const A0 = nodeBox(F.id);
            const B0 = nodeBox(T.id);
            const a = { x: A0.x + A0.w, y: A0.y + A0.h / 2 };
            const b = { x: B0.x - 4, y: B0.y + B0.h / 2 };
            const dx = Math.max(50, Math.abs(b.x - a.x) / 2);
            const m = cubicMid(a, { x: a.x + dx, y: a.y }, { x: b.x - dx, y: b.y }, b);
            return { type: 'flow', f: F, t: T, x: m.x, y: m.y };
        }
        const F = stepById.get(selectedEdge.f);
        const T = stepById.get(F?.failure_routing?.target_step_id);
        if (!F || !T) return null;
        const A0 = nodeBox(F.id);
        const B0 = nodeBox(T.id);
        const a = { x: A0.x + A0.w / 2, y: A0.y + A0.h };
        const b = { x: B0.x + B0.w / 2 + 30, y: B0.y + B0.h + 4 };
        const dip = Math.max(a.y, b.y) + 56;
        const m = cubicMid(a, { x: a.x, y: dip }, { x: b.x, y: dip }, b);
        return { type: 'ng', f: F, t: T, x: m.x, y: m.y + 26 };
    }, [selectedEdge, readOnly, stepById, nodeBox]);

    const drawerOpen = Boolean(selectedStepId);

    // Temp connecting SVG path
    const tempEdgePath = useMemo(() => {
        if (!connPreview) return null;
        const a = nodeBox(connPreview.sid);
        const start = connPreview.kind === 'ng'
            ? { x: a.x + a.w / 2, y: a.y + a.h }
            : { x: a.x + a.w, y: a.y + a.h / 2 };
        return connPreview.kind === 'ng' ? ngPath(start, connPreview.end) : flowPath(start, connPreview.end);
    }, [connPreview, nodeBox]);

    return (
        <>
            <div
                ref={canvasRef}
                className={`rd2-canvas ${panning ? 'panning' : ''} ${spaceDown ? 'space' : ''} ${drawerOpen ? 'with-drawer' : ''}`}
                aria-label="工艺路线画布"
                style={{
                    backgroundSize: `${22 * viewState.zoom}px ${22 * viewState.zoom}px`,
                    backgroundPosition: `${viewState.x}px ${viewState.y}px`,
                }}
                onMouseDown={handleCanvasMouseDown}
                onContextMenu={handleCanvasContextMenu}
            >
                <div
                    className="rd2-stage"
                    style={{
                        transform: `translate(${viewState.x}px, ${viewState.y}px) scale(${viewState.zoom})`,
                        '--inv': 1 / viewState.zoom,
                    }}
                >
                    {/* Edges SVG */}
                    <svg className="rd2-edges">
                        <defs>
                            {[
                                ['rd2-arw', '#a3acb9', 1.6],
                                ['rd2-arwH', '#0d9488', 1.8],
                                ['rd2-arwN', '#f97066', 1.6],
                                ['rd2-arwS', '#0d9488', 2],
                                ['rd2-arwNS', '#d92d20', 2],
                            ].map(([id, col, w]) => (
                                <marker key={id} id={id} viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
                                    <path d="M1 1.5 9 5 1 8.5" fill="none" stroke={col} strokeWidth={w} strokeLinecap="round" strokeLinejoin="round" />
                                </marker>
                            ))}
                        </defs>
                        {edges.map((edge) => {
                            if (!stepById.has(edge.from) || !stepById.has(edge.to)) return null;
                            const A0 = nodeBox(edge.from);
                            const B0 = nodeBox(edge.to);
                            const a = { x: A0.x + A0.w, y: A0.y + A0.h / 2 };
                            const b = { x: B0.x - 4, y: B0.y + B0.h / 2 };
                            const isSel = selectedEdge?.type === 'flow' && selectedEdge.f === edge.from && selectedEdge.t === edge.to;
                            const isHl = selectedStepId && (selectedStepId === edge.from || selectedStepId === edge.to);
                            const d = flowPath(a, b);
                            return (
                                <g key={edgeKey(edge)} className="rd2-eg">
                                    <path
                                        className={`rd2-edge ${isSel ? 'sel' : isHl ? 'hl' : ''}`}
                                        d={d}
                                        markerEnd={`url(#${isSel ? 'rd2-arwS' : isHl ? 'rd2-arwH' : 'rd2-arw'})`}
                                    />
                                    <path
                                        className="rd2-edge-hit"
                                        d={d}
                                        aria-label={`${edge.from} → ${edge.to}`}
                                        onMouseDown={(e) => {
                                            if (e.button !== 0 || spaceDown) return;
                                            e.stopPropagation();
                                            if (!readOnly) onSelectEdge?.({ type: 'flow', f: edge.from, t: edge.to });
                                        }}
                                        onContextMenu={(e) => openEdgeMenu(e, 'flow', edge.from, edge.to)}
                                    />
                                </g>
                            );
                        })}
                        {steps
                            .filter((s) => s.failure_routing?.mode === 'route_back' && s.failure_routing?.target_step_id && stepById.has(s.failure_routing.target_step_id))
                            .map((s, k) => {
                                const targetId = s.failure_routing.target_step_id;
                                const A0 = nodeBox(s.id);
                                const B0 = nodeBox(targetId);
                                const a = { x: A0.x + A0.w / 2, y: A0.y + A0.h };
                                const b = { x: B0.x + B0.w / 2 + 30, y: B0.y + B0.h + 4 };
                                const dip = Math.max(a.y, b.y) + 56 + (k % 2) * 34;
                                const isSel = selectedEdge?.type === 'ng' && selectedEdge.f === s.id;
                                const d = ngPath(a, b, dip);
                                const m = cubicMid(a, { x: a.x, y: dip }, { x: b.x, y: dip }, b);
                                return (
                                    <g key={`ng:${s.id}->${targetId}`} className="rd2-eg">
                                        <path
                                            className={`rd2-edge ng ${isSel ? 'sel' : ''}`}
                                            d={d}
                                            markerEnd={`url(#${isSel ? 'rd2-arwNS' : 'rd2-arwN'})`}
                                        />
                                        <path
                                            className="rd2-edge-hit"
                                            d={d}
                                            aria-label={`${s.id} NG回退 → ${targetId}`}
                                            onMouseDown={(e) => {
                                                if (e.button !== 0 || spaceDown) return;
                                                e.stopPropagation();
                                                if (!readOnly) onSelectEdge?.({ type: 'ng', f: s.id, t: targetId });
                                            }}
                                            onContextMenu={(e) => openEdgeMenu(e, 'ng', s.id, targetId)}
                                        />
                                        <rect className="rd2-edge-label-bg" x={m.x - 34} y={m.y - 10} width="68" height="20" rx="10" />
                                        <text className="rd2-edge-label" x={m.x} y={m.y + 4} textAnchor="middle">NG 返修</text>
                                    </g>
                                );
                            })}
                    </svg>

                    {/* Nodes */}
                    {steps.map((s) => {
                        const pos = positions[s.id] ?? { x: 40, y: 200 };
                        const isSel = selectedStepId === s.id;
                        const isDragging = draggingNode?.id === s.id;
                        const isDropOk = connPreview?.target === s.id && !connPreview?.why;
                        const isDropBad = connPreview?.target === s.id && Boolean(connPreview?.why);
                        const stepIss = issues.filter((it) => it.go?.step === s.id);
                        const errCount = stepIss.filter((it) => it.lv === 'err').length;
                        const warnCount = stepIss.filter((it) => it.lv === 'warn').length;
                        const frozen = data?.published?.steps?.find((x) => x.id === s.id);
                        const acts = frozen?.actions ?? s.actions ?? [];
                        const inspCount = acts.reduce((acc, a) => {
                            const kind = resolveActionKind(a, catalogMap, frozen);
                            if (kind !== 'inspection_sheet') return acc;
                            const params = frozen?.actions?.find((x) => x.id === a.id)?.parameters
                                ?? { ...catalogMap.get(a.action_version_id)?.parameters, ...a.parameters };
                            return acc + (params.items?.length ?? 0);
                        }, 0);
                        const matCount = bomRows.filter((b) => b.stepId === s.id).length;
                        const preIssueCount = bomRows.filter((b) => b.issueStepId === s.id && b.stepId && b.stepId !== s.id).length;
                        const mediaCount = (s.sop_media_ids ?? []).length;
                        const inCnt = edges.filter((e) => e.to === s.id).length;
                        const outCnt = edges.filter((e) => e.from === s.id).length;
                        const binding = s.capability_id
                            ? `能力 · ${nameOf(data?.capabilities, s.capability_id)}`
                            : s.station_id ? `工位 · ${nameOf(data?.stations, s.station_id)}` : '';
                        const supportsNg = canRouteFailure(acts, catalogMap);

                        return (
                            <article
                                key={s.id}
                                ref={(el) => {
                                    if (el) nodeRefs.current.set(s.id, el);
                                    else nodeRefs.current.delete(s.id);
                                }}
                                data-id={s.id}
                                data-node={s.id}
                                aria-label={`工序 ${s.name || s.id}`}
                                className={`rd2-node rd-node ${s.stage === 'offline' ? 'offline' : ''} ${isSel ? 'sel rd-node--selected' : ''} ${errCount ? 'invalid rd-node--invalid' : ''} ${isDragging ? 'dragging' : ''} ${isDropOk ? 'drop-ok' : ''} ${isDropBad ? 'drop-bad' : ''}`}
                                style={{ left: pos.x, top: pos.y }}
                                onMouseDown={(e) => {
                                    if (e.button !== 0 || spaceDown) return;
                                    e.stopPropagation();
                                    if (readOnly) {
                                        onSelectEdge?.(null);
                                        onSelectStep?.(s.id);
                                        return;
                                    }
                                    dragRef.current = { id: s.id, sx: e.clientX, sy: e.clientY, ox: pos.x, oy: pos.y, nx: pos.x, ny: pos.y, moved: false };
                                }}
                                onClick={(e) => {
                                    // Direct click support for keyboard/programmatic clicks in tests
                                    if (e.detail === 0) {
                                        e.stopPropagation();
                                        onSelectEdge?.(null);
                                        onSelectStep?.(s.id);
                                    }
                                }}
                                onContextMenu={(e) => openNodeMenu(e, s)}
                            >
                                {(inCnt > 1 || outCnt > 1 || (s.min_operators ?? 1) > 1 || (s.required_certifications?.length ?? 0) > 0) && (
                                    <div className="rd2-n-tags">
                                        {inCnt > 1 && (
                                            <span className="rd2-n-tag mer" title={s.join_mode === 'any' ? '任一上游完工即可开工' : `${inCnt} 道上游全部完工后才能开工`}>
                                                <GitBranch size={10} />汇合 {inCnt}{s.join_mode === 'any' ? '(OR)' : ''}
                                            </span>
                                        )}
                                        {outCnt > 1 && (
                                            <span className="rd2-n-tag par" title={`完工后 ${outCnt} 道下游同时开工`}>
                                                <GitBranch size={10} />并行 {outCnt} 路
                                            </span>
                                        )}
                                        {(s.min_operators ?? 1) > 1 && (
                                            <span className="rd2-n-tag safe">≥{s.min_operators}人协同</span>
                                        )}
                                        {(s.required_certifications?.length ?? 0) > 0 && (
                                            <span className="rd2-n-tag safe">持证({s.required_certifications.length})</span>
                                        )}
                                    </div>
                                )}
                                <div className="rd2-n-top">
                                    <span className="rd2-n-no">{s.number ?? '—'}</span>
                                    <span className="rd2-n-station">
                                        {binding
                                            ? <><MapPin size={11} style={{ flex: 'none' }} />{binding}</>
                                            : <span style={{ color: 'var(--rd-red)', fontWeight: 600 }}>未选工位</span>}
                                    </span>
                                    <span className="rd2-n-flag">
                                        {errCount > 0 ? (
                                            <span className="f err" title={stepIss.filter((x) => x.lv === 'err').map((x) => x.t).join('\n')}>
                                                <AlertCircle size={12} />
                                            </span>
                                        ) : warnCount > 0 ? (
                                            <span className="f warn" title={stepIss.map((x) => x.t).join('\n')}>
                                                <AlertTriangle size={12} />
                                            </span>
                                        ) : null}
                                    </span>
                                </div>
                                <h3>{s.name || '未命名工序'}</h3>
                                <div className="rd2-n-acts">
                                    {acts.length === 0 ? (
                                        <span className="rd2-faint" style={{ fontSize: 11.5 }}>尚未配置动作</span>
                                    ) : acts.map((a, idx) => {
                                        const kind = resolveActionKind(a, catalogMap, frozen);
                                        const meta = resolveActionMeta(kind);
                                        const grp = ACTION_GROUPS[meta.g] ?? ACTION_GROUPS.flow;
                                        const Icon = meta.Icon;
                                        return (
                                            <React.Fragment key={a.id ?? idx}>
                                                {idx > 0 && <span className="rd2-n-act-sep" />}
                                                <span className={`rd2-n-act ${grp.color}`} title={meta.name}>
                                                    <Icon size={12} />
                                                </span>
                                            </React.Fragment>
                                        );
                                    })}
                                </div>
                                <div className="rd2-n-foot">
                                    <span title="本工序安装物料"><Package size={12} />{matCount}</span>
                                    {preIssueCount > 0 && <span className="rd2-badge rd2-b-amber" title="本工序提前领料（供后续工序绑码）">提前领{preIssueCount}</span>}
                                    {inspCount > 0 && <span title="检验项"><ClipboardCheck size={12} />{inspCount}</span>}
                                    <span title="SOP 图片"><Image size={12} />{mediaCount}</span>
                                    {s.stage === 'offline'
                                        ? <span className="tag-off">线下预装</span>
                                        : s.responsible ? <span className="tag-role" title={`责任岗位：${s.responsible}`}>{s.responsible}</span> : null}
                                </div>
                                <span className="rd2-port in" />
                                {!readOnly && (
                                    <button
                                        type="button"
                                        className="rd2-port out"
                                        aria-label={`从 ${s.name || s.id} 连线或插入工序`}
                                        title={'拖到其他工序：连线（可连多条形成并行）\n拖到空白处：拉出新分支工序\n单击：在其后串行插入工序'}
                                        onMouseDown={(e) => {
                                            if (e.button !== 0 || spaceDown) return;
                                            e.stopPropagation();
                                            e.preventDefault();
                                            connRef.current = { sid: s.id, kind: 'out', sx: e.clientX, sy: e.clientY, moved: false, target: null, why: '' };
                                        }}
                                    >
                                        <Plus size={12} strokeWidth={2.6} />
                                    </button>
                                )}
                                {!readOnly && supportsNg && (
                                    <button
                                        type="button"
                                        className="rd2-port ng"
                                        aria-label={`设置 ${s.name || s.id} 的 NG 返修流向`}
                                        title="拖到上游工序：设置 NG 返修流向"
                                        onMouseDown={(e) => {
                                            if (e.button !== 0 || spaceDown) return;
                                            e.stopPropagation();
                                            e.preventDefault();
                                            connRef.current = { sid: s.id, kind: 'ng', sx: e.clientX, sy: e.clientY, moved: false, target: null, why: '' };
                                        }}
                                    />
                                )}
                            </article>
                        );
                    })}

                    {/* Temporary connecting wire */}
                    {tempEdgePath && (
                        <svg className="rd2-edges">
                            <path className={`rd2-edge temp ${connPreview.kind === 'ng' ? 'ng' : ''}`} d={tempEdgePath} />
                        </svg>
                    )}

                    {/* Selected edge floating action bar */}
                    {edgeToolsData && (
                        <div
                            className="rd2-edge-tools"
                            style={{ left: edgeToolsData.x, top: edgeToolsData.y }}
                            onMouseDown={(e) => e.stopPropagation()}
                        >
                            {edgeToolsData.type === 'flow' ? (
                                <>
                                    <span className="rd2-et-label">{edgeToolsData.f.number ?? edgeToolsData.f.id} → {edgeToolsData.t.number ?? edgeToolsData.t.id}</span>
                                    <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => onInsertOnEdge?.(edgeToolsData.f.id, edgeToolsData.t.id)}>
                                        <Plus size={12} />插入工序
                                    </button>
                                    <button type="button" className="rd2-btn rd2-btn-danger-ghost rd2-btn-xs" onClick={() => onRemoveEdge?.(edgeToolsData.f.id, edgeToolsData.t.id)}>
                                        <Trash2 size={12} />删除连线
                                    </button>
                                </>
                            ) : (
                                <>
                                    <span className="rd2-et-label">NG：{edgeToolsData.f.number ?? edgeToolsData.f.id} → {edgeToolsData.t.number ?? edgeToolsData.t.id}</span>
                                    <button type="button" className="rd2-btn rd2-btn-danger-ghost rd2-btn-xs" onClick={() => onSetNgTarget?.(edgeToolsData.f.id, null)}>
                                        <Trash2 size={12} />取消返修流向
                                    </button>
                                </>
                            )}
                        </div>
                    )}
                </div>

                {/* Empty canvas prompt */}
                {steps.length === 0 && (
                    <div className="rd2-canvas-empty">
                        <div className="rd2-canvas-empty-card">
                            <div style={{ fontWeight: 700, fontSize: 15, marginBottom: 6 }}>画布暂无工序</div>
                            <div className="rd2-muted" style={{ fontSize: 12.5, marginBottom: 14 }}>
                                {readOnly ? '该只读快照不包含任何工序。' : '点击下方按钮创建第一道工序，或从顶部「更多」套用行业工艺蓝图。'}
                            </div>
                            {!readOnly && (
                                <button type="button" className="rd2-btn rd2-btn-primary" onClick={() => onAddStepAfter?.(null)}>
                                    <Plus size={15} />新增第一道工序
                                </button>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* Top-left floating toolbar */}
            <div className="rd2-float rd2-toolbar">
                {!readOnly && (
                    <>
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-soft rd2-btn-sm"
                            disabled={steps.length >= 60}
                            onClick={() => onAddStepAfter?.(selectedStepId || defaultAnchor())}
                        >
                            <Plus size={14} />新增工序
                        </button>
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-ghost rd2-btn-sm"
                            disabled={steps.length >= 60}
                            onClick={(e) => openTemplateMenu(e.currentTarget)}
                        >
                            <Layers size={14} />工序模板<ChevronDown size={12} />
                        </button>
                        <div className="rd2-divider-v" />
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-ghost rd2-btn-sm"
                            disabled={!steps.length}
                            onClick={() => canvasActionsRef?.current?.triggerAnimatedLayout?.()}
                        >
                            <LayoutGrid size={14} />自动排布
                        </button>
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-ghost rd2-btn-sm"
                            onClick={onOpenExcel}
                        >
                            <FileSpreadsheet size={14} />导入 Excel
                        </button>
                        <div className="rd2-divider-v" />
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-ghost rd2-btn-sm rd2-btn-icon"
                            title={canUndo ? '撤销（Ctrl Z）' : '没有可撤销的修改'}
                            aria-label="撤销"
                            disabled={!canUndo}
                            onClick={onUndo}
                        >
                            <Undo2 size={14} />
                        </button>
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-ghost rd2-btn-sm rd2-btn-icon"
                            title={canRedo ? '重做（Ctrl Y）' : '没有可重做的修改'}
                            aria-label="重做"
                            disabled={!canRedo}
                            onClick={onRedo}
                        >
                            <Redo2 size={14} />
                        </button>
                    </>
                )}
                {readOnly && (
                    <span className="rd2-muted" style={{ fontSize: 12, padding: '0 8px' }}>只读模式 · 可拖动平移与点击查看工序详情</span>
                )}
            </div>

            {/* Top-right legend */}
            {!drawerOpen && (
                <div className="rd2-float rd2-legend">
                    <span><i style={{ background: '#0d1526' }} />在线工序</span>
                    <span><i style={{ background: '#475467' }} />线下预装</span>
                    <span><svg width="22" height="8"><path d="M1 4h20" stroke="#a3acb9" strokeWidth="1.8" /></svg>流转</span>
                    <span><svg width="22" height="8"><path d="M1 4h20" stroke="#f97066" strokeWidth="1.6" strokeDasharray="4 3" /></svg>NG 返修</span>
                </div>
            )}

            {/* Bottom-left zoom bar */}
            <div className="rd2-float rd2-zoombar">
                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm" onClick={() => setZoom(viewState.zoom / 1.2)} title="缩小" aria-label="缩小">
                    <Minus size={14} />
                </button>
                <button type="button" className="z rd2-btn rd2-btn-ghost rd2-btn-sm" onClick={() => setZoom(1)} title="重置为 100%">
                    {Math.round(viewState.zoom * 100)}%
                </button>
                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm" onClick={() => setZoom(viewState.zoom * 1.2)} title="放大" aria-label="放大">
                    <Plus size={14} />
                </button>
                <div className="rd2-divider-v" />
                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm" onClick={() => fitView(true)} title="适应画布（Ctrl 0）" aria-label="适应画布">
                    <Maximize2 size={14} />
                </button>
            </div>

            {/* Bottom-center dismissible hint */}
            {!hideHint && !drawerOpen && !readOnly && (
                <div className="rd2-float rd2-canvas-hint">
                    <Info size={14} style={{ flex: 'none' }} />
                    <span>
                        <b>拖空白处</b>平移 · <b>滚轮</b>缩放 · 拖工序右侧 <span className="rd2-hint-port"><Plus size={10} strokeWidth={3} /></span> 到另一工序即<b>连线</b>（连出多条 = 并行，多条连入 = 汇合）· <b>点击连线</b>可插入工序或删除
                    </span>
                    <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" title="不再显示" aria-label="关闭提示" onClick={() => setHideHint(true)}>
                        <X size={12} />
                    </button>
                </div>
            )}

            {/* Bottom-right interactive minimap */}
            {steps.length > 0 && (
                <div className={`rd2-float rd2-minimap ${drawerOpen ? 'rd2-with-drawer-shift' : ''}`}>
                    <div className="mm-h"><span>导航 · 可拖动</span><span>{steps.length} 道工序</span></div>
                    <svg
                        ref={mmSvgRef}
                        viewBox={`${minimap.x0} ${minimap.y0} ${minimap.w} ${minimap.h}`}
                        preserveAspectRatio="xMidYMid meet"
                        onMouseDown={(e) => {
                            e.preventDefault();
                            mmDragRef.current = true;
                            const svg = mmSvgRef.current;
                            const pt = svg?.createSVGPoint?.();
                            const ctm = svg?.getScreenCTM?.();
                            if (pt && ctm) {
                                pt.x = e.clientX;
                                pt.y = e.clientY;
                                const mapped = pt.matrixTransform(ctm.inverse());
                                centerOn(mapped.x, mapped.y, false);
                            }
                        }}
                    >
                        {edges.map((edge) => {
                            if (!stepById.has(edge.from) || !stepById.has(edge.to)) return null;
                            const a = nodeBox(edge.from);
                            const b = nodeBox(edge.to);
                            return <line key={edgeKey(edge)} x1={a.x + a.w} y1={a.y + a.h / 2} x2={b.x} y2={b.y + b.h / 2} stroke="#c3c9d3" strokeWidth={minimap.sw} />;
                        })}
                        {steps.map((s) => {
                            const b = nodeBox(s.id);
                            return (
                                <rect
                                    key={s.id}
                                    x={b.x}
                                    y={b.y}
                                    width={NODE_W}
                                    height={b.h}
                                    rx={18}
                                    fill={selectedStepId === s.id ? '#0d9488' : s.stage === 'offline' ? '#98a2b3' : '#344054'}
                                    opacity={selectedStepId === s.id ? 1 : 0.8}
                                />
                            );
                        })}
                        <rect
                            x={minimap.vp.x}
                            y={minimap.vp.y}
                            width={minimap.vp.w}
                            height={minimap.vp.h}
                            rx={minimap.sw * 3}
                            fill="rgba(13,148,136,.08)"
                            stroke="#0d9488"
                            strokeWidth={minimap.sw * 1.4}
                        />
                    </svg>
                </div>
            )}

            {/* Live connecting cursor tooltip */}
            {connPreview && (
                <div
                    className={`rd2-conn-tip ${connPreview.why ? 'bad' : ''}`}
                    style={{ left: connPreview.clientX, top: connPreview.clientY }}
                >
                    {connPreview.why
                        || (connPreview.target
                            ? (connPreview.kind === 'ng'
                                ? `NG 返回 ${stepById.get(connPreview.target)?.number ?? connPreview.target}`
                                : `连到 ${stepById.get(connPreview.target)?.number ?? ''} ${stepById.get(connPreview.target)?.name ?? connPreview.target}`)
                            : (connPreview.kind === 'ng' ? '拖到上游工序' : '松开：新建分支工序'))}
                </div>
            )}

            {/* Context menu */}
            {menu && (
                <ContextMenu
                    anchorRect={menu.anchorRect}
                    width={menu.width}
                    items={menu.items}
                    onClose={() => setMenu(null)}
                />
            )}
        </>
    );
}
