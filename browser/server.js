// Loads a public OnlyFans profile page as a logged-out visitor and returns the
// profile JSON that the page itself requests. No login, no request signing,
// no CAPTCHA handling: if the page does not produce the JSON, the fetch fails.
import http from 'node:http';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const PORT = 3000;
const TIMEOUT_MS = Number(process.env.FETCH_TIMEOUT_MS ?? 30000);
const RESTART_EVERY = Number(process.env.RESTART_EVERY ?? 25);
const MAX_WAITING = 5;
const MAX_BODY_BYTES = 1_000_000;
// Requests the profile response does not depend on. Tracking calls are blocked
// so an automated read is not counted as a visit to the creator's page.
const BLOCKED_PATH = /\/api2\/v2\/users\/(profile\/(view|visit)|\d+\/(posts|social))/;

let browser = null;
let served = 0;
let waiting = 0;
let chain = Promise.resolve();

async function getBrowser() {
  if (browser && (served >= RESTART_EVERY || !browser.isConnected())) {
    await browser.close().catch(() => {});
    browser = null;
  }
  if (!browser) {
    browser = await chromium.launch({ args: ['--disable-gpu'] });
    served = 0;
  }
  return browser;
}

async function peakMemoryBytes() {
  try {
    return Number(await readFile('/sys/fs/cgroup/memory.peak', 'utf8'));
  } catch {
    return 0;
  }
}

async function fetchProfile(username) {
  const context = await (await getBrowser()).newContext({ serviceWorkers: 'block' });
  served++;
  try {
    const page = await context.newPage();
    await page.route('**/*', (route) => {
      const request = route.request();
      const url = new URL(request.url());
      const heavy = ['image', 'media', 'font'].includes(request.resourceType());
      return heavy || BLOCKED_PATH.test(url.pathname) ? route.abort() : route.continue();
    });

    const wanted = `/api2/v2/users/${username}`;
    const profile = page.waitForResponse(
      (r) => new URL(r.url()).pathname.toLowerCase() === wanted && r.request().method() === 'GET',
      { timeout: TIMEOUT_MS },
    );
    // Keep an early rejection from going unhandled while goto is still running.
    profile.catch(() => {});

    await page.goto(`https://onlyfans.com/${username}`, { waitUntil: 'commit', timeout: TIMEOUT_MS });
    try {
      const response = await profile;
      const body = await response.body();
      if (body.length > MAX_BODY_BYTES) return { status: 502, error: 'response_too_large' };
      const headers = response.headers();
      return { status: response.status(), body, retryAfter: headers['retry-after'] };
    } catch (error) {
      const title = await page.title().catch(() => '');
      const challenged = /just a moment|attention required|captcha/i.test(title);
      return { status: challenged ? 403 : 504, error: challenged ? 'challenge' : 'no_profile_response' };
    }
  } finally {
    await context.close().catch(() => {});
  }
}

function send(res, status, body, headers = {}) {
  res.writeHead(status, { 'content-type': 'application/json', ...headers });
  res.end(body);
}

http.createServer((req, res) => {
  const path = new URL(req.url, 'http://browser').pathname;
  if (path === '/health') return send(res, 200, '{"ok":true}');

  const match = path.match(/^\/profiles\/([a-z0-9_.-]{1,64})$/);
  if (!match) return send(res, 404, '{"error":"not_found"}');
  if (waiting >= MAX_WAITING) return send(res, 503, '{"error":"browser_busy"}', { 'x-fetch-error': 'busy' });

  waiting++;
  // One page at a time keeps memory bounded.
  chain = chain.then(async () => {
    const started = Date.now();
    let result;
    try {
      result = await fetchProfile(match[1]);
    } catch (error) {
      result = { status: 502, error: 'browser_error' };
      console.error(JSON.stringify({ event: 'browser_error', message: error.message.split('\n')[0] }));
    } finally {
      waiting--;
    }
    const durationMs = Date.now() - started;
    const peak = await peakMemoryBytes();
    console.log(JSON.stringify({ event: 'fetch', username: match[1], status: result.status, error: result.error, durationMs, peakMemoryBytes: peak }));
    const headers = { 'x-fetch-duration-ms': String(durationMs), 'x-peak-memory-bytes': String(peak) };
    if (result.error) headers['x-fetch-error'] = result.error;
    if (result.retryAfter) headers['retry-after'] = result.retryAfter;
    send(res, result.status, result.body ?? JSON.stringify({ error: result.error }), headers);
  });
}).listen(PORT, () => console.log(JSON.stringify({ event: 'listening', port: PORT })));
