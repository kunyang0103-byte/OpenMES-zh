import React, { useEffect } from 'react';
import IpqcWorkspace from './IpqcWorkspace.jsx';

export default function IpqcTabletPage() {
    useEffect(() => {
        const previous = document.title;
        document.title = '平板质量工作台 · AxisOne Skip 生产执行系统';
        return () => { document.title = previous; };
    }, []);
    return <main><IpqcWorkspace standalone /></main>;
}
