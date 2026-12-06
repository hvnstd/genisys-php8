// 用 maicraft(MCP server)作为客户端连 Genisys 的 Java 监听,验证真实登录链路
import { pathToFileURL } from 'node:url';

const ROOT = 'C:/Users/Administrator/Desktop/genisys-php8/tools-port/node/node-v22.14.0-win-x64';
const MCRAFT = ROOT + '/node_modules/maicraft';
const SDK = MCRAFT + '/node_modules/@modelcontextprotocol/sdk/dist/esm/client/';

const { Client } = await import(pathToFileURL(SDK + 'index.js').href);
const { StdioClientTransport } = await import(pathToFileURL(SDK + 'stdio.js').href);

const transport = new StdioClientTransport({
	command: ROOT + '/node.exe',
	args: [MCRAFT + '/dist/main.js',
		'--host', '127.0.0.1', '--port', '25565',
		'--username', 'MaiCraftTest', '--auth', 'offline',
		'--version', '1.19.2', '--log-level', 'INFO'],
	cwd: MCRAFT,
	stderr: 'pipe'
});

let log = '';
transport.stderr.on('data', (d) => {
	log += d.toString();
	process.stderr.write(d);
});

const client = new Client({ name: 'genisys-test', version: '1.0.0' }, { capabilities: {} });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

try {
	await client.connect(transport);
	console.log('[mcp] connected');

	const tools = await client.listTools();
	console.log('[mcp] tools:', tools.tools.map((t) => t.name).join(', '));

	// 等 maicraft 的 mineflayer 完成 login/spawn
	await sleep(8000);

	const state = await client.callTool({ name: 'query_game_state', arguments: {} });
	console.log('[game_state]', JSON.stringify(state).slice(0, 4000));

	// 发一条聊天,验证 play 阶段出站包
	const chat = await client.callTool({ name: 'chat', arguments: { message: 'maicraft 测试:我进来了' } });
	console.log('[chat]', JSON.stringify(chat).slice(0, 1000));

	await sleep(2000);
} catch(e) {
	console.error('[fatal]', e && e.message ? e.message : e);
	console.error('--- maicraft stderr tail ---');
	console.error(log.slice(-4000));
	process.exitCode = 1;
} finally {
	try { await client.close(); } catch(e) {}
}