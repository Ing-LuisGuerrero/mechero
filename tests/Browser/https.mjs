import { readFileSync } from 'node:fs';
import { request } from 'node:http';
import { createServer } from 'node:https';
import { dirname, join } from 'node:path';

const directory = dirname(process.env.MECHERO_BROWSER_DATABASE);
const server = createServer({
    key: readFileSync(join(directory, 'key.pem')),
    cert: readFileSync(join(directory, 'cert.pem')),
});

// PHP closes each response. Keep the browser's TLS connection alive so parallel
// asset loads don't exhaust Chromium's self-signed certificate retries.
server.on('request', (incoming, outgoing) => {
    const backend = request({
        host: '127.0.0.1',
        port: 8124,
        method: incoming.method,
        path: incoming.url,
        headers: { ...incoming.headers, connection: 'close' },
    });
    backend.on('response', (response) => {
        delete response.headers.connection;
        outgoing.writeHead(response.statusCode, response.headers);
        response.on('error', () => outgoing.destroy());
        response.pipe(outgoing);
    });
    outgoing.on('close', () => backend.destroy());
    backend.on('error', () => outgoing.destroy());
    incoming.pipe(backend);
});
server.listen(8123, '127.0.0.1');
