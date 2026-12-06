import { describe, expect, it, jest } from '@jest/globals';
import { resolveWaVersion } from '../src/utils/waVersion.js';

const quiet = { warn: () => {} };

describe('resolveWaVersion', () => {
    it('prefers the live web.whatsapp.com version', async () => {
        const baileys = jest.fn();
        const result = await resolveWaVersion({
            fetchLatestWaWebVersion: async () => ({ version: [2, 3000, 2], isLatest: true }),
            fetchLatestBaileysVersion: baileys,
        }, quiet);

        expect(result).toEqual({ version: [2, 3000, 2], isLatest: true, source: 'web.whatsapp.com' });
        expect(baileys).not.toHaveBeenCalled();
    });

    it('falls back when the web lookup only returns its bundled default', async () => {
        const result = await resolveWaVersion({
            fetchLatestWaWebVersion: async () => ({ version: [2, 3000, 1], isLatest: false, error: new Error('x') }),
            fetchLatestBaileysVersion: async () => ({ version: [2, 3000, 1], isLatest: false }),
        }, quiet);

        expect(result.source).toBe('baileys');
    });

    it('falls back when the web lookup throws', async () => {
        const result = await resolveWaVersion({
            fetchLatestWaWebVersion: async () => { throw new Error('offline'); },
            fetchLatestBaileysVersion: async () => ({ version: [2, 3000, 1], isLatest: true }),
        }, quiet);

        expect(result).toEqual({ version: [2, 3000, 1], isLatest: true, source: 'baileys' });
    });
});
