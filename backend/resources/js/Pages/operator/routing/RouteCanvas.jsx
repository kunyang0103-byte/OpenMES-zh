import { useMemo, useRef, useState } from 'react';
import { Background, Controls, Handle, MarkerType, Position, ReactFlow } from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import dagre from '@dagrejs/dagre';
import { Icon } from '@openmes/ui';
import { connectionProblem, edgeKey, relations } from './routeGraph';
import './route-workspace.css';

export const nodeWidth = 224;
export const nodeHeight = 108;
const spacing = 20;
const paletteType = 'application/openmes-operation';
const graphBounds = [[-99000, -99000], [99000, 99000]];
const nodeDimensions = { width: nodeWidth, height: nodeHeight };
const fitOptions = { padding: 0.12, maxZoom: 1 };
const fitNodes = { ...fitOptions, duration: 240 };
const keyLabels = { general: '一般', important: '重要', key: '关键', special: '特殊' };
export const statusLabels = { ready: '可执行', waiting: '等待前置', skipped: '按配置跳过', done: '模拟完成' };

export function layoutRoute(ids, edges) {
    const layout = new dagre.graphlib.Graph();
    layout.setDefaultEdgeLabel(() => ({}));
    layout.setGraph({ rankdir: 'LR', nodesep: 50, ranksep: 104, marginx: 36, marginy: 36 });
    ids.forEach((id) => layout.setNode(id, { width: nodeWidth, height: nodeHeight }));
    for (const { from, to } of edges) {
        if (layout.hasNode(from) && layout.hasNode(to)) layout.setEdge(from, to);
    }
    dagre.layout(layout);
    return Object.fromEntries(ids.map((id) => {
        const { x, y } = layout.node(id);
        return [id, { x: x - nodeWidth / 2, y: y - nodeHeight / 2 }];
    }));
}

export function RouteTool({ icon, children, ...props }) {
    return <button type="button" className="route-tool" {...props}>{icon && <Icon name={icon} size={16} />}{children}</button>;
}

export function RoutePalette({ templates, onAdd, disabled }) {
    const paletteButton = (id, label, icon, subtitle) => (
        <button key={id} type="button" className="route-palette-item" disabled={disabled} draggable={!disabled}
            onDragStart={(event) => {
                event.dataTransfer.setData(paletteType, String(id));
                event.dataTransfer.effectAllowed = 'copy';
            }} onClick={() => onAdd(id)}>
            <span className="route-palette-icon"><Icon name={icon} size={18} /></span>
            <span className="min-w-0 flex-1"><strong>{label}</strong><small>{subtitle}</small></span>
            <Icon name="plus" size={16} />
        </button>
    );
    return (
        <aside className="route-palette" aria-label="工序组件库" data-testid="route-palette">
            <h3><Icon name="layers" size={16} /> 工序组件库</h3>
            <p>拖入画布或点击添加</p>
            {paletteButton('operation', '添加工序', 'box', '自定义工位、岗位与动作')}
            {templates.length > 0 && (
                <div className="route-templates">
                    <h4>已保存模板</h4>
                    {templates.map((template) => paletteButton(template.id, template.name, 'layout-template', `${template.step.actions?.length ?? 0} 个动作`))}
                </div>
            )}
        </aside>
    );
}

function OperationNode({ data, id, isConnectable, selected }) {
    const { step, station, rule, predecessors, successors, state, muted, problems, editable } = data;
    const label = step.name || '未命名工序';
    const problemLabel = problems.join(' ');
    return (
        <div data-testid={'route-node-' + id} data-status={state} className="route-node" style={nodeDimensions} data-selected={selected}
            data-muted={muted} data-invalid={problems.length > 0}>
            {editable && <Handle type="target" position={Position.Left} isConnectable={isConnectable} title="输入端口" />}
            <div className="route-node-head">
                <span className="route-node-number">{step.number ?? '—'}</span>
                <strong title={label}>{label}</strong>
                {problems.length > 0 && <span className="route-node-warning" title={problemLabel} aria-label={problemLabel}><Icon name="triangle-alert" size={17} /></span>}
            </div>
            <div className="route-node-subtitle" title={station}>{station || step.responsible || '待配置工位'} · {step.actions?.length ?? 0} 动作</div>
            <div className="route-node-flags">
                {state ? <span className="route-status" data-state={state}>{statusLabels[state]}</span> : (
                    <>
                        {predecessors > 1 && <span className="route-flag" title="等待所有适用的前置工序完成">全部汇合</span>}
                        {successors > 1 && <span className="route-flag" title="后继工序可并行执行">并行分支</span>}
                        {successors === 0 && <span className="route-flag">路线终点</span>}
                        {rule && <span className="route-flag route-rule" title={rule}>{rule}</span>}
                        {predecessors <= 1 && successors === 1 && !rule && <span className="route-node-class">{keyLabels[step.class] ?? keyLabels.general}</span>}
                    </>
                )}
            </div>
            {editable && <Handle type="source" position={Position.Right} isConnectable={isConnectable} title="输出端口" />}
            {!editable && <>
                <Handle type="target" position={Position.Left} isConnectable={false} style={{ opacity: 0 }} />
                <Handle type="source" position={Position.Right} isConnectable={false} style={{ opacity: 0 }} />
            </>}
        </div>
    );
}

