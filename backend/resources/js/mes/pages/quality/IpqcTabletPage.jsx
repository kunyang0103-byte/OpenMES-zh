import React, { useEffect } from 'react';
import IpqcWorkspace from './IpqcWorkspace.jsx';

export default function IpqcTabletPage() {
    useEffect(() => {
        const previous = document.title;
        document.title = '平板质量工作台 · OpenMES';
        return () => { document.title = previous; };
    }, []);
    return <main><IpqcWorkspace standalone /></main>;
}
