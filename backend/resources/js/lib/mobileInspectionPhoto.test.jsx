import { describe, expect, it, vi } from 'vitest';
import { takeInspectionPhotoToken } from '../Pages/operator/MobileInspectionPhoto.jsx';

describe('mobile inspection upload link', () => {
    const token = 'f'.repeat(64);

    it.each([`#token=${token}`, `#${token}`])('takes the token from %s and removes the fragment', (hash) => {
        const location = { pathname: '/inspection-photo', search: '?locale=en', hash };
        const history = { state: { page: 'mobile' }, replaceState: vi.fn(() => { location.hash = ''; }) };
        expect(takeInspectionPhotoToken(location, history)).toBe(token);
        expect(history.replaceState).toHaveBeenCalledOnce();
        expect(history.replaceState).toHaveBeenCalledWith(history.state, '', '/inspection-photo?locale=en');
        expect(takeInspectionPhotoToken(location, history)).toBe('');
    });

    it('removes an invalid fragment without returning a token', () => {
        const history = { state: null, replaceState: vi.fn() };
        expect(takeInspectionPhotoToken({ pathname: '/inspection-photo', search: '', hash: '#token=invalid' }, history)).toBe('');
        expect(history.replaceState).toHaveBeenCalledWith(null, '', '/inspection-photo');
    });
});
