import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Background, Controls, Handle, MarkerType, MiniMap, Position, ReactFlow, useNodesState } from '@xyflow/react';
import { graphlib, layout } from '@dagrejs/dagre';
import { Box, ClipboardCheck, GitFork, PackageCheck, ScanLine, ShieldCheck, Timer } from 'lucide-react';
import '@xyflow/react/dist/style.css';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import { edgeKey } from './routeGraphHelper.js';

const nodeWidth = 234;
const nodeHeight = 136;
export const routePaletteType = 'application/x-mes-route-step';

export function layoutRoute(steps, edges) {
    const graph = new graphlib.Graph().setGraph({ rankdir: 'LR', ranksep: 90, nodesep: 38, marginx: 28, marginy: 28 });
    graph.setDefaultEdgeLabel(() => ({}));
    steps.forEach(({ id }) => graph.setNode(id, { width: nodeWidth, height: nodeHeight }));
    edges.forEach(({ from, to }) => graph.setEdge(from, to));
    layout(graph);
    return Object.fromEntries(steps.map(({ id }) => {
        const { x, y } = graph.node(id);
        return [id, { x: x - nodeWidth / 2, y: y - nodeHeight / 2 }];
    }));
}

function StepNode({ data, selected }) {
    const { step, binding, parallel, badges, counters, problems } = data;
    return <article className={'rd-node' + (selected ? ' rd-node--selected' : '') + (problems.length ? ' rd-node--invalid' : '')}
        style={{ width: nodeWidth, minHeight: nodeHeight }} title={problems.join('\n')}>
        <Handle type="target" position={Position.Left} />
        <div className="rd-node-meta"><strong>{String(step.number ?? '—').padStart(2, '0')}</strong><span>{step.id}</span></div>
        <h3>{step.name || '未命名工序'}</h3>
        <div className="rd-node-pills">
            <span className="rd-pill">{binding}</span>
            {parallel && <span className="rd-pill rd-pill--teal"><GitFork size={12} />{parallel}</span>}
            {badges.map(([label, tone]) => <span key={label} className={'rd-pill' + (tone ? ` rd-pill--${tone}` : '')}>{label}</span>)}
        </div>
        <div className="rd-node-counters">{counters.map(([Icon, label]) => <span key={label}><Icon size={13} />{label}</span>)}</div>
        <Handle type="source" position={Position.Right} />
    </article>;
}

const nodeTypes = { step: StepNode };
const ariaLabelConfig = { 'controls.ariaLabel': '画布视图控制', 'minimap.ariaLabel': '工艺路线缩略图' };
const nameOf = (rows, id) => rows?.find((row) => row.id === id)?.name ?? '#' + id;

