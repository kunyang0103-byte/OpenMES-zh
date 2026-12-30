import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import MesRouter from './router.jsx';
import MesErrorBoundary, { handlePreloadError } from './components/MesErrorBoundary.jsx';

window.addEventListener('vite:preloadError', handlePreloadError);

createRoot(document.getElementById('mes-root')).render(
    <StrictMode>
        <MesErrorBoundary>
            <MotionConfig reducedMotion="user">
                <MesRouter />
            </MotionConfig>
        </MesErrorBoundary>
    </StrictMode>,
);
