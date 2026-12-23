// Connects the official MCP TypeScript client to the endpoint, lists the tools and calls each one, then
// prints what it saw as JSON. The client checks every structuredContent against the tool's outputSchema
// and throws when one does not match. The Brotbackkurs page's values, as get_page shows them, are
// checked against the JSON Schema get_schema gives for their Template.
//
//   LEPORELLO_MCP_TOKEN=lep_… node connect.mjs <url> <modern|auto|legacy>
import { Client, StreamableHTTPClientTransport } from '@modelcontextprotocol/client';
import Ajv2020 from 'ajv/dist/2020.js';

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
const page = await client.callTool({ name: 'get_page', arguments: { page: 'termine/brotbackkurs' } });
const sections = await client.callTool({ name: 'get_page', arguments: { page: 'backstube' } });
const schema = await client.callTool({ name: 'get_schema', arguments: { template: 'termin' } });
const section = await client.callTool({ name: 'get_schema', arguments: { sectionType: 'oeffnungszeiten' } });
const connection = { era: client.getProtocolEra(), protocolVersion: client.getNegotiatedProtocolVersion(), server: client.getServerVersion() };
await client.close();

// Formats such as email are hints for the Assistant; the server checks values itself.
const validate = new Ajv2020({ validateFormats: false }).compile(schema.structuredContent.schema);
const values = Object.fromEntries(page.structuredContent.fields.filter((field) => !field.path.includes('/')).map((field) => [field.path, field.value]));
const valid = validate(values);

console.log(JSON.stringify({
    ...connection,
    tools: tools.map((tool) => tool.name),
    getSite: { isError: site.isError ?? false, structuredContent: site.structuredContent },
    calls: [page, sections, schema, section].map((result) => ({ isError: result.isError ?? false, keys: Object.keys(result.structuredContent ?? {}) })),
    termin: { valid, errors: validate.errors ?? [] },
    requests,
}));
