import { useCallback, useEffect, useRef, useState } from 'react';
import { clearSessionCache } from './sopMediaCache.js';
import { api, ApiError } from '../../lib/api.js';
import { focusOf, isUncertain, readDesk, sessionKey, stationRoot } from './terminalApi.js';

export default function useStationDesk() {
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
    const report = useCallback((message, status = 'error', code = null) => {
        setFeedback({ message, status, code, feedbackId: ++sequence.current });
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
            if (!sameSession) setRetry(null);
            if (!session.worker || session.personal_login || session.worker.can_operate === false) return;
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
    }, [update]);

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

    async function run(perform, { message, recoverable = true, expected = displayed.current.session, replay = false, apply = true } = {}) {
        if (writing.current || (retry && !replay)) return null;
        if (sessionKey(expected) !== sessionKey(displayed.current.session)) {
            report('工位或操作员已变化，请重新扫码。');
            return null;
        }
        writing.current = true;
        setBusy(true);
        setRetry(null);
        read.current?.abort();
        try {
            if (replay) {
                const current = await api(stationRoot + '/session', { cache: 'no-store' });
                if (sessionKey(expected) !== sessionKey(current)) throw new ApiError('工位或操作员已变化，请重新扫码。', { status: 409 });
            }
            const result = await perform();
            if (apply && result && Object.hasOwn(result, 'job') && result.status !== 'choose') update({ desk: result });
            if (result?.status === 'not_ready') {
                const blockers = (result.blockers ?? []).filter((item) => !result.message?.includes(item));
                report([result.message || '当前还有待办，请补齐后再回扫。', ...blockers].join('\n'), 'warning');
            } else if (result?.status === 'preparation_required') {
                report(result.message || '请先完成工单准备。', 'warning');
            } else if (result?.message || message) report(result?.message || message, 'success');
            return result;
        } catch (error) {
            if ([401, 403].includes(error.status)) clearSessionCache(expected?.worker?.session_id);
            if (isUncertain(error) && recoverable) {
                setRetry({ perform, message, expected, apply });
                report('暂未收到操作结果。可用原请求编号重试。');
            } else {
                const validation = error.details?.errors && Object.values(error.details.errors).flat()[0];
                report(validation || error.message, 'error', error.code ?? null);
            }
            return null;
        } finally {
            await refresh(true);
            writing.current = false;
            setBusy(false);
        }
    }
    return { ...state, busy, feedback, report, refresh, run, retry,
        retryWrite: () => run(retry.perform, { ...retry, replay: true }),
        dismissRetry: () => { setRetry(null); refresh(); },
    };
}
