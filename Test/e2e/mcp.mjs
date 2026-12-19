// Live check of the pulse_activity tool over real MCP, against a throwaway Kanboard with McpServer 0.7.0 or later. It needs the demo data:
// Test/seed/seed-demo.php has run there, with the Agents plugin loaded.
// KB_CONTAINER=<container> KB_PORT=<loopback port> node Test/e2e/mcp.mjs
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';

const container = process.env.KB_CONTAINER;
const origin = 'http://127.0.0.1:' + Number(process.env.KB_PORT);
const php = (code, ...args) => execFileSync('docker', ['exec', '-i', '-u', 'nginx', container, 'php', '--', ...args],
    {input: "<?php require '/var/www/app/app/common.php';\n" + code, encoding: 'utf8'});
const tokens = {};
let id = 0;

async function rpc(path, who, method, params = {}) {
    const response = await fetch(origin + path, {
        method: 'POST', redirect: 'manual',
        headers: {Authorization: 'Bearer ' + tokens[who], 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream'},
        body: JSON.stringify({jsonrpc: '2.0', id: ++id, method, params}),
    });
    return {status: response.status, ...(response.status === 200 ? await response.json() : {})};
}
async function call(who, name, args, path = '/mcp') {
    const reply = await rpc(path, who, 'tools/call', {name, arguments: args});
    assert.ok(reply.result && !reply.result.isError, `${who} ${name}: ${JSON.stringify(reply)}`);
    return JSON.parse(reply.result.content[0].text);
}
async function refused(who, name, args, pattern, path = '/mcp') {
    const reply = await rpc(path, who, 'tools/call', {name, arguments: args});
    const text = reply.error?.message ?? (reply.result?.isError ? reply.result.content[0].text : '');
    assert.match(text, pattern, `${who} ${name} was not refused: ${JSON.stringify(reply)}`);
}
/** A signed-in browser session, with the cookies Kanboard sets. */
async function signIn(username, password) {
    const jar = new Map();
    const go = async (url, options = {}) => {
        const response = await fetch(new URL(url, origin), {redirect: 'manual', ...options, headers: {Cookie: [...jar].map(c => c.join('=')).join('; '), ...options.headers}});
        for (const cookie of response.headers.getSetCookie()) {
            const [, name, value] = /^([^=]+)=([^;]*)/.exec(cookie);
            jar.set(name, value);
        }
        return response;
    };
    const form = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = /name="csrf_token" value="([^"]+)"/.exec(form)[1];
    const reply = await go('/?controller=AuthController&action=check', {method: 'POST', body: new URLSearchParams({csrf_token, username, password})});
    assert.equal(reply.status, 302, 'sign in as ' + username);
    assert.equal((await go('/?controller=DashboardController&action=show')).status, 200, username + ' is signed in');
    return go;
}

