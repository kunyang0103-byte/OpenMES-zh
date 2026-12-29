import { useCallback, useEffect, useRef, useState } from 'react';
import { clearSessionCache } from './sopMediaCache.js';
import { api, ApiError } from '../../lib/api.js';
import { focusOf, isUncertain, readDesk, sessionKey, stationRoot } from './terminalApi.js';

export default function useStationDesk({ gateOnly = false } = {}) {
    const [state, setState] = useState({});
    const [busy, setBusy] = useState(false);
    const [retry, setRetry] = useState(null);
    const [feedback, setFeedback] = useState(null);
    const sequence = useRef(0);
    const displayed = useRef({});
    const read = useRef(null);
    const writing = useRef(false);

    const update = useCallback((patch) => {
        const previous = displayed.current;
        const current = { ...previous, ...patch };
        if (sessionKey(previous.session) !== sessionKey(current.session)
            || previous.desk?.job?.release !== current.desk?.job?.release) {
            clearSessionCache(previous.session?.worker?.session_id);
        }
        displayed.current = current;
        setState(displayed.current);
    }, []);
    const report = useCallback((message, status = 'error', code = null, details) => {
        setFeedback(message ? { message, status, code, feedbackId: ++sequence.current,
            outcome: details?.status, shortage_diagnosis: details?.shortage_diagnosis ?? details?.job?.shortage_diagnosis } : null);
    }, []);
    const refresh = useCallback(async (afterWrite = false) => {
        if ((writing.current && !afterWrite) || document.hidden) return;
        if (read.current && !afterWrite) return;
        read.current?.abort();
        const controller = new AbortController();
        read.current = controller;
        const { signal } = controller;
        try {
            const previous = displayed.current;
            const session = await api(stationRoot + '/session', { cache: 'no-store', signal });
            if (signal.aborted) return;
            const sameSession = sessionKey(previous.session) === sessionKey(session);
            update({
                session,
                error: null,
                ...(!sameSession || !session.worker || session.worker.can_operate === false ? { desk: null } : {}),
            });
            if (!sameSession) {
                setRetry(null);
                setFeedback((previous) => previous?.shortage_diagnosis || previous?.outcome === 'completed' ? null : previous);
            }
            if (gateOnly || !session.worker || session.personal_login || session.worker.can_operate === false) return;
            const prior = sameSession ? previous.desk : null;
            const focus = prior?.status === 'preparation_required' ? { unit: prior.unit, ...prior.focus } : focusOf(prior?.job);
            const desk = await readDesk(session, focus, signal);
            if (!signal.aborted) update({ desk, error: null });
        } catch (error) {
            if (!signal.aborted) {
                if ([401, 403, 409].includes(error.status)) clearSessionCache(displayed.current.session?.worker?.session_id);
                update({ error });
            }
        } finally {
            if (read.current === controller) read.current = null;
        }
    }, [update, gateOnly]);

    useEffect(() => {
        const poll = () => refresh();
        poll();
        const timer = setInterval(poll, 5000);
        document.addEventListener('visibilitychange', poll);
        return () => {
            clearSessionCache(displayed.current.session?.worker?.session_id);
            clearInterval(timer);
            document.removeEventListener('visibilitychange', poll);
            read.current?.abort();
            read.current = null;
        };
    }, [refresh]);

    async function run(perform, {
        message, recoverable = true, expected = displayed.current.session, replay = false, apply = true, skipRefreshOn = null,
    } = {}) {
        if (writing.current || (retry && !replay)) return null;
        if (sessionKey(expected) !== sessionKey(displayed.current.session)) {
            report('工位或操作员已变化，请重新扫码。');
            return null;
        }
        writing.current = true;
        setBusy(true);
        setRetry(null);
        read.current?.abort();
        let shouldRefresh = true;
        try {
            if (replay) {
                const current = await api(stationRoot + '/session', { cache: 'no-store' });
                if (sessionKey(expected) !== sessionKey(current)) throw new ApiError('工位或操作员已变化，请重新扫码。', { status: 409 });
            }
            const result = await perform();
            if (skipRefreshOn?.(result)) shouldRefresh = false;
            if (apply && ['misscan_cancelled', 'completed'].includes(result?.status)) {
                update({ desk: { ...result, job: null } });
            } else if (apply && result && Object.hasOwn(result, 'job') && result.status !== 'choose') {
                update({ desk: result });
            }
            if (result?.status === 'not_ready') {
                const blockers = (result.blockers ?? []).filter((item) => !result.message?.includes(item));
                report([result.message || '当前还有待办，请补齐后再回扫。', ...blockers].join('\n'), 'warning', null, result);
            } else if (['choose', 'sn_jit_candidate', 'preparation_required', 'inspection_held', 'warning'].includes(result?.status)
                || String(result?.status).startsWith('rework_')
                || result?.shortage_diagnosis?.has_pending_sign || result?.job?.shortage_diagnosis?.has_pending_sign) {
                const prompt = {
                    choose: '请选择扫码用途或工序。', sn_jit_candidate: '请确认核心件 SN 和批次。',
                    preparation_required: '请先完成工单准备。',
                };
                report(result.message || prompt[result.status] || '请确认当前作业提示。', 'warning', null, result);
            } else if (result?.status !== 'not_badge' && (result?.message || message)) {
                report(result?.message || message, 'success', null, result);
            }
            return result;
        } catch (error) {
            if ([401, 403].includes(error.status)) clearSessionCache(expected?.worker?.session_id);
            if (isUncertain(error) && recoverable) {
                setRetry({ perform, message, expected, apply, skipRefreshOn });
                report('暂未收到操作结果。可用原请求编号重试。');
            } else {
                const validation = error.details?.errors && Object.values(error.details.errors).flat()[0];
                report(validation || error.message, 'error', error.code ?? null, error.details);
            }
            return null;
        } finally {
            if (shouldRefresh) await refresh(true);
            writing.current = false;
            setBusy(false);
        }
    }
    return { ...state, busy, feedback, report, refresh, run, retry,
        retryWrite: () => run(retry.perform, { ...retry, replay: true }),
        dismissRetry: () => { setRetry(null); refresh(); },
    };
}