export default function RouteFlowCanvas({
    design, data, problems, selected, focusRequest, readOnly, onSelect, onMove, onConnect, onRemoveEdge, onInsert,
}) {
    const flow = useRef(null);
    const canvas = useRef(null);
    const [pendingEdge, setPendingEdge] = useState(null);
    const { steps, graph, bom } = design;
    const defaultPositions = useMemo(() => layoutRoute(steps, graph.edges), [steps, graph.edges]);
    const catalog = useMemo(() => new Map((data.actions ?? []).map((action) => [action.id, action])), [data.actions]);
    const nodes = useMemo(() => steps.map((step) => {
        const frozen = data.published?.steps?.find(({ id }) => id === step.id);
        const acts = frozen?.actions ?? step.actions;
        const kinds = acts.map((action) => action.kind ?? catalog.get(action.action_version_id)?.kind);
        const sheets = kinds.filter((kind) => kind === 'inspection_sheet').length;
        const materialCount = bom.filter(({ step_id: id }) => id === step.id).length;
        const hasPreassembly = acts.some(({ parallel_preassembly: tasks }) => tasks?.length);
        const hasParallel = graph.edges.filter(({ from }) => from === step.id).length > 1
            || graph.edges.some(({ from, to }) => to === step.id && graph.edges.some((edge) => edge.from === from && edge.to !== to));
        const binding = step.capability_id ? '能力 · ' + nameOf(data.capabilities, step.capability_id)
            : step.station_id ? '工位 · ' + nameOf(data.stations, step.station_id) : '待设置工位';
        const badges = [
            step.stage === 'offline' && ['离线预装', 'teal'],
            step.join_mode === 'any' && ['任一汇聚', ''],
            (step.min_operators ?? 1) > 1 && [`≥${step.min_operators}人协同`, ''],
            (step.required_certifications?.length ?? 0) > 0 && [`持证(${step.required_certifications.length})`, ''],
            step.failure_routing?.mode === 'route_back' && ['NG回退', 'danger'],
        ].filter(Boolean);
        return {
            id: step.id, type: 'step', position: graph.positions[step.id] ?? defaultPositions[step.id],
            selected: selected === step.id,
            ariaLabel: '工序 ' + (step.name || step.id),
            data: {
                step, binding, badges, parallel: hasPreassembly ? '预装' : hasParallel ? '并行' : '',
                problems: problems[step.id] ?? [],
                counters: [
                    [Box, '物料 ' + materialCount], [ClipboardCheck, '检验表 ' + sheets],
                    kinds.includes('device_test') && [Timer, '测试'],
                    acts.some(({ dual_sign: signers }) => signers?.length) && [ShieldCheck, '双签'],
                    kinds.includes('bind_final_sn') && [ScanLine, '贴最终SN'],
                    kinds.includes('pack_to_stock') && [PackageCheck, '包装入库'],
                ].filter(Boolean),
            },
        };
    }), [steps, graph, bom, catalog, data, defaultPositions, problems, selected]);
    const [flowNodes, setFlowNodes, onNodesChange] = useNodesState(nodes);
    useEffect(() => {
        setFlowNodes((current) => {
            const previous = new Map(current.map((node) => [node.id, node]));
            return nodes.map((node) => {
                const prior = previous.get(node.id);
                return { ...node, measured: prior?.measured,
                    ...(prior?.dragging && !readOnly ? { dragging: true, position: prior.position } : {}) };
            });
        });
    }, [nodes, setFlowNodes, readOnly]);
    const handleNodesChange = useCallback((changes) => {
        // Selection belongs to the designer. Only user changes from the canvas
        // should update it, since React Flow also observes changes to the nodes prop.
        const selection = changes.filter(({ type }) => type === 'select');
        const next = selection.find((change) => change.selected);
        if (next) onSelect(next.id);
        else if (selection.some(({ id }) => id === selected)) onSelect(null);

        const transient = changes.filter(({ type }) => type === 'position' || type === 'dimensions');
        if (transient.length) onNodesChange(transient);
        const moved = transient.filter(({ type, dragging, position }) => type === 'position' && !dragging && position);
        if (!readOnly && moved.length) onMove(moved.map(({ id, position }) => [id, position]));
    }, [onNodesChange, onMove, onSelect, readOnly, selected]);
    useEffect(() => {
        if (!focusRequest) return;
        const id = focusRequest.id;
        let frame = requestAnimationFrame(() => {
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            flow.current?.fitView({ nodes: id ? [{ id }] : undefined, padding: 0.2, maxZoom: 1, duration: reduced ? 0 : 220 });
        });
        return () => cancelAnimationFrame(frame);
    }, [focusRequest]);

    const stepIds = useMemo(() => new Set(steps.map(({ id }) => id)), [steps]);
    const edges = useMemo(() => {
        const dagEdges = graph.edges.map((edge) => ({
            id: edgeKey(edge), source: edge.from, target: edge.to, type: 'smoothstep',
            markerEnd: { type: MarkerType.ArrowClosed, color: '#0d9488' },
            style: { stroke: '#0d9488', strokeWidth: 2 },
            ariaLabel: edge.from + ' → ' + edge.to,
        }));
        const ngEdges = steps.flatMap((step) => {
            const target = step.failure_routing?.target_step_id;
            if (step.failure_routing?.mode !== 'route_back' || !target || !stepIds.has(target)) return [];
            return [{
                id: `ng-back:${step.id}->${target}`, source: step.id, target, type: 'smoothstep',
                selectable: false, animated: false, label: 'NG回退',
                markerEnd: { type: MarkerType.ArrowClosed, color: '#dc2626' },
                style: { stroke: '#dc2626', strokeWidth: 1.75, strokeDasharray: '6 4' },
                ariaLabel: `${step.id} NG回退 → ${target}`,
            }];
        });
        return [...dagEdges, ...ngEdges];
    }, [graph.edges, steps, stepIds]);

    // A refreshed draft can reuse the same edge ID. Only confirm the originally selected edge.
    const edgeToRemove = !readOnly && graph.edges.includes(pendingEdge) ? pendingEdge : null;
    useEffect(() => {
        if (pendingEdge && !edgeToRemove) setPendingEdge(null);
    }, [pendingEdge, edgeToRemove]);

    return <div ref={canvas} className="rd-canvas" aria-label="工艺路线画布"
        onDragOver={(event) => {
            if (!readOnly && event.dataTransfer.types.includes(routePaletteType)) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'copy';
            }
        }}
        onDrop={(event) => {
            if (readOnly || !flow.current) return;
            const item = event.dataTransfer.getData(routePaletteType);
            if (!item) return;
            event.preventDefault();
            const position = flow.current.screenToFlowPosition({ x: event.clientX, y: event.clientY });
            onInsert(item, position);
        }}>
        <ReactFlow nodes={flowNodes} edges={edges} nodeTypes={nodeTypes} onInit={(instance) => { flow.current = instance; }}
            onNodesChange={handleNodesChange}
            onNodeDragStop={(_event, node, dragged) => {
                // React Flow v12 can omit position in its final position change.
                if (!readOnly) onMove((dragged?.length ? dragged : [node]).map(({ id, position }) => [id, position]));
            }}
            onNodeClick={(_event, node) => onSelect(node.id)}
            onPaneClick={() => onSelect(null)}
            onEdgeClick={(_event, edge) => {
                if (!readOnly) setPendingEdge(graph.edges.find((item) => edgeKey(item) === edge.id) ?? null);
            }}
            onConnect={({ source, target }) => onConnect({ from: source, to: target })}
            nodesDraggable={!readOnly} nodesConnectable={!readOnly} edgesReconnectable={false}
            deleteKeyCode={null} multiSelectionKeyCode={null} fitView minZoom={0.15} maxZoom={2}
            ariaLabelConfig={ariaLabelConfig}>
            <Background color="#c5d5e2" gap={20} size={1} />
            <Controls showInteractive={false} />
            <MiniMap pannable zoomable nodeColor={(node) => node.data.problems.length ? '#dc2626' : node.selected ? '#0d9488' : '#94a3b8'} />
        </ReactFlow>
        {!steps.length && <p className="rd-canvas-empty">{readOnly ? '暂无工序' : '点击或拖入工序以开始编排'}</p>}
        <ConfirmDialog open={Boolean(edgeToRemove)} title="确认删除连线" confirmLabel="删除连线" destructive
            onCancel={() => setPendingEdge(null)} onConfirm={() => {
                if (edgeToRemove) onRemoveEdge(edgeKey(edgeToRemove));
                setPendingEdge(null);
            }}>
            {edgeToRemove && <p>确定删除「{nameOf(steps, edgeToRemove.from)}」到「{nameOf(steps, edgeToRemove.to)}」的连线吗？两道工序都会保留。</p>}
        </ConfirmDialog>
    </div>;
}
