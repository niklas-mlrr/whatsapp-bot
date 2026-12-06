import { describe, expect, it } from '@jest/globals';
import { createStatusRoutes } from '../src/routes/status.js';
import { verifyApiKey } from '../src/middleware/auth.js';

function captureRoutes() {
    const routes = [];
    const app = {
        get: (path, ...handlers) => routes.push({ method: 'GET', path, handlers }),
        post: (path, ...handlers) => routes.push({ method: 'POST', path, handlers }),
    };
    createStatusRoutes(app, new Map(), new Map());
    return routes;
}

describe('status routes', () => {
    it('protects the reconnect trigger with the API key', () => {
        const retry = captureRoutes().find((r) => r.method === 'POST' && r.path === '/whatsapp/retry');

        expect(retry).toBeDefined();
        expect(retry.handlers[0]).toBe(verifyApiKey);
    });
});
