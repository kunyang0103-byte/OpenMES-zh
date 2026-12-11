# OpenMES-zh — Agent Execution & Parallel Collaboration Guide

This file is automatically loaded by coding agents (Codex, etc.) working in this repository. All project-wide stack conventions, verification gates, and Layer 1–7 governance rules in [`CLAUDE.md`](CLAUDE.md) apply in full (including `./scripts/agent-verify.sh`, `zh-CN` UI/i18n strictness, Form Requests, SQLite + PostgreSQL 17 parity, soft-delete rules, and 4-dimensional tests).

## Multi-Agent Parallel Execution & Review（多子 Agent 并行协作规范）

1. **主动并行拆分独立切片**：凡涉及多模块、多维度或较大范围的研发与审核任务（例如：后端核心逻辑、后端 4 维 PHPUnit 专项测试、前端页面与 Vitest 测试、API 契约 `docs/mes-v2-api-contract.md` 与 `CHANGELOG.md` 文档、以及最终代码审核），应主动并发拉起多个子 agent 同步推进，避免单线程全程串行。
2. **严格划分无冲突文件边界**：并行写手子 agent 必须分配互不重叠的文件集合，严禁在同一工作区让两个写手并发编辑同一文件；若核心契约或共享文件需要串行收口，由主线程负责核心改动，同时将测试、文档、独立页面等无冲突切片并行外派给子 agent（或在独立隔离 worktree 中并行开发后再合并）。
3. **调研与审核阶段默认并行只读审查**：代码库调研和 Layer 7 最终代码审核时，按独立视角并发拉起只读子 agent（例如：① 领域不变量与并发/锁安全性，② 双库迁移与多租户/权限隔离，③ 前端交互与 API/i18n 契约）。
4. **主线程统一集成与整体验证**：由主协调线程收口所有子 agent 的产出，并在交付前统一运行格式化与验证门禁（`./scripts/agent-verify.sh --fast` / `--full` / `--pgsql`），确认 100% 通过后汇报结果。
5. **隐私与交付边界**：严禁在仓库文件中写入私有内网域名、凭据或本地敏感路径；受托实现 worker 在未获得最终审核指令前不得擅自提交、部署或推送。
