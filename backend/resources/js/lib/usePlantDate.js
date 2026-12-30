import { useEffect, useState } from 'react';
import { todayInTimezone } from './i18n';
import { getServerNow } from '../mes/lib/serverClock.js';

const currentDate = () => todayInTimezone(new Date(getServerNow()));

// Align to minute boundaries in the plant calendar. Recheck immediately on
// resume as browsers can suspend timers for hours on a hidden display.
export function usePlantDate() {
    const [date, setDate] = useState(currentDate);
    useEffect(() => {
        let timer;
        const check = () => {
            clearTimeout(timer);
            if (document.hidden) return;
            setDate(currentDate());
            timer = setTimeout(check, 60_000 - getServerNow() % 60_000);
        };
        check();
        document.addEventListener('visibilitychange', check);
        return () => {
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', check);
        };
    }, []);
    return date;
}
