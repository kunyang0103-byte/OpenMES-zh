import { useEffect, useState } from 'react';

export function useDebouncedSearch(setPage) {
    const [input, setInput] = useState('');
    const [query, setQuery] = useState('');
    useEffect(() => {
        if (query === input) return;
        const timer = setTimeout(() => {
            setPage(1);
            setQuery(input);
        }, 300);
        return () => clearTimeout(timer);
    }, [input, query, setPage]);
    function reset() {
        setInput('');
        setQuery('');
        setPage(1);
    }
    return { input, setInput, query, reset };
}
