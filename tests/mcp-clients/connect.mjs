// Connects the official MCP TypeScript client to the endpoint, lists the tools and calls get_site, then
// prints what it saw as JSON. The client checks every structuredContent against the tool's outputSchema
// and throws when one does not match.
//
//   LEPORELLO_MCP_TOKEN=lep_… node connect.mjs <url> <modern|auto|legacy>
import { Client, StreamableHTTPClientTransport } from '@modelcontextprotocol/client';

const [url, mode] = process.argv.slice(2);
const versionNegotiation = { modern: { mode: { pin: '2026-07-28' } }, auto: { mode: 'auto' }, legacy: { mode: 'legacy' } }[mode];
if (versionNegotiation === undefined) {
    throw new Error(`Unknown mode ${mode}`);
}

// Every request the client sends, so the test can see what went over the wire.
const requests = [];
const fetchAndRecord = async (input, init = {}) => {
    const headers = new Headers(init.headers);
    let method = null;
    try {
        method = JSON.parse(init.body ?? 'null')?.method ?? null;
    } catch {}
    const response = await fetch(input, init);
    requests.push({ http: init.method ?? 'GET', method, protocolVersion: headers.get('mcp-protocol-version'), mcpMethod: headers.get('mcp-method'), mcpName: headers.get('mcp-name'), status: response.status });

    return response;
};

const client = new Client({ name: 'leporello-test', version: '1.0.0' }, { versionNegotiation });
const transport = new StreamableHTTPClientTransport(new URL(url), {
    fetch: fetchAndRecord,
    requestInit: { headers: { Authorization: `Bearer ${process.env.LEPORELLO_MCP_TOKEN}` } },
});

await client.connect(transport);
const { tools } = await client.listTools();
const site = await client.callTool({ name: 'get_site', arguments: {} });
const connection = { era: client.getProtocolEra(), protocolVersion: client.getNegotiatedProtocolVersion(), server: client.getServerVersion() };
await client.close();

console.log(JSON.stringify({
    ...connection,
    tools: tools.map((tool) => tool.name),
    getSite: { isError: site.isError ?? false, structuredContent: site.structuredContent },
    requests,
}));
