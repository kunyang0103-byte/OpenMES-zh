import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import MesRouter from './router.jsx';
import MesErrorBoundary from './components/MesErrorBoundary.jsx';

createRoot(document.getElementById('mes-root')).render(
    <StrictMode>
        <MesErrorBoundary>
            <MotionConfig reducedMotion="user">
                <MesRouter />
            </MotionConfig>
        </MesErrorBoundary>
    </StrictMode>,
);
