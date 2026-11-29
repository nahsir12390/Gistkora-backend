import { spawnSync } from 'node:child_process';
import concurrently from 'concurrently';

const pailSupport = spawnSync('php', ['-r', "exit(function_exists('pcntl_fork') ? 0 : 1);"]);

if (pailSupport.error || ![0, 1].includes(pailSupport.status)) {
    console.error('Could not check PHP support for Pail.', pailSupport.error ?? pailSupport.stderr?.toString().trim());
    process.exit(1);
}

const commands = [
    { command: 'php artisan serve', name: 'server', prefixColor: '#93c5fd' },
    { command: 'php artisan queue:listen --tries=1 --timeout=0', name: 'queue', prefixColor: '#c4b5fd' },
    { command: 'npm run dev', name: 'vite', prefixColor: '#fdba74' },
];

if (pailSupport.status === 0) {
    commands.push({ command: 'php artisan pail --timeout=0', name: 'logs', prefixColor: '#fb7185' });
} else {
    console.log('Pail skipped because PHP lacks pcntl_fork. Application logs are under storage/logs.');
}

const { result } = concurrently(commands, { killOthersOn: ['success', 'failure'] });

result.catch(() => {
    process.exitCode = 1;
});