const nodeTypes = { operation: OperationNode };
const ariaLabels = {
    'node.a11yDescription.default': '按 Enter 或空格选择工序。使用方向键移动选中的工序。',
    'edge.a11yDescription.default': '按 Enter 或空格选择连线。',
    'controls.ariaLabel': '画布视图',
    'controls.zoomIn.ariaLabel': '放大',
    'controls.zoomOut.ariaLabel': '缩小',
    'controls.fitView.ariaLabel': '显示完整路线',
};

export default function RouteCanvas({ steps, graph, positions, props, selection, onSelect, editable, problems = {}, simulation, showRole,
    onAdd, onPlace, onWire, onNotice, api }) {
    const [dragPositions, setDragPositions] = useState({});
    const reconnecting = useRef(null);
    const wrapper = useRef(null);
    const wireAt = ({ clientX, clientY }) => document.elementsFromPoint(clientX, clientY)
        .map((element) => element.closest('.react-flow__edge[data-id]'))
        .find((element) => element && wrapper.current?.contains(element))?.getAttribute('data-id');
    const links = useMemo(() => relations(steps, graph.edges), [steps, graph.edges]);
    const assigned = Object.fromEntries(props.stations.map((station) => [station.id, station.name]));
    const capabilities = Object.fromEntries(props.capabilities.map((capability) => [capability.id, capability.name]));
    const configured = Object.fromEntries(graph.options.map((option) => [option.id, option]));
    const conditions = Object.fromEntries(graph.conditions.map((rule) => {
        const option = configured[rule.option];
        const value = option?.values.find(({ id }) => id === rule.equals);
        return [rule.step_id, value ? `${option.label} = ${value.label}` : '配置条件'];
    }));
    const named = Object.fromEntries(steps.map((step) => [step.id, step.name || `工序 ${step.number ?? ''}`]));

    const nodes = steps.map((step) => ({
        id: step.id,
        type: 'operation',
        position: dragPositions[step.id] ?? positions[step.id] ?? { x: 0, y: 0 },
        // Cards have a fixed size, so React Flow can retain port bounds on controlled updates.
        measured: nodeDimensions,
        selected: selection?.step === step.id,
        ariaLabel: named[step.id],
        data: {
            step, editable, problems: problems[step.id] ?? [], rule: conditions[step.id],
            station: assigned[step.station_id ?? step.station] ?? capabilities[step.capability_id],
            predecessors: links.incoming.get(step.id).length,
            successors: links.outgoing.get(step.id).length,
            state: simulation?.[step.id]?.status, muted: showRole && !showRole(step),
        },
    }));
    const edges = graph.edges.filter(({ from, to }) => named[from] && named[to]).map((edge) => {
        const key = edgeKey(edge);
        const selected = selection?.edge === key;
        const muted = [edge.from, edge.to].some((id) => simulation?.[id]?.status === 'skipped');
        const complete = simulation?.[edge.from]?.status === 'done';
        const color = selected ? 'var(--route-accent)' : muted ? 'var(--om-faint)' : complete ? 'var(--om-done)' : 'var(--route-wire)';
        return {
            id: key, source: edge.from, target: edge.to, type: 'smoothstep', selected,
            ariaLabel: named[edge.from] + ' → ' + named[edge.to], reconnectable: editable && selected,
            domAttributes: { 'data-testid': 'route-edge-' + key },
            markerEnd: { type: MarkerType.ArrowClosed, color, width: 16, height: 16 },
            style: { stroke: color, strokeWidth: selected ? 3 : 2, strokeDasharray: muted ? '5 5' : undefined },
        };
    });

    const applyPositions = (changes) => {
        const dragging = Object.fromEntries(changes.filter((change) => change.type === 'position' && change.dragging && change.position)
            .map(({ id, position }) => [id, position]));
        if (Object.keys(dragging).length) setDragPositions((before) => ({ ...before, ...dragging }));
        const moved = changes.filter((change) => change.type === 'position' && change.dragging === undefined && change.position);
        if (editable && moved.length) onPlace(Object.fromEntries(moved.map(({ id, position }) => [id, position])));
        const picked = changes.find((change) => change.type === 'select' && change.selected);
        if (picked) onSelect({ step: picked.id });
    };

    return (
        <div className="route-canvas-wrap" data-testid="route-canvas" ref={wrapper}>
            <div className="route-canvas-caption">
                <span><Icon name="workflow" size={17} /> 工艺流程</span>
                <small>{steps.length} 道工序 · {graph.edges.length} 条连线</small>
            </div>
            <div className="route-canvas-stage" aria-label="工艺路线画布">
                <ReactFlow nodes={nodes} edges={edges} nodeTypes={nodeTypes} deleteKeyCode={null} nodeExtent={graphBounds}
                    nodesDraggable={editable} nodesConnectable={editable} edgesReconnectable={editable} reconnectRadius={11} elevateEdgesOnSelect
                    onInit={(instance) => { api.current = { ...instance, frame: () => instance.fitView(fitNodes) }; }}
                    onNodesChange={applyPositions}
                    onEdgesChange={(changes) => {
                        const picked = changes.find((change) => change.type === 'select' && change.selected);
                        if (picked) onSelect({ edge: picked.id });
                    }}
                    onNodeDragStop={editable ? (event, node, dragged) => {
                        const moved = Object.fromEntries((dragged?.length ? dragged : [node]).map(({ id, position }) => [id, position]));
                        const unlinked = !links.incoming.get(node.id).length && !links.outgoing.get(node.id).length;
                        const point = event.changedTouches?.[0] ?? event;
                        onPlace(moved, unlinked && Object.keys(moved).length === 1 ? wireAt(point) : undefined);
                        setDragPositions({});
                    } : undefined}
                    onNodeClick={(_, node) => onSelect({ step: node.id })}
                    onEdgeClick={(_, edge) => onSelect({ edge: edge.id })}
                    onPaneClick={() => onSelect(null)}
                    onConnect={editable ? ({ source, target }) => onWire({ from: source, to: target }) : undefined}
                    onConnectEnd={editable ? (_, state) => {
                        if (state?.fromNode && state.toNode && !state.isValid && !reconnecting.current) {
                            onNotice(connectionProblem(steps, graph.edges, { from: state.fromNode.id, to: state.toNode.id }) || '请从输出端口连到输入端口。');
                        }
                    } : undefined}
                    onReconnectStart={(_, edge) => { reconnecting.current = edge.id; }}
                    onReconnect={editable ? (edge, { source, target }) => onWire({ from: source, to: target }, edge.id) : undefined}
                    onReconnectEnd={(_, edge, fixedSide, state) => {
                        reconnecting.current = null;
                        if (!state?.toNode || state.isValid) return;
                        const proposed = fixedSide === 'source' ? { from: edge.source, to: state.toNode.id } : { from: state.toNode.id, to: edge.target };
                        onNotice(connectionProblem(steps, graph.edges, proposed, edge.id) || '请连接到工序的对应端口。');
                    }}
                    isValidConnection={({ source, target }) => !connectionProblem(steps, graph.edges, { from: source, to: target }, reconnecting.current)}
                    onDragOver={(event) => {
                        if (!editable || !event.dataTransfer.types.includes(paletteType)) return;
                        event.preventDefault();
                        event.dataTransfer.dropEffect = 'copy';
                    }}
                    onDrop={(event) => {
                        const item = event.dataTransfer.getData(paletteType);
                        if (!editable || !item || !api.current) return;
                        event.preventDefault();
                        const canvas = api.current;
                        const bounds = event.currentTarget.getBoundingClientRect();
                        const zoom = canvas.getZoom();
                        const padX = Math.min(bounds.width / 2, nodeWidth * zoom / 2 + 14);
                        const padY = Math.min(bounds.height / 2, nodeHeight * zoom / 2 + 14);
                        const point = canvas.screenToFlowPosition({
                            x: Math.max(bounds.left + padX, Math.min(bounds.right - padX, event.clientX)),
                            y: Math.max(bounds.top + padY, Math.min(bounds.bottom - padY, event.clientY)),
                        });
                        onAdd(item, { x: point.x - nodeWidth / 2, y: point.y - nodeHeight / 2 }, wireAt(event));
                    }}
                    fitView fitViewOptions={{ ...fitOptions, minZoom: 0.56 }} snapToGrid snapGrid={[spacing, spacing]} preventScrolling={false}
                    ariaLabelConfig={ariaLabels} zoomOnScroll={false} minZoom={0.2} maxZoom={1.8}>
                    <Background gap={spacing} size={1.2} color="var(--route-dot)" />
                    <Controls showInteractive={false} />
                </ReactFlow>
                {steps.length === 0 && <div className="route-empty-canvas"><Icon name="workflow" size={32} /><strong>从工序开始设计</strong><p>从组件库添加空白工序或模板。</p></div>}
            </div>
            <div className="route-canvas-footer">
                {simulation ? Object.entries(statusLabels).map(([state, label]) => <span key={state} className="route-status" data-state={state}>{label}</span>) :
                    <span>{editable ? '从输出端口连到输入端口。' : ''}连线决定先后，多入线须等待全部适用前置。</span>}
            </div>
        </div>
    );
}