const {ids, project, ops, from, issued} = JSON.parse(php(`
    $tokens = new Kanboard\\Plugin\\McpServer\\Auth\\TokenStore($container['db']);
    $ids = ['admin' => 1];
    $names = ['admin' => 'admin', 'ana' => 'demo.ana', 'ben' => 'demo.ben', 'bot' => 'demo.ana.bot'];
    foreach ($names as $key => $username) {
        $ids[$key] = (int) $container['userModel']->getByUsername($username)['id'];
        foreach (['write', 'read'] as $scope) {
            $issued[$key . ($scope === 'read' ? 'Read' : '')] = $username . ':' . $tokens->issue($ids[$key], $scope, $scope, null)['token'];
        }
    }
    $now = new DateTimeImmutable('now', new DateTimeZone($container['configModel']->get('application_timezone', 'UTC')));
    echo json_encode(['ids' => $ids, 'issued' => $issued, 'from' => Kanboard\\Plugin\\Pulse\\Model\\HeatmapBuilder::range($now)['start'],
        'project' => (int) $container['projectModel']->getByIdentifier('PULSEDEMOWEB')['id'], 'ops' => (int) $container['projectModel']->getByIdentifier('PULSEDEMOOPS')['id']]);
`));
Object.assign(tokens, issued);
const activity = (who, args) => call(who, 'pulse_activity', args);
const full = {start_date: from, include_agents: true};
const graphs = html => html.split('<div class="pulse-graph" ').slice(1).map(part => ({
    user_id: Number(/data-user-id="(\d+)"/.exec(part)[1]),
    total: /(\d+) events?(?: · ([\d.]+) h logged)? in the last 12 months/.exec(part),
}));
const matches = (people, page) => {
    assert.deepEqual(people.map(p => p.user_id), page.map(g => g.user_id));
    people.forEach((p, i) => {
        assert.equal(p.events, Number(page[i].total[1]));
        assert.ok(Math.abs(p.hours - Number(page[i].total[2] ?? 0)) <= 0.051, `${p.hours} h and the page's ${page[i].total[2]} h`);
    });
};
const state = () => php(`foreach (['project_activities', 'subtask_time_tracking', 'users', 'settings'] as $t) {
    $rows = array_filter($container['db']->table($t)->findAll(), fn ($r) => ! str_starts_with($r['option'] ?? '', 'mcpserver_'));
    echo $t, count($rows), hash('sha256', json_encode(array_values($rows)));
}`);
const before = state();

// 1. Listed for a read-only token.
for (const who of ['ana', 'anaRead']) {
    const tool = (await rpc('/mcp', who, 'tools/list')).result.tools.find(t => t.name === 'pulse_activity');
    assert.ok(tool, who);
    assert.equal(tool.annotations.readOnlyHint, true);
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000, bytes + ' bytes');
}
console.log('PASS tools/list: pulse_activity with a write and a read-only token');

// 2. and 3. The same people, order and totals as the two pages.
const ana = await signIn('demo.ana', 'pulse-demo-2026');
const mine = graphs(await (await ana('/?controller=PulseController&action=index&plugin=Pulse')).text());
const theirs = graphs(await (await ana(`/?controller=PulseController&action=project&plugin=Pulse&project_id=${project}`)).text());
assert.ok(mine.length === 2 && theirs.length === 3);
for (const who of ['ana', 'anaRead']) {
    matches((await activity(who, {action: 'person', ...full})).people, mine);
    matches((await activity(who, {action: 'project', project_id: project, ...full})).people, theirs);
}
const month = await activity('ana', {action: 'person'});
assert.deepEqual([month.people.length, month.agents_left_out, month.people[0].user_id], [1, 1, ids.ana]);
assert.equal(month.days.reduce((sum, day) => sum + day.events, 0), month.people[0].events);
assert.equal(month.days.length, month.people[0].active_days);
const one = await activity('ana', {action: 'project', project_id: project, user_id: ids.ben});
assert.deepEqual(one.people.map(p => p.user_id), [ids.ben]);
assert.ok(one.days.length > 0);
assert.equal((await activity('bot', {action: 'person'})).people[0].is_agent, true);
console.log(`PASS person and project match the pages: ${mine[0].total[0]}; ${theirs.length} people in the same order`);

// 4. and 5. Denied and refused.
for (const who of ['ben', 'benRead']) {
    await refused(who, 'pulse_activity', {action: 'project', project_id: project}, /access denied/i);
    await refused(who, 'pulse_activity', {action: 'person', user_id: ids.ana}, /access denied/i);
}
await refused('ana', 'pulse_activity', {action: 'person', project_id: ops}, /access denied/i);
await refused('ana', 'pulse_activity', {action: 'person', start_date: '2026-02-31'}, new RegExp(from));
await refused('admin', 'pulse_activity', {action: 'project', project_id: 999999}, /No project 999999/);
assert.deepEqual((await activity('admin', {action: 'person', user_id: ids.ben})).people.map(p => p.user_id), [ids.ben]);
assert.equal(state(), before);
console.log('PASS a member, a stranger and a foreign project are denied; bad dates name the window; nothing was written');
