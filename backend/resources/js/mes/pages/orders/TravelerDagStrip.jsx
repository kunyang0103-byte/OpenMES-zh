import React from 'react';
import { ArrowRight, GitBranch, GitMerge } from 'lucide-react';
import { motion, useReducedMotion } from 'motion/react';
import Badge from '../../components/ui/Badge.jsx';

const states = {
    completed: ['已完工', 'ok'],
    active: ['进行中', 'teal'],
    parallel: ['并行中', 'info'],
    ready: ['待开工', 'neutral'],
    waiting: ['等待', 'neutral'],
    held: ['冻结 NG', 'danger'],
};

function groupOperations(nodes, edges) {
    const operations = new Map(nodes.map((node) => [String(node.number), node]));
    const parents = new Map([...operations.keys()].map((key) => [key, new Set()]));
    const children = new Map([...operations.keys()].map((key) => [key, new Set()]));
    for (const { from, to } of edges) {
        const source = String(from);
        const target = String(to);
        if (!operations.has(source) || !operations.has(target)) continue;
        parents.get(target).add(source);
        children.get(source).add(target);
    }
    const groups = [];
    const placed = new Set();
    while (placed.size < operations.size) {
        const remaining = [...operations.keys()].filter((key) => !placed.has(key));
        const ready = remaining.filter((key) => [...parents.get(key)].every((parent) => placed.has(parent)));
        const group = ready.length ? ready : remaining;
        groups.push(group.map((key) => ({
            node: operations.get(key), parents: [...parents.get(key)], fork: children.get(key).size > 1,
        })));
        group.forEach((key) => placed.add(key));
    }
    return groups;
}

export default function TravelerDagStrip({ graph, steps = [], selected, onSelect, disabled = false }) {
    const nodes = graph?.nodes?.length ? graph.nodes : steps;
    const progress = new Map(steps.map((step) => [String(step.number), step]));
    const available = steps.filter((step) => ['active', 'ready'].includes(step.state)).length;
    const groups = groupOperations(nodes, graph?.edges ?? []);
    const reduced = useReducedMotion();
    if (!nodes.length) return <p className="mes-muted">暂无冻结工序。</p>;

    return (
        <div className="flex items-center gap-3 overflow-x-auto p-1 pb-3" aria-label="工序流转图">
            {groups.map((group, index) => (
                <React.Fragment key={group[0].node.number}>
                    {index > 0 && <ArrowRight className="shrink-0 text-[var(--rd-ink-4)]" size={16} aria-hidden="true" />}
                    <div className={`grid shrink-0 gap-2 rounded-[10px] ${group.length > 1 ? 'border border-dashed border-[var(--rd-sky)] bg-[var(--rd-sky-50)] p-2' : ''}`}>
                        {group.length > 1 && <span className="flex items-center gap-1 px-1 text-xs font-semibold text-[var(--rd-sky)]"><GitBranch size={13} aria-hidden="true" />并行工序</span>}
                        {group.map(({ node, parents, fork }) => {
                            const step = progress.get(String(node.number));
                            const state = ['active', 'ready'].includes(step?.state) && available > 1 ? 'parallel' : step?.state;
                            const [label, tone] = states[state] ?? states.waiting;
                            const active = String(selected) === String(node.number);
                            return (
                                <motion.button
                                    key={node.number}
                                    type="button"
                                    className={`grid min-w-36 gap-1 rounded-[10px] border bg-white px-3 py-2.5 text-left shadow-sm transition-colors disabled:cursor-not-allowed ${active ? 'border-[var(--rd-brand)] ring-2 ring-[var(--rd-brand-100)]' : 'border-[var(--rd-line-2)] hover:border-[var(--rd-line-3)]'}`}
                                    aria-pressed={active}
                                    whileHover={reduced || disabled || !step ? undefined : { y: -2 }}
                                    whileTap={reduced || disabled || !step ? undefined : { scale: 0.98 }}
                                    disabled={disabled || !step}
                                    onClick={() => onSelect(node.number)}
                                >
                                    <strong className="flex items-center gap-2 text-[13px]">
                                        <span className="mes-mono mes-muted">{node.number}</span>{node.name ?? '工序'}
                                        {parents.length > 1 && <GitMerge size={14} aria-label="汇合" />}
                                        {fork && <GitBranch size={14} aria-label="分支" />}
                                    </strong>
                                    <span className="flex flex-wrap gap-1">
                                        <Badge tone={tone}>{step ? label : '工单准备'}</Badge>
                                        {step?.cycle > 1 && <Badge className="mes-numeric">第 {step.cycle} 轮</Badge>}
                                    </span>
                                    {parents.length > 0 && <span className="mes-numeric text-xs text-[var(--rd-ink-3)]">前序 {parents.join(' / ')}</span>}
                                </motion.button>
                            );
                        })}
                    </div>
                </React.Fragment>
            ))}
        </div>
    );
}
