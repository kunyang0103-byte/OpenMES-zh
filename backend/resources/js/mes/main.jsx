import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import MesRouter from './router.jsx';

createRoot(document.getElementById('mes-root')).render(
    <StrictMode>
        <MotionConfig reducedMotion="user">
            <MesRouter />
        </MotionConfig>
    </StrictMode>,
);
