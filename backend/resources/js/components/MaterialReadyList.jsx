import { useState } from 'react';

export default function MaterialReadyList({ availability }) {
    const [copied, setCopied] = useState('');
    if (!availability) return null;
    return (
        <section className="rounded-om border border-om-line bg-om-card p-4 my-3 space-y-2">
            <h3 className="font-semibold">仓库可发物料</h3>
            <div className="overflow-auto">
                <table className="w-full text-sm text-left">
                    <thead>
                        <tr>
                            {['物料编码 / 名称', '版本', '工序用量 / 台', '可领数量', '库位 / 批次'].map((h) => (
                                <th className="px-2 py-2 border-b border-om-line" key={h}>
                                    {h}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {availability.items.map((m) => (
                            <tr key={m.code + '/' + m.revision} className="border-b border-om-line align-top">
                                <td className="px-2 py-2">
                                    {m.code} · {m.name}
                                </td>
                                <td className="px-2 py-2">{m.revision || '—'}</td>
                                <td className="px-2 py-2">
                                    {m.steps.map((step) => (
                                        <div key={step.number}>{step.name || `工序 ${step.number}`} · {step.qty} {m.unit}</div>
                                    ))}
                                </td>
                                <td className="px-2 py-2">
                                    {m.available} {m.unit}
                                </td>
                                <td className="px-2 py-2">
                                    {m.lots.length
                                        ? m.lots.map((l) => (
                                              <div key={l.code} className="flex flex-wrap gap-x-2 mb-1">
                                                  <span>{l.bin || l.warehouse}</span>
                                                  <code className="select-all">{l.code}</code>
                                                  <span>× {l.qty}</span>
                                                  {typeof navigator !== 'undefined' && navigator.clipboard && (
                                                      <button
                                                          type="button"
                                                          className="text-om-accent"
                                                          onClick={async () => {
                                                              try {
                                                                  await navigator.clipboard.writeText(l.code);
                                                                  setCopied(l.code);
                                                              } catch {
                                                                  setCopied('');
                                                              }
                                                          }}
                                                      >
                                                          {copied === l.code ? '已复制' : '复制批号'}
                                                      </button>
                                                  )}
                                                  {l.label_url && (
                                                      <a
                                                          className="text-om-accent"
                                                          target="_blank"
                                                          rel="noreferrer"
                                                          href={l.label_url}
                                                      >
                                                          批次标签
                                                      </a>
                                                  )}
                                              </div>
                                          ))
                                        : '暂无可领批次'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
