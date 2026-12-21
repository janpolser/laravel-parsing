import { existsSync, mkdirSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';

const fail = () => {
    console.error('Invalid sandbox identity, workspace or private OpenCode provider settings.');
    process.exit(1);
};

if (!process.getuid() || !process.getgid()) fail();

const [provider, model] = (process.env.AGENT_MODEL ?? '').split(/\/(.*)/);
if (!/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/.test(provider) || !model) fail();

// Only take the chosen provider. Never merge external permissions, agents, plugins or MCP.
let selected;
try {
    selected = JSON.parse(readFileSync('/run/provider.json', 'utf8')).providers[provider];
} catch {
    fail();
}
if (!selected || (selected.package && !selected.package.startsWith('@opencode/ai/providers/'))) fail();

const targets = [
    ['app/Console/Commands/WB/CollectWbVacancies.php', 'tests/Unit/WbCollectionTest.php'],
    ['app/Console/Commands/Perekrestok/CollectVacancies.php', 'tests/Unit/PerekrestokCollectionTest.php'],
].filter(([command]) => existsSync(command));
if (targets.length !== 1) fail();

const [parser, suite] = targets[0];
const regression = 'tests/Unit/AgentLoopRegressionTest.php';
if ([parser, suite].some((file) => realpathSync(file) !== '/workspace/' + file) || existsSync(regression)) fail();

const allowed = [
    ['external_directory', '/input/*'],
    ['read', '/input/incident.json'],
    ['read', '/input/replay.php'],
    ['read', suite],
    ['read', parser],
    ['read', regression],
    ['edit', parser],
    ['edit', regression],
];
const config = {
    update: 'disable',
    snapshots: false,
    formatter: false,
    providers: { [provider]: selected },
    agents: {
        'parser-fix': {
            mode: 'primary',
            description: 'Repair one feed parser offline',
            steps: 15,
            system: readFileSync('/opt/agent/parser-fix.md', 'utf8') +
                '\nParser: ' + parser + '\nRead-only test suite: ' + suite,
        },
    },
    permissions: [
        { action: '*', resource: '*', effect: 'deny' },
        ...allowed.map(([action, resource]) => ({ action, resource, effect: 'allow' })),
    ],
    policies: [
        { action: 'provider.use', resource: '*', effect: 'deny' },
        { action: 'provider.use', resource: provider, effect: 'allow' },
        { action: 'tool.use', resource: '*', effect: 'deny' },
        ...allowed.map(([action, path]) => ({ action: 'tool.use', resource: action + ':' + path, effect: 'allow' })),
        ...['plugin.use', 'skill.use', 'mcp.use', 'websearch.use', 'integration.use', 'integration.connect']
            .map((action) => ({ action, resource: '*', effect: 'deny' })),
        // V2 also checks integration.use for providers supplied by configuration.
        { action: 'integration.use', resource: provider, effect: 'allow' },
    ],
};

const directory = '/tmp/agent/.config/opencode';
mkdirSync(directory, { recursive: true, mode: 0o700 });
writeFileSync(directory + '/opencode.json', JSON.stringify(config), { flag: 'wx', mode: 0o600 });
