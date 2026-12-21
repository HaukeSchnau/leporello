// The official MCP TypeScript client's OAuth flow, as a connector runs it: discover the Site's
// authorization server from the 401, send the person to the authorize page under a Client ID Metadata
// Document URL, take the code from the callback, then call get_site with the tokens. The panel's
// browser test drives the authorize page; this module is the client side.
import { Client, StreamableHTTPClientTransport, UnauthorizedError } from '@modelcontextprotocol/client';

/**
 * @param {object} options
 * @param {string} options.url the MCP endpoint
 * @param {string} options.clientId the client's metadata document URL, such as Claude's
 * @param {string} options.redirectUrl a redirect URI that document lists
 * @param {(authorizationUrl: URL) => Promise<URL>} options.authorize opens the authorize page and resolves with the callback URL it leads to
 */
export async function connectWithOAuth({ url, clientId, redirectUrl, authorize }) {
    const stored = {};
    let authorizationUrl;
    const provider = {
        redirectUrl,
        clientMetadataUrl: clientId,
        clientMetadata: { client_name: 'Leporello test', redirect_uris: [redirectUrl], token_endpoint_auth_method: 'none' },
        clientInformation: () => stored.client,
        saveClientInformation: (client) => { stored.client = client; },
        tokens: () => stored.tokens,
        saveTokens: (tokens) => { stored.tokens = tokens; },
        saveCodeVerifier: (verifier) => { stored.verifier = verifier; },
        codeVerifier: () => stored.verifier,
        saveDiscoveryState: (state) => { stored.discovery = state; },
        discoveryState: () => stored.discovery,
        redirectToAuthorization: (url) => { authorizationUrl = url; },
    };

    const unauthorized = await new Client({ name: 'leporello-test', version: '1.0.0' })
        .connect(new StreamableHTTPClientTransport(new URL(url), { authProvider: provider }))
        .then(() => false, (error) => { if (error instanceof UnauthorizedError) return true; throw error; });
    if (!unauthorized || authorizationUrl === undefined) {
        throw new Error('The endpoint did not send the client to log in.');
    }

    const callback = await authorize(authorizationUrl);
    const transport = new StreamableHTTPClientTransport(new URL(url), { authProvider: provider });
    await transport.finishAuth(callback.searchParams);
    const client = new Client({ name: 'leporello-test', version: '1.0.0' });
    await client.connect(transport);
    const { tools } = await client.listTools();
    const site = await client.callTool({ name: 'get_site', arguments: {} });
    await client.close();

    return {
        authorizationUrl: authorizationUrl.href,
        tokens: { scope: stored.tokens.scope, hasRefreshToken: typeof stored.tokens.refresh_token === 'string' },
        tools: tools.map((tool) => tool.name),
        getSite: { isError: site.isError ?? false, pages: site.structuredContent?.pages?.length ?? null },
    };
}
