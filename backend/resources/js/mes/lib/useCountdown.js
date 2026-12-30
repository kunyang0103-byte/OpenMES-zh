import { useEffect, useState } from 'react';
import { getServerNow } from './serverClock.js';

export function useCountdown(expiresAt) {
    const deadline = typeof expiresAt === 'number' ? expiresAt : Date.parse(expiresAt);
    const [, tick] = useState(0);
    useEffect(() => {
        if (!Number.isFinite(deadline) || deadline <= getServerNow()) return;
        const timer = setInterval(() => {
            tick((value) => value + 1);
            if (getServerNow() >= deadline) clearInterval(timer);
        }, 1000);
        return () => clearInterval(timer);
    }, [deadline]);

    if (expiresAt == null || expiresAt === '') return null;
    return Number.isFinite(deadline) ? Math.max(0, Math.ceil((deadline - getServerNow()) / 1000)) : 0;
}
