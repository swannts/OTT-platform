// Run against an isolated test checkout with installed dependencies.
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const checks = [
  ['web', process.execPath, '--test', 'tests/customer-api.test.mjs'],
  ['web', process.execPath, 'node_modules/typescript/bin/tsc', '--noEmit'],
  ['customer-api-rust', 'cargo', 'test', '--locked'],
  ['mobile', 'flutter', 'analyze'],
  ['mobile', 'flutter', 'test'],
  ['api', 'php', '-l', 'app/Services/AdminAnalyticsService.php'],
  ['api', 'php', 'vendor/bin/phpunit', '--filter', 'Playback|Subscription|Payment|Analytics|Drm'],
];
const failed = [];
for (const [app, command, ...args] of checks) {
  const name = [app, command, ...args].join(' ');
  console.log(name);
  const result = spawnSync(command, args, {
    cwd: fileURLToPath(new URL('../../' + app + '/', import.meta.url)),
    stdio: 'inherit',
    env: { ...process.env, APP_ENV: 'testing', NODE_ENV: 'test' },
  });
  if (result.status !== 0) {
    failed.push(name);
    if (result.error) console.error(result.error.message);
  }
}
if (failed.length) {
  console.error('Failed or unavailable checks', failed);
  process.exitCode = 1;
}
