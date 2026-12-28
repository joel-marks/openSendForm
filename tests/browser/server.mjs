/*
 * The PHP servers and scratch folders of the browser checks and of `composer preview`.
 *
 * Whatever ends the script - success, a failure, an error nobody caught, Ctrl+C or
 * a stop - the servers it started are stopped and its folders deleted. Only a hard
 * kill (SIGKILL) gets past this.
 */

import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const ROOT = join(import.meta.dirname, '../..');
const groups = [];
const folders = [];

function cleanUp() {
  // The whole group: the workers of PHP's server live on when only the server is stopped.
  for (const pid of groups.splice(0)) {
    try { process.kill(-pid, 'SIGKILL'); } catch { /* gone */ }
  }
  for (const folder of folders.splice(0)) rmSync(folder, { recursive: true, force: true, maxRetries: 5 });
}
process.on('exit', cleanUp);
for (const [signal, code] of [['SIGINT', 130], ['SIGTERM', 143], ['SIGHUP', 129]]) process.on(signal, () => process.exit(code));
process.on('uncaughtException', (error) => { console.error(error); process.exit(1); });

/** A new folder in the temporary folder, deleted when the script ends. */
export function scratch(prefix) {
  const folder = mkdtempSync(join(tmpdir(), prefix));
  folders.push(folder);
  return folder;
}

export const freePort = () => new Promise((resolve) => {
  const probe = createServer().listen(0, '127.0.0.1', () => {
    const { port } = probe.address();
    probe.close(() => resolve(port));
  });
});

/** PHP's built-in server on 127.0.0.1. Waits until it answers at `ready`. */
export async function servePhp(port, args, env, ready = '/health') {
  const server = spawn('php', ['-S', `127.0.0.1:${port}`, ...args], { cwd: ROOT, env, stdio: 'ignore', detached: true });
  groups.push(server.pid);
  for (let i = 0; ; i++) {
    if (server.exitCode !== null) throw new Error(`The PHP server on port ${port} stopped. Is the port in use?`);
    if (await fetch(`http://127.0.0.1:${port}${ready}`).then((r) => r.ok, () => false)) return `http://127.0.0.1:${port}`;
    if (i > 50) throw new Error('The PHP server did not start.');
    await new Promise((r) => setTimeout(r, 100));
  }
}

/** The application with the given environment. */
export const serveApp = (port, env) => servePhp(port, ['-t', 'public', 'public/dev-router.php'], env);
