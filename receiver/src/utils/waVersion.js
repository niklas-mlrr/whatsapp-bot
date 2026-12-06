/**
 * Resolve the WhatsApp Web version to announce when connecting.
 *
 * fetchLatestBaileysVersion() reads a file from the Baileys GitHub repo that no longer
 * exists (404), so it silently returns the version bundled with the installed Baileys.
 * WhatsApp rejects that outdated version with intermittent 405 "Connection Failure",
 * which kept the receiver in a reconnect loop for hours after restarts.
 * fetchLatestWaWebVersion() reads the current version from web.whatsapp.com instead.
 *
 * @param {Object} fetchers
 * @param {Function} fetchers.fetchLatestWaWebVersion
 * @param {Function} fetchers.fetchLatestBaileysVersion
 * @param {{ warn: Function }} [log]
 * @returns {Promise<{ version: number[], isLatest: boolean, source: string }>}
 */
export async function resolveWaVersion({ fetchLatestWaWebVersion, fetchLatestBaileysVersion }, log = console) {
    if (typeof fetchLatestWaWebVersion === 'function') {
        try {
            const result = await fetchLatestWaWebVersion({});
            if (result?.isLatest && Array.isArray(result.version)) {
                return { version: result.version, isLatest: true, source: 'web.whatsapp.com' };
            }
            log.warn?.('fetchLatestWaWebVersion returned a fallback version', { error: result?.error?.message });
        } catch (error) {
            log.warn?.('fetchLatestWaWebVersion failed', { error: error?.message });
        }
    }

    const fallback = await fetchLatestBaileysVersion();
    return { version: fallback.version, isLatest: !!fallback.isLatest, source: 'baileys' };
}

export default { resolveWaVersion };
